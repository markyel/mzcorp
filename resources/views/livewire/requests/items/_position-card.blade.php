{{-- Позиция вкладки «Позиции»: строка — слева что просит клиент, справа что подобрано в каталоге; раскрытая — под
     строкой PositionPanel (правка, подбор, вопросы клиенту). Вид — _positions-style, состояние — PositionRowState.

     Ожидаемые переменные:
       $item — RequestItem с eager-loaded brand, kbCategory, catalogItem, imageAttachment, clarificationQuestions.batch
       $state — PositionRowState::of($item, …)
       $hint — карточка, названная в позиции (CatalogHintService::exact), или null
       $isImageAttachment — closure для проверки картинки
       $canEditItems — bool
       $items — Collection всех позиций
       $expanded — bool, позиция раскрыта
--}}
@php
    $isExpanded = (bool) ($expanded ?? false);
    $qaStatus = $item->quality_assessment_status;
    $itemImg = $item->imageAttachment;
    $itemImgIsImage = $itemImg && $isImageAttachment($itemImg);
    $ci = $item->catalogItem;
    $price = $ci?->price;
    $stock = $ci?->stock_available;
    // Мерные позиции: парсер вытащил вторую размерность (43.56 м для поручня).
    // Расчёт total централизован в RequestItem::total() — она же учитывает
    // billing_unit (менеджер мог переключить «шт.» → «м»).
    $isMeasured = $item->isMeasured();
    $billingUnit = $item->effectiveUnit();
    $total = $item->total();
    $unitOptions = collect(['шт.', 'компл.', 'м', 'п.м.', 'м.п.', 'кг', 'л'])
        ->push($item->parsed_unit)
        ->push($item->parsed_length_unit)
        ->filter()
        ->unique()
        ->values();
    $money = fn ($v) => number_format((float) $v, 2, ',', ' ').' ₽';

    // M-артикул для ссылки на mylift.ru: из карточки, иначе названный в позиции (карточка ещё не загружена).
    $mylinkSku = null;
    if ($ci) {
        $mylinkSku = $ci->sku;
    } elseif (preg_match('/(?<![\p{L}\p{N}_])(M\d{4,})(?![\p{L}\p{N}_])/u', (string) $item->parsed_article, $mm)) {
        $mylinkSku = $mm[1];
    }

    $linked = (bool) $item->catalog_item_id;
    $canRow = ($canEditItems ?? false) && $item->is_active;
    $photoCount = (int) ($item->photos_count ?? 0);
    $toneColor = ['warn' => 'var(--amber-700)', 'info' => 'var(--sky-700)', 'neutral' => 'var(--fg-1)'][$state['tone']];
    $waiting = in_array('wait', $state['flags'], true);
    $awaiting = in_array('supplier', $state['flags'], true);

    // Варианты на выбор клиенту (2, 3…; вариант 1 — сама позиция). Выбор: по нашему счёту или отметкой менеджера.
    $variants = $item->relationLoaded('variants') ? $item->variants : collect();
    $hasVariants = $variants->isNotEmpty();
    $variantCount = $variants->count() + 1;
    $chosenNumber = $hasVariants ? $item->chosenVariantNumber() : null;
    $variantChosenTitle = $item->variant_chosen_source === \App\Services\Request\RequestItemVariantService::SOURCE_INVOICE
        ? 'Вариант оказался в нашем счёте'.($item->variant_chosen_at ? ' · '.$item->variant_chosen_at->format('d.m.Y') : '')
        : 'Отметил менеджер'.($item->variant_chosen_at ? ' · '.$item->variant_chosen_at->format('d.m.Y') : '');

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
            $_mergedTitle = 'Количество сложено: ' . $_qtyOrigWin . ' → ' . $_qtySummed . '. ' . $_mergedTitle;
        }
    }
    $qm = $quoteMark ?? null;
    $search = mb_strtolower(implode(' ', array_filter([$item->parsed_name, $item->parsed_article, $item->brand?->name ?: $item->parsed_brand, $ci?->sku, $ci?->name])));
@endphp

<article wire:key="position-card-{{ $item->id }}" id="position-{{ $item->id }}"
     x-data="{ catOpen: false, varOpen: false }"
     @open-variant-rows.window="if ($event.detail.ids.includes({{ $item->id }})) varOpen = true"
     x-show="shown($el)" data-pos="{{ $item->id }}" data-f="{{ implode(' ', $state['flags']) }}" data-q="{{ $search }}"
     @if($canRow && ! $linked && ! $waiting && ! $awaiting) data-pos-next="1" @endif
     class="pos-row{{ $isExpanded ? ' is-open' : '' }}{{ $item->is_active ? '' : ' is-deleted' }}">
    <div class="pos-grid">
        {{-- № и отметка для массовых действий (панель над списком) --}}
        <label style="display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 500; color: var(--fg-2)" class="tnum">
            @if($canRow)
                <input type="checkbox" value="{{ $item->id }}" x-model="selected" style="width: 15px; height: 15px; flex: none; accent-color: var(--sky-700)" title="Отметить для действий над позициями">
            @endif
            <span>{{ $item->position }}</span>
        </label>

        {{-- Фото: items+index галереи — лайтбокс со стрелками; без галереи — одно фото. --}}
        @if($itemImgIsImage)
            <button type="button" class="pos-photo" title="{{ $itemImg->filename }}{{ $photoCount > 1 ? ' · фото: '.$photoCount : '' }} — открыть"
                    @if(($galleryIndex ?? null) !== null && ! empty($galleryItems ?? null))
                        x-on:click="$dispatch('open-image', { items: JSON.parse($el.closest('[data-gallery]').dataset.gallery), index: {{ $galleryIndex }} })"
                    @else
                        x-on:click="$dispatch('open-image', { src: @js(route('attachments.preview', $itemImg)), name: @js($itemImg->filename), dl: @js(route('attachments.download', $itemImg)) })"
                    @endif>
                <img src="{{ route('attachments.preview', $itemImg) }}" alt="{{ $itemImg->filename }}" loading="lazy">
                @if($photoCount > 1)<span class="pos-count">{{ $photoCount }}</span>@endif
            </button>
        @else
            <div class="pos-photo" title="Фото у позиции нет"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="M21 16l-5-5L6 20"/></svg></div>
        @endif

        {{-- Что просит клиент --}}
        <div class="min-w-0">
            <div style="display: flex; align-items: flex-start; gap: 6px"><button type="button" class="pos-name" wire:click="togglePositionExpand({{ $item->id }})" title="{{ $isExpanded ? 'Свернуть' : 'Открыть позицию' }}">{{ $item->parsed_name ?: '(без названия)' }}</button>@if($item->parsed_name)<x-copy-button :value="$item->parsed_name" />@endif</div>

            <div class="pos-meta">
                @php $metaParts = array_filter([$item->brand?->name ?: $item->parsed_brand, $item->parsed_article ? 'арт. '.$item->parsed_article : null, $item->kbCategory?->name]); @endphp
                @if($metaParts !== [])<span style="overflow-wrap: anywhere">{{ implode(' · ', $metaParts) }}</span>@endif
                {{-- «в КП / нет в КП» (QuoteCoverageService::itemMarks, 20.11.2026, M-2026-21151): по тем же правилам, что
                     и статус «Частичное КП». «поз. 7» — номер строки в КП. --}}
                @if($qm)
                    <button type="button" wire:click="setTab('quotes')" class="chip {{ match ($qm['state']) { 'quoted' => 'chip-ok', 'open', 'deferred' => 'chip-warn', default => 'chip-neutral' } }}" style="border: 0; cursor: pointer; font-size: 12px"
                            title="{{ match ($qm['state']) {
                                'quoted' => 'Позиция в КП'.($qm['docs'] !== [] ? ' '.implode(', ', $qm['docs']) : '').($qm['lines'] > 1 ? ' — '.$qm['lines'].' строк' : ''),
                                'open' => 'По позиции клиенту ещё не дали КП',
                                'deferred' => 'Клиенту сказали, что по позиции ответим позже',
                                'spare' => 'Строка КП с позицией не связана, но в КП есть предложенная замена',
                                default => 'Позиция закрыта отметкой менеджера',
                            } }} — открыть «КП»">{{ $qm['state'] === 'quoted' ? 'в КП'.($qm['positions'] !== [] ? ', поз. '.implode(', ', $qm['positions']) : '') : match ($qm['state']) { 'open' => 'нет в КП', 'deferred' => 'ответим позже', 'spare' => 'в КП — замена?', default => $qm['label'] } }}</button>
                @endif
                @if($awaiting && $linked)<span class="chip chip-info" style="font-size: 12px" title="Отправлен запрос цены поставщику">ждём поставщика</span>@endif
                @if($waiting && $linked)<span class="chip chip-warn" style="font-size: 12px">ждём ответ клиента</span>@endif
                @if($state['answered'] > 0)<span class="chip chip-ok" style="font-size: 12px" title="Ответы — в «Истории уточнений» под списком">клиент ответил{{ $state['answered'] < $state['asked'] ? ': '.$state['answered'].' из '.$state['asked'] : '' }}</span>@endif
                @if($canRow)<span class="chip chip-warn" style="font-size: 12px" x-show="(drafts[{{ $item->id }}] ?? '').trim() !== ''" x-cloak>вопрос в черновике</span>@endif
                {{-- Варианты на выбор клиенту: сама позиция — вариант 1 (RequestItemVariantService). --}}
                @if($hasVariants)
                    @if($chosenNumber === 1)
                        <span class="chip chip-ok" style="font-size: 12px" title="{{ $variantChosenTitle }}">вариант 1 — выбран клиентом</span>
                        @if($canRow)<button type="button" wire:click="clearItemVariantChoice({{ $item->id }})" class="pos-link" title="Снять отметку о выборе клиента">снять</button>@endif
                    @else
                        <span class="chip chip-neutral" style="font-size: 12px" title="Вариантов на выбор клиенту: {{ $variantCount }}, это первый">вариант 1 из {{ $variantCount }}</span>
                        @if($canRow && $chosenNumber === null)<button type="button" wire:click="chooseItemVariant({{ $item->id }}, null)" class="pos-link" title="Отметить, что клиент выбрал этот вариант">клиент выбрал</button>@endif
                    @endif
                @endif
                @if($_mergedCount > 0)<span style="cursor: help; text-decoration: underline dotted; text-underline-offset: 2px" title="{{ $_mergedTitle }}">объединена из {{ $_mergedCount + 1 }}</span>@endif
            </div>

            {{-- Phase 2.1 — Строка 4: маппинг наследования.
                 child:  «Была в M-NNNN · поз. N · qty X шт» (с qty delta если отличается).
                 parent: «Продолжена в M-NNNN[, M-NNNN]» (children, ссылающиеся на эту позицию).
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
                        <div class="text-[12px] text-violet-700 mt-0.5 flex items-center gap-1 flex-wrap"
                             title="Соответствие позиции в архивной заявке (наследование, источник: {{ $inheritanceLink->mapping_source }}{{ $inheritanceLink->mapping_confidence ? ' · ' . round($inheritanceLink->mapping_confidence * 100) . '%' : '' }})">
                            <span class="inline-flex items-center bg-violet-50 px-1 rounded-sm">Была в</span>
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
                        <div class="text-[12px] text-violet-700 mt-0.5 flex items-center gap-1 flex-wrap"
                             title="Эта позиция продолжается в наследующих заявках">
                            <span class="inline-flex items-center bg-violet-50 px-1 rounded-sm">Продолжена в</span>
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
                <div class="text-[12px] text-amber-700 mt-0.5 flex items-center gap-1 flex-wrap"
                     title="Похожее название и в этих позициях — возможно одна и та же запчасть. Решать вам: удалите лишнюю">
                    <span class="inline-flex items-center bg-amber-50 px-1 rounded-sm">Возможно, дубль позиции</span>
                    @foreach($possibleDupItems as $dup)
                        @php
                            $sim = collect($possibleDups)->firstWhere('item_id', $dup->id)['similarity'] ?? null;
                        @endphp
                        <span class="mono text-amber-900">#{{ $dup->position }}</span>{{ $sim !== null ? ' (' . round($sim * 100) . '%)' : '' }}{{ ! $loop->last ? ',' : '' }}
                    @endforeach
                </div>
            @endif
        </div>

        {{-- Кол-во --}}
        <div class="pos-r tnum" style="font-size: 13px; font-weight: 500">
            {{ rtrim(rtrim((string) $item->parsed_qty, '0'), '.') ?: '—' }} {{ $item->parsed_unit }}
            @if($isMeasured)
                <span class="block pos-hint" title="вторая размерность из заявки">× {{ rtrim(rtrim(number_format((float) $item->parsed_length, 3, '.', ''), '0'), '.') }} {{ $item->parsed_length_unit }}</span>
            @endif
        </div>

        @if($linked)
            {{-- Карточка каталога --}}
            <div class="min-w-0" style="font-size: 13px; line-height: 1.35">
                <div style="display: flex; align-items: center; gap: 6px">
                    @if($mylinkSku)
                        <a href="https://www.mylift.ru/index.php?code={{ urlencode($mylinkSku) }}&fn=view" target="_blank" rel="noopener noreferrer" class="mono text-sky-700 hover:underline" style="font-weight: 600"
                           title="Открыть на mylift.ru{{ $ci ? ' · обновлено '.($ci->last_imported_at?->format('d.m.Y') ?? '—') : '' }}">{{ $mylinkSku }}</a>
                        <x-copy-button :value="$mylinkSku" />
                    @else
                        <span class="mono" title="Карточка исключена из каталога или не загружена">#{{ $item->catalog_item_id }}</span>
                    @endif
                </div>
                @if($ci?->name)
                    <button type="button" class="pos-name" style="font-weight: 400" @click="catOpen = ! catOpen" title="Вся карточка товара — под позицией">{{ $ci->name }}</button>
                @endif
                {{-- Подбор поставил ближайшую к словам клиента, но тот же артикул есть и у других карточек. --}}
                @if($canRow && ! $isExpanded && $state['sameArticle'] > 0)
                    <button type="button" class="pos-link" style="font-weight: 400" wire:click="togglePositionExpand({{ $item->id }})">С этим артикулом ещё {{ $state['sameArticle'] }} {{ trans_choice('карточка|карточки|карточек', $state['sameArticle'], [], 'ru') }}</button>
                @endif
            </div>

            {{-- Цена и наличие --}}
            <div class="pos-r tnum" style="font-size: 13px">
                <div style="font-weight: 500" title="{{ $ci ? 'Из каталога, обновлено '.($ci->last_imported_at?->format('d.m.Y') ?? '—') : '' }}">
                    {{ $price !== null ? $money($price) : 'нет цены' }}
                    @if($price !== null && $isMeasured && $canRow)
                        {{-- Единица расчёта суммы: шт/м/кг. --}}
                        <span x-data="{ open: false }" class="relative inline-block" @click.outside="open = false">
                            <button type="button" @click.stop="open = !open" class="pos-link" title="Единица расчёта суммы — изменить">/ {{ $billingUnit }}</button>
                            <div x-show="open" x-cloak class="pos-menu" style="right: 0; top: 100%; min-width: 110px">
                                @foreach($unitOptions as $unitOption)
                                    <button type="button" @click="open = false" wire:click="editItemField({{ $item->id }}, 'billing_unit', @js($unitOption))" @if($billingUnit === $unitOption) style="font-weight: 600; color: var(--sky-700)" @endif>/ {{ $unitOption }}</button>
                                @endforeach
                            </div>
                        </span>
                    @elseif($price !== null && $isMeasured)
                        <span class="text-fg-3">/ {{ $billingUnit ?? 'шт.' }}</span>
                    @endif
                </div>
                @if($stock !== null)
                    <div style="font-size: 12px; color: {{ $stock > 0 ? 'var(--emerald-700)' : 'var(--amber-700)' }}">{{ $stock > 0 ? $stock.' шт. на складе' : 'нет на складе' }}</div>
                    @if(! ($stock > 0) && $ci->lead_time_days > 0)<div style="font-size: 12px; color: var(--fg-2)" title="Срок поставки под заказ">срок {{ $ci->lead_time_days }} дн.</div>@endif
                @endif
                {{-- «Свободно в пути»: ближайшая партия с датой прихода. --}}
                @if(! empty($ci?->stock_in_transit))
                    @php $lot = $ci->stock_in_transit[0]; @endphp
                    <div style="font-size: 12px; color: var(--sky-700)" title="Свободный остаток в пути, ближайшая партия">в пути {{ $lot['qty'] }}, {{ \Illuminate\Support\Carbon::parse($lot['date'])->format('d.m.y') }}</div>
                @endif
                @if($ci && $ci->is_price_actual === false)<div style="font-size: 12px; color: var(--amber-700)">цена устарела</div>@endif
            </div>

            <div class="pos-r tnum" style="font-size: 13px; font-weight: 600">{{ $total !== null ? $money($total) : '—' }}</div>
        @else
            {{-- Без карточки: что с ней сейчас и быстрая привязка --}}
            <div class="pos-none">
                <div style="flex: 1; min-width: 0; font-size: 13px; line-height: 1.35">
                    <div style="font-weight: 500; color: {{ $toneColor }}">{{ $state['title'] }}</div>
                    @if($state['why'])<div style="margin-top: 1px; color: var(--fg-2); overflow-wrap: anywhere">{{ $state['why'] }}</div>@endif
                    {{-- Похожие карточки: приходят после открытия вкладки (loadNear). Верная среди них — примерно в четверти случаев. --}}
                    @if($canRow && ! $isExpanded && $state['similar'])
                        <div data-near="{{ $item->id }}" wire:key="near-{{ $item->id }}">
                            {{-- Вероятная карточка уже названа строкой выше — её в похожих не повторяем. --}}
                            <template x-for="rest in [(near[{{ $item->id }}] ?? []).filter(c => c.sku !== @js($state['link']))].filter(l => l.length > 0)" :key="rest[0].sku">
                                <button type="button" class="pos-link" style="font-weight: 400; overflow-wrap: anywhere" title="Открыть позицию: фото, цены и «Привязать»" x-on:click="$wire.togglePositionExpand({{ $item->id }})">
                                    {{ $state['near'] }}: <span class="mono" style="font-weight: 600" x-text="rest[0].sku"></span> <span x-text="rest[0].name"></span><span x-text="rest.length > 1 ? ' и ещё ' + (rest.length - 1) : ''"></span>
                                </button>
                            </template>
                        </div>
                    @endif
                </div>
                @if($canRow && ! $isExpanded)
                    @if($state['link'])
                        <button type="button" class="btn btn-sm pos-sky" style="flex: none" wire:click="linkItemCatalogBySku({{ $item->id }}, @js($state['link']))" wire:loading.attr="disabled" wire:target="linkItemCatalogBySku">Привязать</button>
                    @else
                        <div x-data="{ sku: @js($mylinkSku ?? '') }" style="display: flex; gap: 6px; flex: none">
                            <input type="text" class="pos-in" style="width: 98px; height: 28px; padding: 0 8px" placeholder="M-артикул" aria-label="M-артикул для привязки" x-model.trim="sku" @keydown.enter.prevent="if (sku) $wire.linkItemCatalogBySku({{ $item->id }}, sku)">
                            <button type="button" class="btn btn-sm" style="width: 88px" @click="sku ? $wire.linkItemCatalogBySku({{ $item->id }}, sku) : $wire.togglePositionExpand({{ $item->id }})" x-text="sku ? 'Привязать' : 'Подобрать'">Подобрать</button>
                        </div>
                    @endif
                @endif
            </div>
        @endif

        <div style="display: flex; justify-content: flex-end; gap: 2px">
            <button type="button" class="pos-ico" wire:click="togglePositionExpand({{ $item->id }})" aria-expanded="{{ $isExpanded ? 'true' : 'false' }}" title="{{ $isExpanded ? 'Свернуть' : 'Открыть: правка, подбор, вопросы клиенту' }}">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" @if($isExpanded) style="transform: rotate(180deg)" @endif><path d="M6 9l6 6 6-6"/></svg>
            </button>
            {{-- Меню «⋮» — одно на весь список (_position-menu): копия у каждой позиции давала четверть разметки вкладки. --}}
            @if($canEditItems ?? false)
                <button type="button" class="pos-ico" data-row-menu="{{ $item->id }}"
                        data-flags="{{ ($item->parsed_name || $item->parsed_article ? 'a' : '').($linked ? 'c' : '').($qaStatus === 'internal_catalog_pending' ? 'p' : '').($item->is_active ? 'v' : '') }}"
                        data-article="{{ $item->parsed_article }}"
                        data-label="{{ \Illuminate\Support\Str::limit($item->parsed_name ?: 'позиция '.$item->position, 40) }}"
                        @click="toggleRowMenu($el)" title="Другие действия">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="12" cy="19" r="1.6"/></svg>
                </button>
            @endif
        </div>
    </div>

    {{-- ВАРИАНТЫ НА ВЫБОР (07.12.2026): строки 2, 3… в тех же колонках, что позиция; цена и остаток — из каталога.
         Поставщикам не уходят, позицией не считаются; клиент берёт один — по счёту или отметкой менеджера. --}}
    @if($hasVariants || $canRow)
        {{-- Вариантов нет — строка ввода собирается, только когда её открыли (template). Ключ меняется с первым вариантом:
             блок заменяется целиком, а не сшивается с открытой строкой. --}}
        <div wire:key="item-variants-{{ $item->id }}-{{ $hasVariants ? 1 : 0 }}">
        {!! $hasVariants ? '' : '<template x-if="varOpen">' !!}
        <div style="border-top: 1px dashed var(--border-strong)">
            @foreach($variants as $variant)
                @php
                    $vci = $variant->catalogItem;
                    $vTotal = $variant->total($item);
                    $vChosen = $chosenNumber === $variant->position;
                @endphp
                <div wire:key="item-variant-{{ $variant->id }}" class="pos-grid" style="padding-block: 5px;{{ $chosenNumber !== null && ! $vChosen ? 'opacity:.55' : '' }}">
                    <div></div>
                    <div class="pos-hint" title="Вариант на выбор клиенту">вар. {{ $variant->position }}</div>
                    <div class="min-w-0" style="font-size: 13px; line-height: 1.35">
                        {{ $variant->name }}
                        <div class="pos-meta">
                            @if($variant->brand || $variant->article || $variant->note)<span>{{ implode(' · ', array_filter([$variant->brand, $variant->article ? 'арт. '.$variant->article : null, $variant->note])) }}</span>@endif
                            @if($vChosen)
                                <span class="chip chip-ok" style="font-size: 12px" title="{{ $variantChosenTitle }}">выбран клиентом</span>
                                @if($canRow)<button type="button" wire:click="clearItemVariantChoice({{ $item->id }})" class="pos-link" title="Снять отметку о выборе клиента">снять</button>@endif
                            @elseif($canRow && $chosenNumber === null)
                                <button type="button" wire:click="chooseItemVariant({{ $item->id }}, {{ $variant->id }})" class="pos-link" title="Отметить, что клиент выбрал этот вариант">клиент выбрал</button>
                            @endif
                        </div>
                    </div>
                    <div></div>
                    <div class="min-w-0" style="font-size: 13px">
                        @if($vci)
                            <a href="https://www.mylift.ru/index.php?code={{ urlencode($vci->sku) }}&fn=view" target="_blank" rel="noopener noreferrer" class="mono text-sky-700 hover:underline" style="font-weight: 600" title="Открыть на mylift.ru · «{{ $vci->name }}»">{{ $vci->sku }}</a>
                            <x-copy-button :value="$vci->sku" />
                        @else
                            <span class="pos-hint">Без карточки каталога, цены нет</span>
                        @endif
                    </div>
                    <div class="pos-r tnum" style="font-size: 13px">
                        @if($vci)
                            <div title="Из каталога, обновлено {{ $vci->last_imported_at?->format('d.m.Y') ?? '—' }}">{{ $vci->price !== null ? $money($vci->price) : 'нет цены' }}</div>
                            @if($vci->stock_available !== null)<div style="font-size: 12px; color: {{ $vci->stock_available > 0 ? 'var(--emerald-700)' : 'var(--amber-700)' }}">{{ $vci->stock_available > 0 ? $vci->stock_available.' шт. на складе' : 'нет на складе'.($vci->lead_time_days > 0 ? ', '.$vci->lead_time_days.' дн.' : '') }}</div>@endif
                            @if($vci->is_price_actual === false)<div style="font-size: 12px; color: var(--amber-700)">цена устарела</div>@endif
                        @endif
                    </div>
                    <div class="pos-r tnum" style="font-size: 13px">{{ $vTotal !== null ? $money($vTotal) : '' }}</div>
                    <div class="pos-r">
                        @if($canRow)
                            <button type="button" class="pos-ico" wire:click="removeItemVariant({{ $variant->id }})" wire:confirm="Удалить вариант {{ $variant->position }} «{{ \Illuminate\Support\Str::limit($variant->name, 40) }}»?" title="Удалить вариант"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
                        @endif
                    </div>
                </div>
            @endforeach

            {{-- Добавить вариант: M-артикул каталога (название, бренд, цена — из карточки) или название свободным текстом. --}}
            @if($canRow)
                <div x-data="{ sku: '', name: '' }" style="padding: 6px 16px 8px 138px; font-size: 13px">
                    <template x-if="!varOpen">
                        <button type="button" @click="varOpen = true" class="pos-link">Добавить вариант</button>
                    </template>
                    <template x-if="varOpen">
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="text-fg-2">Вариант {{ $variantCount + 1 }}:</span>
                            <input type="text" x-model.trim="sku" placeholder="M-артикул" class="pos-in" style="width: 110px; height: 28px"
                                   @keydown.enter.prevent="$wire.addItemVariant({{ $item->id }}, sku, name).then(() => { sku = ''; name = '' })">
                            <span class="text-fg-2">или</span>
                            <input type="text" x-model="name" placeholder="название, бренд, артикул" class="pos-in" style="width: 280px; height: 28px"
                                   @keydown.enter.prevent="$wire.addItemVariant({{ $item->id }}, sku, name).then(() => { sku = ''; name = '' })">
                            <button type="button" class="btn btn-sm" @click="$wire.addItemVariant({{ $item->id }}, sku, name).then(() => { sku = ''; name = '' })" wire:loading.attr="disabled" wire:target="addItemVariant">Добавить</button>
                            <button type="button" class="pos-link" @click="varOpen = false; sku = ''; name = ''">Отмена</button>
                        </div>
                    </template>
                </div>
            @endif
        </div>
        {!! $hasVariants ? '' : '</template>' !!}
        </div>
    @endif

    @if($isExpanded)
        {{-- Ключ — с карточкой каталога: привязали или отвязали из строки — раскрытая позиция собирается заново. --}}
        <livewire:requests.items.position-panel :request-id="$item->request_id" :item-id="$item->id" :key="'position-panel-'.$item->id.'-'.($item->catalog_item_id ?: 0)" />
    @endif

    {{-- Раскрываемая полная карточка товара каталога (как в разделе «Каталог»).
         Toggle — клик по названию карточки в строке. Full-width под позицией. --}}
    @if($ci)
        {{-- Карточка приходит отдельным запросом, когда её раскрыли (loadCard, CatalogItemCardController). Вложенный
             компонент у каждой позиции, даже ленивый, стоил серверу 0,8 мс, браузеру — запуска ещё 60 компонентов. --}}
        <div x-show="catOpen" x-cloak x-effect="catOpen && loadCard($el)" wire:ignore
             wire:key="item-card-{{ $item->id }}-{{ $ci->id }}" data-card-url="{{ route('catalog.item-card', $ci->id) }}"
             class="border-t border-border-subtle px-3 pb-3 pt-1"
             style="background: var(--bg-selected); box-shadow: inset 3px 0 0 var(--sky-500); overflow-x: auto;">
            <div class="text-[12.5px] text-fg-3" style="padding:10px 4px">Загружаю карточку товара…</div>
        </div>
    @endif
</article>
