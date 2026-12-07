{{-- Foundation §6.2 + дизайн 04b-request-positions.html (комбо-режим):
     По умолчанию позиция = compact-row (header only). Менеджер жмёт
     иконку ❓/▾ → раскрывается полная карточка со slot-grid,
     quick-chips, free-text textarea, enrichment плитой и history.
     Сматчённые с каталогом позиции — slots/chips скрыты даже в
     expanded (уточнять нечего); textarea и history остаются.

     Ожидаемые переменные:
       $item — RequestItem с eager-loaded brand, kbCategory, catalogItem,
               imageAttachment, clarificationQuestions.batch
       $slots — array от PositionSlotResolver::resolve($item)
       $isImageAttachment — closure для проверки картинки
       $canEditItems — bool
       $items — Collection всех позиций (для merge sub-menu в dropdown)
       $expanded — bool, true = раскрыть всё содержимое карточки
--}}
@php
    $isExpanded = (bool) ($expanded ?? false);
    $qaStatus = $item->quality_assessment_status;
    $qaConfig = match ($qaStatus) {
        'sufficient' => ['chip-ok',     'данных достаточно'],
        'insufficient' => ['chip-warn', 'данных мало'],
        'not_covered' => ['chip-neutral', 'нет правил'],
        'assessment_failed' => ['chip-danger', 'ошибка KB'],
        'internal_catalog_pending' => ['chip-info', 'внутренний SKU · ждёт каталог'],
        'internal_catalog_not_found' => ['chip-danger', 'нет в каталоге'],
        default => null,
    };
    // Цветной кружок KB-статуса (компактный индикатор вместо chip-текста).
    // Tooltip даёт расшифровку при наведении.
    $qaDotColor = match ($qaStatus) {
        'sufficient' => 'bg-emerald-500',
        'insufficient' => 'bg-amber-500',
        'not_covered' => 'bg-neutral-400',
        'assessment_failed' => 'bg-rose-500',
        'internal_catalog_pending' => 'bg-sky-500',
        'internal_catalog_not_found' => 'bg-rose-500',
        default => null,
    };
    $qaDotTitle = $qaConfig[1] ?? '';
    $itemImg = $item->imageAttachment;
    $itemImgIsImage = $itemImg && $isImageAttachment($itemImg);
    $ci = $item->catalogItem;
    $price = $ci?->price;
    $stock = $ci?->stock_available;
    $qty = (float) ($item->parsed_qty ?? 0);
    // Мерные позиции: парсер вытащил вторую размерность (43.56 м для поручня).
    // Расчёт total централизован в RequestItem::total() — она же учитывает
    // billing_unit (менеджер мог переключить «шт.» → «м»).
    $isMeasured = $item->isMeasured();
    $billingUnit = $item->effectiveUnit();
    $effQty = $item->effectiveQty();
    $total = $item->total();
    $unitOptions = collect(['шт.', 'компл.', 'м', 'п.м.', 'м.п.', 'кг', 'л'])
        ->push($item->parsed_unit)
        ->push($item->parsed_length_unit)
        ->filter()
        ->unique()
        ->values();

    // M-SKU для линка на mylift.ru. Логика parity с _item-row.blade.php:
    // (1) $ci найден → используем $ci->sku (authoritative MyLift SKU);
    // (2) $ci нет, но в parsed_article есть M\d{4,} токен → берём его
    //     (internal_catalog_pending кейс: SKU есть, каталог ещё не догружен).
    $mylinkSku = null;
    if ($ci) {
        $mylinkSku = $ci->sku;
    } elseif (preg_match('/(?<![\p{L}\p{N}_])(M\d{4,})(?![\p{L}\p{N}_])/u', (string) $item->parsed_article, $mm)) {
        $mylinkSku = $mm[1];
    }

    // Defensive: legacy "null"/"—" из старых LLM-ответов — не считаем ответом.
    $_clarHasAnswer = function ($q) {
        $a = trim((string) $q->answer);
        if (in_array(mb_strtolower($a), ['null', 'none', '—', '-', 'n/a'], true)) {
            return false;
        }
        return $a !== '';
    };
    $hasPendingClarification = $item->clarificationQuestions->isNotEmpty()
        && $item->clarificationQuestions->contains(fn ($q) => ! $_clarHasAnswer($q)
            && in_array($q->batch?->status, ['sent', 'answered'], true));
    $hasJustAnswered = $item->clarificationQuestions->isNotEmpty()
        && $item->clarificationQuestions->contains($_clarHasAnswer);
    $clarQAnswered = $item->clarificationQuestions->filter($_clarHasAnswer)->count();
    $clarQTotal = $item->clarificationQuestions->count();

    $pendingSuggCount = is_array($item->quality_assessment_payload['enrichment_suggestions'] ?? null)
        ? count(array_filter(
            $item->quality_assessment_payload['enrichment_suggestions'],
            fn ($s) => is_array($s) && ($s['status'] ?? 'pending') === 'pending',
        )) : 0;

    // Tone: amber если ждём ответ, emerald если есть свежий ответ,
    // sky для просто раскрытой карточки, neutral в compact.
    $cardTone = $hasPendingClarification ? 'border-amber-300'
        : ($hasJustAnswered ? 'border-emerald-300'
        : ($isExpanded ? 'border-sky-300' : 'border-border'));
    $cardBg = $isExpanded
        ? ($hasPendingClarification ? 'bg-gradient-to-b from-amber-50/40 to-transparent'
            : ($hasJustAnswered ? 'bg-gradient-to-b from-emerald-50/40 to-transparent'
            : 'bg-gradient-to-b from-sky-50/30 to-transparent'))
        : 'bg-surface';

    $isCatalogBound = (bool) $item->catalog_item_id;

    // Сетка строки позиции и строк её вариантов; первая колонка шире, когда в ней чекбокс массовых действий.
    $selectable = ($canEditItems ?? false) && $item->is_active;
    $gridCols = ($selectable ? '48px' : '28px').' 44px minmax(0,1fr) 118px 130px 80px 90px 80px 90px 28px 24px';

    // Варианты на выбор клиенту (2, 3…; вариант 1 — сама позиция). Выбор: по нашему счёту или отметкой менеджера.
    $variants = $item->relationLoaded('variants') ? $item->variants : collect();
    $hasVariants = $variants->isNotEmpty();
    $variantCount = $variants->count() + 1;
    $chosenNumber = $hasVariants ? $item->chosenVariantNumber() : null;
    $variantChosenStyle = 'background:#ecfdf5;color:#047857;border:1px solid #a7f3d0';
    $variantChosenTitle = $item->variant_chosen_source === \App\Services\Request\RequestItemVariantService::SOURCE_INVOICE
        ? 'Вариант оказался в нашем счёте'.($item->variant_chosen_at ? ' · '.$item->variant_chosen_at->format('d.m.Y') : '')
        : 'Отметил менеджер'.($item->variant_chosen_at ? ' · '.$item->variant_chosen_at->format('d.m.Y') : '');

    $itemPreviewUrl = $itemImgIsImage ? route('attachments.preview', $itemImg) : null;
    $itemDownloadUrl = $itemImgIsImage ? route('attachments.download', $itemImg) : null;
@endphp

<div wire:key="position-card-{{ $item->id }}"
     x-data="{ catOpen: false, varOpen: false }"
     @open-variant-rows.window="if ($event.detail.ids.includes({{ $item->id }})) varOpen = true"
     class="border {{ $cardTone }} {{ $cardBg }} rounded-md mb-1.5 {{ $item->is_active ? '' : 'opacity-50' }}">

    {{-- HEADER --}}
    <div class="grid items-center px-[12px] {{ $isExpanded ? 'py-2 border-b border-border-subtle' : 'py-1' }} gap-2.5 min-h-[44px]"
         style="grid-template-columns: {{ $gridCols }}">
        {{-- Position number + dedup-merged иконка (если есть схлопнутые дубли) --}}
        @php
            $_mergedFrom = is_array($item->parsing_merged_from) ? $item->parsing_merged_from : [];
            $_mergedCount = count($_mergedFrom);
            // Сводка суммирования qty: исходный qty победителя берём из
            // первого merged-entry (там у всех одинаковый qty_original_winner),
            // итоговую сумму — из последнего (qty_summed_into аккумулируется).
            $_qtyOrigWin = $_mergedCount > 0 ? ($_mergedFrom[0]['qty_original_winner'] ?? null) : null;
            $_qtySummed = $_mergedCount > 0
                ? ($_mergedFrom[$_mergedCount - 1]['qty_summed_into'] ?? null)
                : null;
            $_mergedTitle = '';
            if ($_mergedCount > 0) {
                $_mergedTitle = 'Слито ' . $_mergedCount . ' дубль(-ей): ' . collect($_mergedFrom)
                    ->map(fn ($m) => \Illuminate\Support\Str::limit(($m['name'] ?? '') . ' [' . ($m['article'] ?? '∅') . ' × ' . ($m['qty'] ?? '?') . ']', 80))
                    ->implode(' · ');
                if ($_qtyOrigWin !== null && $_qtySummed !== null) {
                    $_mergedTitle = 'Qty просуммировано: ' . $_qtyOrigWin . ' → ' . $_qtySummed . '. ' . $_mergedTitle;
                }
            }
        @endphp
        <div class="text-fg-3 font-semibold text-[13px] text-right mono flex items-center justify-end gap-1">
            @if($_mergedCount > 0)
                <span class="inline-flex items-center justify-center w-[14px] h-[14px] rounded-full bg-sky-100 text-sky-700 text-[10px] font-bold leading-none cursor-help shrink-0"
                      title="{{ $_mergedTitle }}">✱</span>
            @endif
            {{-- Отметка для массовых действий над позициями (панель над списком: варианты, удаление). --}}
            @if($selectable)
                <input type="checkbox" value="{{ $item->id }}" x-model="selected"
                       class="cursor-pointer" style="width:14px;height:14px" title="Отметить для действий над позициями">
            @endif
            <span>{{ $item->position }}</span>
        </div>

        {{-- Image. Если передан galleryItems+galleryIndex (Positions-таб) —
             dispatch'им items+index, чтобы лайтбокс показал стрелки и
             поддержку клавиш ← / →. Иначе — legacy single-image. --}}
        @php $photoCount = (int) ($item->photos_count ?? 0); @endphp
        @if($itemImgIsImage)
            <div class="relative w-10 h-10 shrink-0">
                <button type="button"
                        @if(($galleryIndex ?? null) !== null && ! empty($galleryItems ?? null))
                            x-on:click="$dispatch('open-image', { items: @js($galleryItems), index: {{ $galleryIndex }} })"
                        @else
                            x-on:click="$dispatch('open-image', { src: @js($itemPreviewUrl), name: @js($itemImg->filename), dl: @js($itemDownloadUrl) })"
                        @endif
                        class="w-10 h-10 border border-border rounded-[6px] overflow-hidden bg-app block"
                        title="{{ $itemImg->filename }}{{ $photoCount > 1 ? ' · фото: ' . $photoCount : '' }} — открыть">
                    <img src="{{ $itemPreviewUrl }}"
                         alt="{{ $itemImg->filename }}"
                         loading="lazy"
                         class="w-10 h-10 object-cover block">
                </button>
                @if($photoCount > 1)
                    <span class="absolute bottom-0 right-0 translate-x-1/3 translate-y-1/3 min-w-[16px] h-[16px] px-[3px] rounded-full bg-[var(--accent)] text-white text-[10px] font-bold leading-[16px] text-center shadow ring-1 ring-[var(--surface)]"
                          title="Фото у позиции: {{ $photoCount }}">{{ $photoCount }}</span>
                @endif
            </div>
        @else
            <div class="w-10 h-10 border border-border rounded-[6px] bg-app flex items-center justify-center text-[9px] text-fg-3 mono shrink-0"
                 title="Без привязки к фото">img</div>
        @endif

        {{-- Title — 3 строки:
             1) название извлечённой позиции + копирование + brand-chip;
             2) цветной кружок KB-статуса + категория + артикул из заявки + КП-chip;
             3) сматченное название из каталога MyLift (полностью, без обрезки).
             Длинный chip «данных достаточно / нет правил» убран в кружок —
             в большом списке текст-чип отвлекает. --}}
        <div class="min-w-0">
            {{-- Строка 1: название заявки + копи + бренд.
                 Копи-button лежит ВНУТРИ того же <span> что и название,
                 склеена &nbsp; — иначе DOM-граница между </span> и
                 <button> позволяла браузеру переносить кнопку отдельно.
                 brand-chip висит inline-flex дальше по строке. --}}
            <div class="font-medium text-[13px] leading-tight text-fg-1">
                <span>{{ $item->parsed_name ?: '(без названия)' }}@if($item->parsed_name)&nbsp;<x-copy-button :value="$item->parsed_name" />@endif</span>
                @if($item->brand)
                    <span class="inline-flex items-center align-middle ml-1.5 px-1.5 rounded-sm bg-neutral-100 text-neutral-700 font-semibold text-[10.5px] uppercase tracking-wider">{{ $item->brand->name }}</span>
                @elseif($item->parsed_brand)
                    <span class="inline-flex items-center align-middle ml-1.5 px-1.5 rounded-sm bg-neutral-100 text-neutral-700 font-semibold text-[10.5px] uppercase tracking-wider">{{ $item->parsed_brand }}</span>
                @endif
            </div>

            {{-- Строка 2: KB-кружок, категория, артикул из заявки, КП-chip.
                 M-SKU MyLift вынесен в отдельную колонку правее (рядом с qty). --}}
            <div class="text-[11.5px] text-fg-3 flex items-center gap-2 flex-wrap mt-0.5">
                @if($qaDotColor)
                    <span class="inline-block w-2 h-2 rounded-full {{ $qaDotColor }} shrink-0"
                          title="{{ $qaDotTitle }}"></span>
                @endif
                @if($item->kbCategory)
                    <span>{{ $item->kbCategory->name }}</span>
                @endif
                @if($item->parsed_article)
                    @if($item->kbCategory)<span class="text-border-strong">·</span>@endif
                    <span class="mono text-fg-2">арт. {{ $item->parsed_article }}</span>
                @endif

                {{-- Фаза 3.2: по позиции отправлен запрос поставщику — ждём предложение. --}}
                @if($awaitingSupplier ?? false)
                    <span class="chip chip-sky text-[10.5px]" title="Отправлен запрос расценки поставщику — ждём предложение">📦 ждём поставщика</span>
                @endif

                {{-- Варианты на выбор клиенту: сама позиция — вариант 1 (RequestItemVariantService). --}}
                @if($hasVariants)
                    @if($chosenNumber === 1)
                        <span class="chip text-[10.5px]" style="{{ $variantChosenStyle }}" title="{{ $variantChosenTitle }}">✓ вариант 1 — выбран клиентом</span>
                        @if($canEditItems ?? false)
                            <button type="button" wire:click="clearItemVariantChoice({{ $item->id }})" class="text-fg-4 hover:text-red-600 text-[12px] leading-none" title="Снять выбор">✕</button>
                        @endif
                    @else
                        <span class="chip chip-neutral text-[10.5px]" title="Вариантов на выбор клиенту: {{ $variantCount }}, это первый">вариант 1 из {{ $variantCount }}</span>
                        @if(($canEditItems ?? false) && $chosenNumber === null)
                            <button type="button" wire:click="chooseItemVariant({{ $item->id }}, null)" class="text-sky-700 hover:text-sky-900 text-[11px] underline decoration-dotted" title="Отметить, что клиент выбрал этот вариант">клиент выбрал</button>
                        @endif
                    @endif
                @endif

            </div>

            {{-- Строка 3: сматченный товар каталога MyLift (полное название). --}}
            @if($ci?->name)
                <div class="text-[11.5px] text-fg-2 mt-0.5 flex items-baseline gap-1.5 flex-wrap">
                    <button type="button"
                            @click="catOpen = !catOpen"
                            class="text-left hover:text-sky-700 inline-flex items-baseline gap-1"
                            style="text-decoration: underline; text-decoration-style: dotted; text-underline-offset: 2px; text-decoration-color: var(--border-strong);"
                            title="Полная карточка товара из каталога — развернуть под позицией">
                        📦 «{{ $ci->name }}»
                        <span class="text-fg-3 text-[10px]" x-text="catOpen ? '▴' : '▾'"></span>
                    </button>
                </div>
            @endif

            {{-- Подбор остановился на группе вариантов одной модели: клиент не назвал признак, которым карточки
                 различаются (символ кнопки, подсветка…). Вопрос клиенту и варианты из каталога. --}}
            @php $catalogMissing = ! $ci ? (($item->quality_assessment_payload ?? [])['catalog_missing']['items'] ?? []) : []; @endphp
            @foreach($catalogMissing as $miss)
                <div class="text-[11.5px] mt-0.5" style="color: var(--warning-700, #b45309)"
                     title="{{ $miss['question'] ?? '' }}">
                    ❔ Не хватает для подбора: <b>{{ $miss['name'] ?? '' }}</b>
                    @if(! empty($miss['options']))<span class="text-fg-3"> — в каталоге: {{ implode(', ', array_slice($miss['options'], 0, 10)) }}@if(count($miss['options']) > 10) …@endif</span>@endif
                </div>
            @endforeach

            {{-- Не привязана и вариантов нет — что нужно для опознания детали этого типа (справочник «Опознание»).
                 Позиция проверена (IdentificationCoverageService): ✓ что уже есть (из названия, письма, с фото),
                 ◐ неполно, ❔ нет данных. Не проверена ещё — что обычно нужно. Готовые вопросы — в развёрнутой карточке. --}}
            @php $idHint = ! $ci && $catalogMissing === [] ? app(\App\Services\Catalog\IdentificationHintService::class)->forItem($item) : null; @endphp
            @if($idHint && $idHint['checked'])
                @php
                    $idSources = ['name' => 'в названии', 'article' => 'артикул', 'photo' => 'с фото', 'letter' => 'из письма'];
                    $idKnown = array_values(array_filter($idHint['hints'], fn ($h) => $h['status'] === 'known'));
                    $idPartial = array_values(array_filter($idHint['hints'], fn ($h) => $h['status'] === 'partial'));
                    $idMissing = array_values(array_filter($idHint['hints'], fn ($h) => $h['status'] === 'missing'));
                @endphp
                @if($idKnown !== [])
                    <div class="text-[11.5px] mt-0.5" style="color:#047857">
                        @foreach($idKnown as $h)<span title="{{ $h['question'] }}">✓ {{ $h['label'] }}: {{ $h['value'] }}@if(isset($idSources[$h['source']]))<span class="text-fg-3"> ({{ $idSources[$h['source']] }})</span>@endif</span>@if(! $loop->last)<span class="text-fg-4"> · </span>@endif @endforeach
                    </div>
                @endif
                @if($idPartial !== [])
                    <div class="text-[11.5px] mt-0.5" style="color:#b45309">
                        @foreach($idPartial as $h)<span title="{{ $h['ask'] ?: $h['question'] }}">◐ Уточнить: {{ $h['label'] }}@if($h['value'])<span class="text-fg-3"> ({{ $h['value'] }})</span>@endif</span>@if(! $loop->last)<span class="text-fg-4"> · </span>@endif @endforeach
                    </div>
                @endif
                @if($idMissing !== [])
                    <div class="text-[11.5px] text-fg-3 mt-0.5" title="{{ implode("\n", array_column($idMissing, 'question')) }}">
                        ❔ Нужно для подбора: {{ implode(' · ', array_slice(array_column($idMissing, 'label'), 0, 3)) }}
                    </div>
                @endif
            @elseif($idHint)
                <div class="text-[11.5px] text-fg-3 mt-0.5"
                     title="{{ implode("\n", array_column($idHint['hints'], 'question')) }}">
                    💡 Для подбора обычно нужно: {{ implode(' · ', array_slice(array_column($idHint['hints'], 'label'), 0, 3)) }}
                </div>
            @endif

            {{-- Phase 2.1 — Строка 4: маппинг наследования.
                 child:  «↻ было в M-NNNN · поз. N · qty X шт» (с qty delta если отличается).
                 parent: «↻ продолжена в M-NNNN[, M-NNNN]» (children, ссылающиеся на эту позицию).
                 Параметры:
                   $inheritanceLink     RequestItemLink|Collection|null
                   $inheritanceIsChild  bool — сторона текущей заявки в наследовании
            --}}
            @if(! empty($inheritanceLink ?? null))
                @if($inheritanceIsChild ?? false)
                    @php
                        $pi = $inheritanceLink->parentItem;
                        $pr = $pi?->request;
                    @endphp
                    @if($pi && $pr)
                        <div class="text-[11px] text-violet-700 mt-0.5 flex items-center gap-1 flex-wrap"
                             title="Соответствие позиции в архивной заявке (наследование, источник: {{ $inheritanceLink->mapping_source }}{{ $inheritanceLink->mapping_confidence ? ' · ' . round($inheritanceLink->mapping_confidence * 100) . '%' : '' }})">
                            <span class="inline-flex items-center bg-violet-50 px-1 rounded-sm">↻ было в</span>
                            <a href="{{ route('requests.show', $pr) }}"
                               class="mono text-sky-700 hover:underline">{{ $pr->internal_code }}</a>
                            <span class="text-fg-3">· поз. {{ $pi->position }}</span>
                            @if($pi->parsed_qty)
                                @php
                                    $pq = rtrim(rtrim((string) $pi->parsed_qty, '0'), '.') ?: '0';
                                    $cq = rtrim(rtrim((string) $item->parsed_qty, '0'), '.') ?: '0';
                                    $qtyChanged = $pq !== '' && $cq !== '' && $pq !== $cq;
                                @endphp
                                <span class="text-fg-3{{ $qtyChanged ? ' font-medium text-amber-700' : '' }}">·
                                    {{ $qtyChanged ? 'было ' . $pq : $pq }} {{ $pi->parsed_unit }}{{ $qtyChanged ? ' → ' . $cq . ' ' . $item->parsed_unit : '' }}
                                </span>
                            @endif
                        </div>
                    @endif
                @else
                    @php
                        $childLinks = $inheritanceLink instanceof \Illuminate\Support\Collection
                            ? $inheritanceLink
                            : collect([$inheritanceLink]);
                    @endphp
                    @if($childLinks->isNotEmpty())
                        <div class="text-[11px] text-violet-700 mt-0.5 flex items-center gap-1 flex-wrap"
                             title="Эта позиция продолжается в наследующих заявках">
                            <span class="inline-flex items-center bg-violet-50 px-1 rounded-sm">↻ продолжена в</span>
                            @foreach($childLinks as $cl)
                                @php
                                    $ch = $cl->childItem;
                                    $cr = $ch?->request;
                                @endphp
                                @if($cr)
                                    <a href="{{ route('requests.show', $cr) }}"
                                       class="mono text-sky-700 hover:underline">{{ $cr->internal_code }}</a>{{ ! $loop->last ? ',' : '' }}
                                @endif
                            @endforeach
                        </div>
                    @endif
                @endif
            @endif

            {{-- Phase: «возможно дубль». RequestItemPersister после parse
                 ищет пары близких позиций (name lower-eq или similar_text ≥85%),
                 которые НЕ схлопнулись dedupeWithinList (разные article'ы
                 или один без артикула). Подсветка для менеджера — он сам
                 решит через UI «🔗 Это уточнение позиции #N».
                 Источник: $item->quality_assessment_payload['possible_duplicate_of']
                 = [{item_id, similarity}, ...].
            --}}
            @php
                $possibleDups = is_array($item->quality_assessment_payload['possible_duplicate_of'] ?? null)
                    ? $item->quality_assessment_payload['possible_duplicate_of']
                    : [];
                $possibleDupItems = collect();
                if (! empty($possibleDups)) {
                    $ids = array_filter(array_map(fn ($d) => (int) ($d['item_id'] ?? 0), $possibleDups));
                    if (! empty($ids)) {
                        $possibleDupItems = ($items ?? collect())
                            ->whereIn('id', $ids)
                            ->where('is_active', true);
                    }
                }
            @endphp
            @if($possibleDupItems->isNotEmpty())
                <div class="text-[11px] text-amber-700 mt-0.5 flex items-center gap-1 flex-wrap"
                     title="Похожее название и в этих позициях — возможно одна и та же запчасть. Решение про слияние — за вами: ⋮ → «🔗 Это уточнение позиции…»">
                    <span class="inline-flex items-center bg-amber-50 px-1 rounded-sm">⚠ возможно дубль</span>
                    @foreach($possibleDupItems as $dup)
                        @php
                            $sim = collect($possibleDups)->firstWhere('item_id', $dup->id)['similarity'] ?? null;
                        @endphp
                        <span class="mono text-amber-900">#{{ $dup->position }}</span>{{ $sim !== null ? ' (' . round($sim * 100) . '%)' : '' }}{{ ! $loop->last ? ',' : '' }}
                    @endforeach
                </div>
            @endif
        </div>

        {{-- Колонка «в КП»: пометки одна под другой, у артикула и цены (20.11.2026). --}}
        <div class="min-w-0" style="display:flex;justify-content:flex-end">
            {{-- «в КП / нет в КП» (QuoteCoverageService::itemMarks, 20.11.2026, M-2026-21151): на какие позиции КП уже
                 выдано — по тем же правилам, что и статус «Частичное КП». «поз. 7» — номер строки в КП. --}}
            @php
                $qm = $quoteMark ?? null;
                $qmStyle = match ($qm['state'] ?? null) {
                    'quoted' => 'background:#ecfdf5;color:#047857;border-color:#a7f3d0',
                    'open' => 'background:#fffbeb;color:#92400e;border-color:#fcd34d',
                    'deferred' => 'background:#fff7ed;color:#9a3412;border-color:#fed7aa',
                    default => 'background:var(--bg-surface-2,#f4f4f5);color:var(--fg-3,#52525b);border-color:var(--border,#e4e4e7)',
                };
            @endphp
            @if($qm)
                <button type="button" wire:click="setTab('quotes')"
                        class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded border text-[11px]" style="{{ $qmStyle }};text-align:right;line-height:1.25;flex-wrap:wrap;justify-content:flex-end"
                        title="{{ match ($qm['state']) {
                            'quoted' => 'Позиция в КП'.($qm['docs'] !== [] ? ' '.implode(', ', $qm['docs']) : '').($qm['lines'] > 1 ? ' — '.$qm['lines'].' строк' : ''),
                            'open' => 'По позиции клиенту ещё не дали КП',
                            'deferred' => 'Клиенту сказали, что по позиции ответим позже',
                            'spare' => 'Строка КП с позицией не связана, но в КП есть предложенная замена',
                            default => 'Позиция закрыта отметкой менеджера',
                        } }} — открыть «КП»">
                    @if($qm['state'] === 'quoted')
                        <span style="white-space:nowrap">✓ в КП</span>
                        @if($qm['positions'] !== [])<span style="white-space:nowrap">· поз. {{ implode(', ', $qm['positions']) }}</span>@endif
                    @else
                        <span>{{ match ($qm['state']) { 'open' => 'нет в КП', 'deferred' => 'ответим позже', 'spare' => 'в КП — замена?', default => $qm['label'] } }}</span>
                    @endif
                </button>
            @endif
        </div>

        {{-- Status-колонка теперь несёт сматченный M-SKU (если есть) +
             кнопку копирования + индикатор enrichment-предложений 💡.
             Раньше тут был «—» / 💡N — выбросили в пользу полезной инфы.
             Title бренда / категории / артикула — в Title-колонке слева. --}}
        <div class="flex items-center gap-1 flex-wrap text-[11.5px] min-w-0">
            @if($item->catalog_item_id)
                {{-- Привязано к каталогу: SKU + копия + быстрая отвязка (×) --}}
                @if($mylinkSku)
                    <a href="https://www.mylift.ru/index.php?code={{ urlencode($mylinkSku) }}&fn=view"
                       target="_blank" rel="noopener noreferrer"
                       class="mono text-sky-700 hover:text-sky-900 hover:underline truncate"
                       title="Открыть на mylift.ru — каталог MyLift{{ $ci ? ' · обн. ' . ($ci->last_imported_at?->format('d.m.Y') ?? '—') : '' }}">{{ $mylinkSku }} ↗</a>
                    <x-copy-button :value="$mylinkSku" />
                @else
                    <span class="mono text-fg-3" title="каталожная позиция неактивна/не загружена">#{{ $item->catalog_item_id }}</span>
                @endif
                @if($canEditItems ?? false)
                    <button type="button" wire:click="unbindItemCatalog({{ $item->id }})"
                            wire:target="unbindItemCatalog({{ $item->id }})" wire:loading.attr="disabled"
                            class="text-fg-4 hover:text-red-600 leading-none px-1 text-[13px]"
                            title="Отвязать от каталога (ошибочный матч)">✕</button>
                @endif
            @elseif($canEditItems ?? false)
                {{-- Не привязано / отвязано: быстрая ручная привязка по M-артикулу.
                     Поле предзаполнено извлечённым sku (internal_pending), если есть. --}}
                <div x-data="{ sku: @js($mylinkSku ?? '') }" class="inline-flex items-center gap-0.5">
                    <input type="text" x-model.trim="sku"
                           @keydown.enter.prevent="if(sku){ $wire.linkItemCatalogBySku({{ $item->id }}, sku) }"
                           placeholder="M-артикул" style="width:92px"
                           class="h-[22px] px-1.5 border border-border rounded bg-surface text-[11px] mono outline-none focus:border-sky-500">
                    <button type="button" @click="if(sku){ $wire.linkItemCatalogBySku({{ $item->id }}, sku) }"
                            class="text-sky-700 hover:text-sky-900 leading-none px-1 text-[13px]"
                            title="Привязать к каталогу по M-артикулу">🔗</button>
                </div>
            @elseif($mylinkSku)
                <span class="mono text-fg-2">{{ $mylinkSku }}</span>
            @else
                <span class="text-[11px] text-fg-3">—</span>
            @endif

            @if($pendingSuggCount > 0)
                <span class="inline-flex items-center px-1 rounded-sm bg-amber-50 text-amber-800 text-[10px] font-semibold"
                      title="предложений обогащения к применению">💡{{ $pendingSuggCount }}</span>
            @endif
        </div>

        {{-- Qty --}}
        <div class="text-right mono text-[13px] text-fg-1 whitespace-nowrap">
            {{ rtrim(rtrim((string) $item->parsed_qty, '0'), '.') ?: '—' }} {{ $item->parsed_unit }}
            @if($isMeasured)
                <span class="block text-fg-3 text-[10.5px]" title="вторая размерность из заявки">× {{ rtrim(rtrim(number_format((float) $item->parsed_length, 3, '.', ''), '0'), '.') }} {{ $item->parsed_length_unit }}</span>
            @endif
        </div>

        {{-- Price --}}
        <div class="text-right mono text-[12px] whitespace-nowrap {{ $price !== null ? 'text-fg-1' : 'text-fg-3' }}"
             title="{{ $ci ? 'из каталога, обновлено ' . ($ci->last_imported_at?->format('d.m.Y') ?? '—') . ($ci->is_price_actual === false ? ' · ⚠ цена не актуальна' : '') : '' }}">
            {{ $price !== null ? number_format((float) $price, 2, '.', ' ') . ' ₽' : '—' }}
            @if($ci && $ci->is_price_actual === false)
                <span class="text-amber-700 font-bold" title="цена не актуальна">⚠</span>
            @endif
            @if($price !== null && $isMeasured && ($canEditItems ?? false))
                {{-- Editable billing unit: dropdown с шт/м/кг для пересчёта total. --}}
                <span x-data="{ open: false }" class="relative inline-block" @click.outside="open = false">
                    <button type="button" @click.stop="open = !open"
                            class="text-fg-3 hover:text-sky-700 underline decoration-dotted decoration-fg-4 cursor-pointer"
                            title="Единица расчёта суммы — клик чтобы изменить">/ {{ $billingUnit }}</button>
                    <div x-show="open" x-cloak
                         class="absolute right-0 top-full mt-1 z-30 w-[110px] py-1 bg-surface border border-border rounded-md shadow-lg text-left text-[11.5px]">
                        @foreach($unitOptions as $unitOption)
                            <button type="button"
                                    @click="open = false"
                                    wire:click="editItemField({{ $item->id }}, 'billing_unit', @js($unitOption))"
                                    class="block w-full text-left px-2 py-1 hover:bg-surface-2 {{ $billingUnit === $unitOption ? 'bg-sky-50 text-sky-700 font-semibold' : 'text-fg-1' }}">
                                / {{ $unitOption }}
                                @if($billingUnit === $unitOption)
                                    <span class="float-right text-sky-700">✓</span>
                                @endif
                            </button>
                        @endforeach
                    </div>
                </span>
            @elseif($price !== null && $isMeasured)
                <span class="text-fg-3">/ {{ $billingUnit ?? 'шт.' }}</span>
            @endif
        </div>

        {{-- Stock --}}
        <div class="text-right text-[11.5px] {{ $stock === null ? 'text-fg-3' : ($stock > 0 ? 'text-emerald-700' : 'text-amber-700') }}">
            @if($stock === null)
                —
            @elseif($stock > 0)
                {{ $stock }} шт
            @else
                нет
                @if($ci?->lead_time_days !== null)
                    <small class="block text-fg-3 text-[10px] mt-0.5"
                           title="срок поставки под заказ">{{ $ci->lead_time_days }} дн</small>
                @endif
            @endif
            {{-- «Свободно в пути»: ближайшая партия с датой прихода. --}}
            @if(!empty($ci?->stock_in_transit))
                @php $lot = $ci->stock_in_transit[0]; @endphp
                <small class="block text-sky-700 text-[10px] mt-0.5"
                       title="свободный остаток в пути (ближайшая партия)">в пути {{ $lot['qty'] }} шт к {{ \Illuminate\Support\Carbon::parse($lot['date'])->format('d.m.Y') }}</small>
            @endif
        </div>

        {{-- Sum --}}
        <div class="text-right mono text-[13px] font-semibold {{ $total !== null ? 'text-fg-1' : 'text-fg-3' }}">
            {{ $total !== null ? number_format($total, 2, '.', ' ') . ' ₽' : '—' }}
        </div>

        {{-- Actions menu (⋯) — реюз dropdown из _item-row.blade.php --}}
        @if(($canEditItems ?? false))
            <div x-data="{ open: false }" class="relative" @click.outside="open = false">
                <button type="button" @click="open = !open"
                        class="text-fg-2 hover:text-fg-1 text-[16px] leading-none px-1 w-full text-center"
                        title="Действия">⋮</button>
                <div x-show="open" x-cloak x-transition.origin.top.right
                     class="absolute right-0 top-full mt-1 z-30 w-[220px] py-1 bg-surface border border-border rounded-md shadow-lg text-left text-[12.5px]">
                    @if($item->parsed_name)
                        <button type="button"
                                @click="open = false; $wire.dispatch('open-item-edit', { itemId: {{ $item->id }} })"
                                class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1">📝 Редактировать…</button>
                    @endif
                    @if($item->parsed_name || $item->parsed_article)
                        <button type="button"
                                @click="open = false; $wire.refreshItemCatalog({{ $item->id }})"
                                class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1">🔄 Обновить из каталога</button>
                    @endif
                    @if($item->catalog_item_id)
                        <button type="button"
                                @click="open = false; $wire.unbindItemCatalog({{ $item->id }})"
                                class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1">🔓 Отвязать от каталога</button>
                    @endif
                    @if($item->parsed_name || $item->parsed_article)
                        <button type="button"
                                @click="open = false; $wire.dispatch('open-catalog-similar', { itemId: {{ $item->id }} })"
                                class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1">🔍 Похожие из каталога…</button>
                    @endif
                    <button type="button"
                            @click="open = false; $wire.dispatch('open-catalog-link', { itemId: {{ $item->id }} })"
                            class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1">🔗 Привязать вручную…</button>
                    <button type="button"
                            @click="open = false; varOpen = true"
                            class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1"
                            title="Предложить клиенту другой бренд или модель на выбор — цена из каталога">➕ Добавить вариант…</button>
                    <button type="button"
                            @click="open = false; $wire.dispatch('open-photo-rebind', { itemId: {{ $item->id }} })"
                            class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1">📷 Сменить фото…</button>
                    @if($qaStatus === 'internal_catalog_pending')
                        <button type="button"
                                @click="open = false"
                                wire:click="markItemCatalogNotFound({{ $item->id }})"
                                wire:confirm="Подтвердить, что SKU «{{ $item->parsed_article }}» отсутствует в каталоге?"
                                class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1">❌ Нет в каталоге</button>
                    @endif
                    <div class="my-1 border-t border-border-subtle"></div>
                    @if(! $item->is_active)
                        <button type="button"
                                @click="open = false"
                                wire:click="restoreItem({{ $item->id }})"
                                class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1">↩ Восстановить позицию</button>
                    @else
                    <button type="button"
                            @click="open = false"
                            wire:click="softDeleteItem({{ $item->id }})"
                            wire:confirm="Удалить позицию «{{ \Illuminate\Support\Str::limit($item->parsed_name ?: 'позиция #' . $item->position, 40) }}»?"
                            class="block w-full text-left px-3 py-1.5 hover:bg-red-50 text-red-700">🗑 Удалить позицию</button>
                    @endif
                </div>
            </div>
        @else
            <span class="text-fg-4 text-center">⋮</span>
        @endif

        {{-- TOGGLE: иконка ❓ с цветовым состоянием + WhatsApp-style
             badge с числом заданных вопросов.
             • серый ❓ — нет вопросов
             • красный — заданы, ответов нет
             • жёлтый — заданы, часть отвечена
             • зелёный — все отвечены
             Если есть pending enrichment suggestions — точка badge амбер. --}}
        @php
            $iconColor = match (true) {
                $clarQTotal === 0 => 'text-fg-3 hover:text-sky-700',
                $clarQAnswered === 0 => 'text-red-600',
                $clarQAnswered < $clarQTotal => 'text-amber-500',
                default => 'text-emerald-600',
            };
            $badgeColor = match (true) {
                $clarQAnswered === 0 => 'bg-red-600',
                $clarQAnswered < $clarQTotal => 'bg-amber-500',
                default => 'bg-emerald-600',
            };
        @endphp
        <button type="button"
                wire:click="togglePositionExpand({{ $item->id }})"
                class="relative text-center leading-none w-full {{ $iconColor }}"
                title="{{ $isExpanded ? 'Свернуть' : ($clarQTotal === 0 ? 'Раскрыть и спросить клиента' : 'Раскрыть (вопросы / ответы)') }}">
            <span class="text-[16px]">{{ $isExpanded ? '▾' : '❓' }}</span>
            @if($clarQTotal > 0 && ! $isExpanded)
                <span class="absolute -top-1 -right-0.5 inline-flex items-center justify-center min-w-[14px] h-[14px] px-1 rounded-full {{ $badgeColor }} text-white text-[9px] font-bold leading-none">
                    {{ $clarQTotal }}
                </span>
            @endif
        </button>
    </div>

    {{-- ВАРИАНТЫ НА ВЫБОР (07.12.2026): строки 2, 3… в тех же колонках, что позиция; цена и остаток — из каталога.
         Поставщикам не уходят, позицией не считаются; клиент берёт один — по счёту или отметкой менеджера. --}}
    @if($hasVariants || ($canEditItems ?? false))
        <div x-show="{{ $hasVariants ? 'true' : 'varOpen' }}" x-cloak style="border-top:1px dashed var(--border,#e4e4e7)">
            @foreach($variants as $variant)
                @php
                    $vci = $variant->catalogItem;
                    $vTotal = $variant->total($item);
                    $vChosen = $chosenNumber === $variant->position;
                    $vDimmed = $chosenNumber !== null && ! $vChosen;
                @endphp
                <div wire:key="item-variant-{{ $variant->id }}"
                     class="grid items-center px-[12px] gap-2.5"
                     style="grid-template-columns: {{ $gridCols }};min-height:34px;{{ $vDimmed ? 'opacity:.55' : '' }}">
                    <div class="text-right text-[11px] text-fg-3" title="Вариант {{ $variant->position }}">в.{{ $variant->position }}</div>
                    <div></div>
                    <div class="min-w-0 text-[12.5px] leading-tight text-fg-1">
                        <span>{{ $variant->name }}</span>
                        @if($variant->brand)
                            <span class="inline-flex items-center align-middle ml-1.5 px-1.5 rounded-sm bg-neutral-100 text-neutral-700 font-semibold text-[10.5px] uppercase tracking-wider">{{ $variant->brand }}</span>
                        @endif
                        @if($variant->article)
                            <span class="mono text-fg-3 text-[11px] ml-1">арт. {{ $variant->article }}</span>
                        @endif
                        @if($variant->note)
                            <span class="block text-fg-3 text-[11px]">{{ $variant->note }}</span>
                        @endif
                    </div>
                    <div class="min-w-0" style="display:flex;justify-content:flex-end;align-items:center;gap:4px">
                        @if($vChosen)
                            <span class="chip text-[10.5px]" style="{{ $variantChosenStyle }}" title="{{ $variantChosenTitle }}">✓ выбран клиентом</span>
                            @if($canEditItems ?? false)
                                <button type="button" wire:click="clearItemVariantChoice({{ $item->id }})" class="text-fg-4 hover:text-red-600 text-[12px] leading-none" title="Снять выбор">✕</button>
                            @endif
                        @elseif(($canEditItems ?? false) && $chosenNumber === null)
                            <button type="button" wire:click="chooseItemVariant({{ $item->id }}, {{ $variant->id }})"
                                    class="text-sky-700 hover:text-sky-900 text-[11px] underline decoration-dotted"
                                    title="Отметить, что клиент выбрал этот вариант">клиент выбрал</button>
                        @endif
                    </div>
                    <div class="text-[11.5px] min-w-0">
                        @if($vci)
                            <a href="https://www.mylift.ru/index.php?code={{ urlencode($vci->sku) }}&fn=view" target="_blank" rel="noopener noreferrer"
                               class="mono text-sky-700 hover:text-sky-900 hover:underline truncate"
                               title="Открыть на mylift.ru — каталог MyLift · «{{ $vci->name }}»">{{ $vci->sku }} ↗</a>
                            <x-copy-button :value="$vci->sku" />
                        @else
                            <span class="text-fg-3" title="Вариант без карточки каталога — цены нет">—</span>
                        @endif
                    </div>
                    <div></div>
                    <div class="text-right mono text-[12px] whitespace-nowrap {{ $vci?->price !== null ? 'text-fg-1' : 'text-fg-3' }}"
                         title="{{ $vci ? 'из каталога, обновлено '.($vci->last_imported_at?->format('d.m.Y') ?? '—').($vci->is_price_actual === false ? ' · ⚠ цена не актуальна' : '') : '' }}">
                        {{ $vci?->price !== null ? number_format((float) $vci->price, 2, '.', ' ').' ₽' : '—' }}
                        @if($vci && $vci->is_price_actual === false)
                            <span class="text-amber-700 font-bold" title="цена не актуальна">⚠</span>
                        @endif
                    </div>
                    <div class="text-right text-[11.5px] {{ $vci?->stock_available === null ? 'text-fg-3' : ($vci->stock_available > 0 ? 'text-emerald-700' : 'text-amber-700') }}">
                        @if($vci?->stock_available === null)
                            —
                        @elseif($vci->stock_available > 0)
                            {{ $vci->stock_available }} шт
                        @else
                            нет
                            @if($vci->lead_time_days !== null)
                                <small class="block text-fg-3 text-[10px] mt-0.5" title="срок поставки под заказ">{{ $vci->lead_time_days }} дн</small>
                            @endif
                        @endif
                    </div>
                    <div class="text-right mono text-[12.5px] {{ $vTotal !== null ? 'text-fg-1' : 'text-fg-3' }}">
                        {{ $vTotal !== null ? number_format($vTotal, 2, '.', ' ').' ₽' : '—' }}
                    </div>
                    <div class="text-center">
                        @if($canEditItems ?? false)
                            <button type="button" wire:click="removeItemVariant({{ $variant->id }})"
                                    wire:confirm="Удалить вариант {{ $variant->position }} «{{ \Illuminate\Support\Str::limit($variant->name, 40) }}»?"
                                    class="text-fg-4 hover:text-red-600 leading-none text-[13px]" title="Удалить вариант">✕</button>
                        @endif
                    </div>
                    <div></div>
                </div>
            @endforeach

            {{-- Добавить вариант: M-артикул каталога (название, бренд, цена — из карточки) или название свободным текстом. --}}
            @if($canEditItems ?? false)
                <div x-data="{ sku: '', name: '' }" class="px-[12px] py-1.5 flex items-center gap-2 flex-wrap text-[11.5px]" style="padding-left:96px">
                    <template x-if="!varOpen">
                        <button type="button" @click="varOpen = true" class="text-sky-700 hover:text-sky-900">➕ вариант</button>
                    </template>
                    <template x-if="varOpen">
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="text-fg-3">Вариант {{ $variantCount + 1 }}:</span>
                            <input type="text" x-model.trim="sku" placeholder="M-артикул" style="width:92px"
                                   @keydown.enter.prevent="$wire.addItemVariant({{ $item->id }}, sku, name).then(() => { sku = ''; name = '' })"
                                   class="h-[22px] px-1.5 border border-border rounded bg-surface text-[11px] mono outline-none focus:border-sky-500">
                            <span class="text-fg-3">или</span>
                            <input type="text" x-model="name" placeholder="название, бренд, артикул" style="width:260px"
                                   @keydown.enter.prevent="$wire.addItemVariant({{ $item->id }}, sku, name).then(() => { sku = ''; name = '' })"
                                   class="h-[22px] px-1.5 border border-border rounded bg-surface text-[11px] outline-none focus:border-sky-500">
                            <button type="button" @click="$wire.addItemVariant({{ $item->id }}, sku, name).then(() => { sku = ''; name = '' })"
                                    wire:loading.attr="disabled" wire:target="addItemVariant"
                                    class="px-2 h-[22px] rounded border border-border bg-surface hover:bg-surface-2 text-fg-1">Добавить</button>
                            <button type="button" @click="varOpen = false; sku = ''; name = ''" class="text-fg-3 hover:text-fg-1">отмена</button>
                        </div>
                    </template>
                </div>
            @endif
        </div>
    @endif

    {{-- ====== EXPANDED-ONLY CONTENT ====== --}}
    @if($isExpanded)

    {{-- SLOTS GRID — 4 колонки.
         2026-05-21: убран гейт `! $isCatalogBound` — для catalog-bound
         позиций slots тоже полезны: базовые (категория/бренд/артикул/кол-во)
         показывают что известно с ✓, KB-derived (если есть identification
         category) — что ещё стоит уточнить у клиента (например, марка лифта,
         фото шильдика). Привязка к каталогу не отменяет необходимости
         уточнить контекст применения. --}}
    <div class="grid grid-cols-2 md:grid-cols-4 bg-border-subtle gap-px">
        @foreach($slots as $slot)
            @php
                $isFilled = $slot['status'] === 'filled';
                $isPhotoSlot = ! empty($slot['is_photo']);
                $photoAttachments = is_array($slot['photo_attachments'] ?? null) ? $slot['photo_attachments'] : [];
                $tone = $isFilled
                    ? 'bg-surface'
                    : 'bg-gradient-to-b from-surface to-amber-50/60';
                $iconBefore = $isFilled
                    ? '<span class="text-emerald-700 font-bold text-[10px]">✓</span>'
                    : ($slot['required'] ? '<span class="text-amber-700 text-[10px]">*</span>' : '');
            @endphp
            <div class="{{ $tone }} px-3 py-2.5 flex flex-col gap-1 min-h-[56px]">
                <div class="text-fg-3 text-[10px] font-semibold uppercase tracking-wider flex items-center gap-1.5">
                    {!! $iconBefore !!}
                    <span>{{ $slot['label'] }}</span>
                    @if($isPhotoSlot && count($photoAttachments) > 0)
                        <span class="text-fg-4 text-[10px] font-normal normal-case tracking-normal">· {{ count($photoAttachments) }} фото</span>
                    @endif
                </div>
                @if($isPhotoSlot && count($photoAttachments) > 0)
                    {{-- Photo Classifier (2026-05-21): миниатюры сматченных
                         Vision-классификатором фоток. Клик → лайтбокс.
                         Confidence показываем как opacity overlay'ом. --}}
                    <div class="flex items-center gap-1 flex-wrap">
                        @foreach(array_slice($photoAttachments, 0, 4) as $att)
                            <button type="button"
                                    x-on:click="$dispatch('open-image', { src: @js(route('attachments.preview', $att['id'])), name: @js($att['filename']), dl: @js(route('attachments.download', $att['id'])) })"
                                    class="w-9 h-9 rounded-[3px] overflow-hidden border border-border bg-app block shrink-0 hover:border-sky-500 transition-colors"
                                    title="{{ $att['filename'] }} · confidence {{ (int) round($att['confidence'] * 100) }}%{{ $att['description'] ? ' · ' . $att['description'] : '' }}">
                                <img src="{{ route('attachments.preview', $att['id']) }}"
                                     alt="{{ $att['filename'] }}"
                                     loading="lazy"
                                     class="w-9 h-9 object-cover block">
                            </button>
                        @endforeach
                        @if(count($photoAttachments) > 4)
                            <span class="text-fg-3 text-[11px] ml-1">+{{ count($photoAttachments) - 4 }}</span>
                        @endif
                    </div>
                @elseif($isFilled)
                    <div class="text-fg-1 text-[12.5px] leading-tight tnum">{{ $slot['value'] }}</div>
                @else
                    <div class="text-amber-700 text-[12.5px] leading-tight flex items-center gap-1.5">
                        <span>—</span>
                        @if($canEditItems ?? false)
                            <button type="button"
                                    wire:click="$dispatch('clarification-add-slot-question', { itemId: {{ $item->id }}, slotKey: '{{ $slot['key'] }}', slotLabel: '{{ $slot['label'] }}', template: @js($slot['question_template']) })"
                                    class="ml-auto text-sky-700 hover:underline text-[11px]"
                                    title="Добавить в черновик уточнения">+ спросить</button>
                        @endif
                    </div>
                @endif
            </div>
        @endforeach
    </div>

    {{-- QUICK-CHIPS — универсальные шаблоны для любого менеджера/РОПа.
         2026-05-21: убран гейт `! $isCatalogBound` — даже если позиция
         сматчена с каталогом, менеджер может хотеть запросить фото
         шильдика, марку/серию лифта или уточнить количество. --}}
    @if(($canEditItems ?? false))
        @php
            $quickChips = [
                ['icon' => '📷', 'label' => 'Фото шильдика',
                 'tpl' => 'Пришлите, пожалуйста, фото шильдика этой позиции.'],
                ['icon' => '🏷', 'label' => 'Марка/серия лифта',
                 'tpl' => 'Уточните, пожалуйста, марку и серию лифта, для которого нужна эта позиция.'],
                ['icon' => '📐', 'label' => 'Точные параметры',
                 'tpl' => 'Какие точные параметры нужны (диаметр / длина / мощность / напряжение)?'],
                ['icon' => '🔢', 'label' => 'Количество',
                 'tpl' => 'Уточните, пожалуйста, требуемое количество.'],
            ];
            $itemNameJs = trim((string) ($item->parsed_name ?: 'позиция #' . $item->position));
            $typeHint = app(\App\Services\Catalog\IdentificationHintService::class)->forItem($item);
            if ($typeHint !== null && \App\Services\Catalog\IdentificationHintService::toAsk($typeHint) === []) {
                $typeHint = null; // всё нужное для опознания уже есть
            }
        @endphp
        {{-- Готовые вопросы по типу детали — что менеджеры спрашивают чаще всего (свод писем-уточнений). --}}
        @if($typeHint)
            <div class="px-[18px] py-2 bg-surface border-t border-border-subtle flex items-center gap-1.5 flex-wrap">
                <span class="text-[10.5px] uppercase tracking-wider text-fg-3 font-semibold mr-1">Для «{{ $typeHint['name'] }}»:</span>
                @foreach(\App\Services\Catalog\IdentificationHintService::toAsk($typeHint) as $h)
                    <button type="button"
                            wire:click="$dispatch('clarification-add-slot-question', { itemId: {{ $item->id }}, slotKey: 'type:{{ $typeHint['key'] }}:{{ $loop->index }}', slotLabel: @js($h['label']), template: @js($h['question']), itemName: @js($itemNameJs) })"
                            class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-sky-50 hover:bg-sky-100 text-sky-800 border border-sky-200 text-[11px] transition-colors"
                            title="{{ $h['question'] }}">
                        <span>{{ $h['label'] }}</span>
                    </button>
                @endforeach
            </div>
        @endif
        <div class="px-[18px] py-2 bg-surface border-t border-border-subtle flex items-center gap-1.5 flex-wrap">
            <span class="text-[10.5px] uppercase tracking-wider text-fg-3 font-semibold mr-1">Спросить:</span>
            @foreach($quickChips as $chip)
                <button type="button"
                        wire:click="$dispatch('clarification-add-slot-question', { itemId: {{ $item->id }}, slotKey: 'quick:{{ $loop->index }}', slotLabel: @js($chip['label']), template: @js($chip['tpl']), itemName: @js($itemNameJs) })"
                        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-sky-50 hover:bg-sky-100 text-sky-800 border border-sky-200 text-[11px] transition-colors"
                        title="{{ $chip['tpl'] }}">
                    <span>{{ $chip['icon'] }}</span>
                    <span>{{ $chip['label'] }}</span>
                </button>
            @endforeach
        </div>
    @endif

    {{-- FREE-TEXT QUESTION: произвольный вопрос по этой позиции.
         Alpine state-only: набираем текст, по «✓ Спросить» вызываем
         Detail::addFreeTextQuestion который dispatch'ит общий
         clarification-add-slot-question event. --}}
    @if(($canEditItems ?? false))
        <div x-data="{ q: '' }"
             class="px-[12px] py-2 bg-surface border-t border-border-subtle flex items-start gap-2">
            <div class="flex-1">
                <textarea x-model="q"
                          rows="2"
                          maxlength="800"
                          placeholder="Ваш вопрос по этой позиции (например: «уточните напряжение катушки»)"
                          class="w-full px-2.5 py-1.5 border border-border rounded-md bg-surface text-[12.5px] outline-none focus:border-[var(--sky-500)] resize-y"></textarea>
            </div>
            <button type="button"
                    x-bind:disabled="q.trim() === ''"
                    x-on:click="$wire.addFreeTextQuestion({{ $item->id }}, q); q = ''"
                    class="btn btn-sm btn-primary shrink-0"
                    title="Добавить вопрос в черновик уточнений">
                ✓ Спросить
            </button>
        </div>
    @endif

    {{-- Phase E: Enrichment suggestions УБРАНЫ из карточки —
         теперь рендерятся одним блоком «Предложенные уточнения»
         над списком позиций (detail.blade.php). --}}

    {{-- History удалена из карточки — теперь общий блок «История
         уточнений» рендерится один раз под списком позиций
         (detail.blade.php). --}}

    @endif {{-- /EXPANDED-ONLY CONTENT --}}

    {{-- Раскрываемая полная карточка товара каталога (как в разделе «Каталог»).
         Toggle — клик по «📦 «название»» выше. Full-width под позицией. --}}
    @if($ci)
        <div x-show="catOpen" x-cloak
             class="border-t border-border-subtle px-3 pb-3 pt-1"
             style="background: var(--bg-selected); box-shadow: inset 3px 0 0 var(--sky-500); overflow-x: auto;">
            @include('livewire.catalog._catalog-item-detail', [
                'cat' => $ci,
                'pc' => $this->catalogPriceChangeByCatalogId->get($ci->id),
                'iqp' => $this->canIqotCatalog ? $this->catalogIqotByCatalogId->get($ci->id) : null,
                'canIqot' => $this->canIqotCatalog,
                'allowIqotAnalyze' => false,
            ])
        </div>
    @endif
</div>
