{{-- Строка предложения в позиции «Актуализации цен» (дизайн «Актуализация цен», 10.2026). Ожидает $r (строка
     предложения), $it (позиция), $chosen (id выбранного предложения позиции), $best (id лучшего оригинала),
     $only (у позиции одно годное предложение; не используется), $pos (PricePosition|null), $reopened (позиция вернулась с новым).
     Строки всегда белые: статус позиции — только в её шапке. --}}
@php
    $tz = config('app.timezone');
    $kind = $r['kind'] ?? 'original';
    $ignored = $r['ignored'] ?? false;
    $isChosen = $chosen === $r['id'];
    $cl = $this->clarifications[$r['id']] ?? null;
    $clState = $cl['state'] ?? null;
    $clWaiting = $clState === \App\Services\QuoteParts\OfferClarifications::WAITING;
    // «новое»: пришло после завершения сбора цен и ещё не выгружено.
    $isNew = $reopened && $pos?->closed_at && $r['created'] && $r['created']->gt($pos->closed_at)
        && ! ($pos->exported_at && $pos->exported_at->gt($r['created']));
    $wasBought = $reopened && $isChosen && (int) ($pos?->closed_offer['offer_id'] ?? 0) === $r['id'];
    $tiers = collect($r['tiers'])->filter(fn ($t) => isset($t['price']))->sortBy(fn ($t) => (float) ($t['min_qty'] ?? 1))->values();
    $moq = (float) ($tiers->first()['min_qty'] ?? 1);
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ' '), '0'), ',');
    $money = fn ($v) => number_format((float) $v, 2, ',', ' ');
    $terms = array_values(array_filter([
        $r['price_for'] ?? null,
        $r['valid'] ? 'до '.$r['valid']->format('d.m.Y') : null,
        ($r['incoterm'] ?? null) ? 'условия '.$r['incoterm'] : null,
        $r['lead'] !== null ? 'поставка '.$r['lead'].' дн.' : null,
        $moq > 1 ? 'мин. партия '.$num($moq) : null,
    ]));

    $nLetters = $this->threadCounts[$r['id']] ?? null;
@endphp
<div wire:key="po-{{ $r['id'] }}" class="pa-offer">
    <div class="pa-grid pa-row">
        <div class="pa-col" style="opacity: {{ $ignored || $r['stale'] ? .55 : 1 }}">
            <div class="pa-who">
                <span class="pa-sup">{{ $r['supplier'] }}</span>
                @if(! empty($r['origin']))<span class="pa-meta" title="Цена агента — от этого поставщика">→ {{ $r['origin'] }}</span>@endif
                @if($isNew)<span class="pa-pill pa-pill-new">новое</span>@endif
                @if($best === $r['id'])<span class="pa-pill pa-pill-ok">лучшее</span>@endif
                @if($r['stale'])<span class="pa-pill pa-pill-neutral">устарело</span>@endif
            </div>
            {{-- Цена агента: под каким поставщиком она уйдёт в 1С (AgentSupplierService). Не указан — спросим перед выгрузкой. --}}
            @if((! empty($r['origin']) || in_array($r['key'], $this->agentKeys, true)) && ! $ignored && ! $r['stale'])
                @php $es = $r['export_supplier'] ?? null; $canSet = \App\Livewire\QuoteParts\PriceRequest::canSend(); @endphp
                <span class="pa-meta">в 1С: @if($es)<b style="font-weight: 600; color: var(--fg-1)">{{ $es['name'] }}</b>{{ $es['agent'] ? ' (агент)' : '' }}@elseif(! $canSet)поставщик не указан@endif
                    @if($canSet)<button type="button" class="pa-link" style="display: inline" wire:click="$dispatch('qp-export-suppliers', { offerIds: [{{ $r['id'] }}] })"
                        title="Под каким поставщиком эта цена уйдёт в 1С">{{ $es ? 'изменить' : 'указать поставщика' }}</button>@endif</span>
            @endif
            <span class="pa-meta">{{ $r['at']?->timezone($tz)->format('d.m H:i') }} · {{ \App\Models\QuotePartsOffer::sourceLabel($r['source']) }}</span>
            @if($r['key'])
                <button type="button" wire:click="$dispatch('qp-thread-offer', { offerId: {{ $r['id'] }} })" class="pa-link"
                        title="{{ $r['rfq_remote_id'] ? 'Переписка с поставщиком по запросу '.$r['rfq_tag'] : 'Обращения к поставщику через QuoteParts' }}">✉ {{ $r['rfq_remote_id'] ? 'переписка'.($nLetters ? ' ('.$nLetters.')' : '') : 'обращения' }}</button>
            @endif
        </div>

        <div class="pa-col pa-price" style="opacity: {{ $ignored || $r['stale'] ? .55 : 1 }}">
            <span class="pa-kind {{ $kind === 'original' ? 'is-orig' : 'is-dev' }}">{{ $kind === 'original' ? 'оригинал' : mb_strtolower(\App\Models\QuotePartsOffer::kindLabel($kind)) }}</span>
            {{-- Цена и «✎» рядом: правильная цена для 1С вручную (UniSystem M16131, 20.11.2026: разбор взял итог с
                 доставкой и НДС). Заданная вручную — в строке, цена поставщика — ниже. --}}
            <div wire:key="po-price-{{ $r['id'] }}-{{ $r['price'] }}" x-data="{ edit: false, v: @js($r['price'] !== null ? $money($r['price']) : '') }" style="display: flex; flex-direction: column; align-items: flex-end; gap: 2px;">
                <div style="display: flex; align-items: baseline; gap: 4px; justify-content: flex-end;">
                    <div style="display: flex; flex-direction: column; align-items: flex-end;">
                        @if($tiers->count() > 1 && ! $r['manual'])
                            @foreach($tiers as $t)
                                <span class="pa-amount">{{ $money($t['price']) }} {{ $r['currency'] }}<span class="pa-from"> от {{ $num($t['min_qty'] ?? 1) }}</span></span>
                            @endforeach
                        @else
                            <span class="pa-amount" @if($r['manual']) style="color: var(--sky-700);" title="Цена для 1С указана вручную" @endif>{{ $r['price'] !== null ? $money($r['price']).' '.$r['currency'] : '—' }}</span>
                        @endif
                    </div>
                    @unless($r['stale'])
                        <button type="button" x-on:click="edit = ! edit" class="pa-link" style="align-self: center; font-size: 13px; line-height: 1;" title="Задать правильную цену для 1С вручную">✎</button>
                    @endunless
                </div>
                <div x-show="edit" x-cloak x-on:click.outside="edit = false" x-on:keydown.escape.window="edit = false" class="pa-pop">
                    <div class="pa-pop-head">
                        <span class="pa-pop-title">Цена для 1С</span>
                        <button type="button" x-on:click="edit = false" class="pa-pop-x" title="Закрыть" aria-label="Закрыть">✕</button>
                    </div>
                    <label class="pa-pop-field">
                        <input type="text" inputmode="decimal" x-model="v" class="pa-input" aria-label="Цена для 1С"
                               x-on:keydown.enter="$wire.setManualPrice({{ $r['id'] }}, v); edit = false">
                        <span class="pa-pop-unit">{{ $r['currency'] }}</span>
                    </label>
                    <div class="pa-pop-actions">
                        @if($r['manual'])<button type="button" class="pa-btn pa-btn-link" style="height: 26px; padding: 0 4px;" x-on:click="$wire.setManualPrice({{ $r['id'] }}, ''); edit = false" title="Вернуть цену поставщика">снять</button>@else<span></span>@endif
                        <button type="button" class="pa-btn pa-btn-secondary" style="height: 26px;" x-on:click="$wire.setManualPrice({{ $r['id'] }}, v); edit = false">Применить</button>
                    </div>
                </div>
            </div>
            @if($r['manual'])
                <span class="pa-meta" title="Цена поставщика как пришла; в 1С уйдёт цена выше">поставщик: {{ $r['manual']['supplier_price'] !== null ? $money($r['manual']['supplier_price']).' '.$r['currency'] : '—' }} · вручную</span>
            @endif
            {{-- Российский поставщик назвал цену без НДС, а работает с НДС: отметка — о поставщике, пересчитываются все его
                 цены без НДС (SupplierVatService). Кто работает без НДС, того не отмечают. --}}
            @if(! empty($r['vat']) && ! $r['manual'])
                @php $vatOn = $r['vat']['percent'] !== null; $vatRate = $num($r['vat']['percent'] ?? \App\Services\QuoteParts\SupplierVatService::rate()); @endphp
                @if($vatOn)<span class="pa-meta" title="Цена поставщика как пришла; в 1С уйдёт цена выше">без НДС: {{ $money($r['vat']['supplier_price']) }}</span>@endif
                @if(! $r['stale'] && $r['key'] && \App\Livewire\QuoteParts\PriceRequest::canSend())
                    <label class="pa-meta" wire:key="po-vat-{{ $r['id'] }}-{{ $vatOn ? 1 : 0 }}" style="display: inline-flex; align-items: center; gap: 4px; cursor: pointer; white-space: nowrap; color: var(--fg-2)"
                           title="{{ $r['supplier'] }} работает с НДС: прибавлять НДС ко всем ценам этого поставщика, названным без НДС. Цены с НДС не изменятся. Отметка действует и для следующих предложений">
                        <input type="checkbox" @checked($vatOn) wire:loading.attr="disabled" wire:target="setVatOnExport" x-on:change="$wire.setVatOnExport({{ $r['id'] }}, $event.target.checked)"> + НДС {{ $vatRate }}%</label>
                @endif
            @endif
            @if($r['rub'] !== null)<span class="pa-meta">≈ {{ number_format($r['rub'], 0, ',', ' ') }} ₽</span>@endif
            {{-- Пересчёт на нашу единицу (M31632: OTI дал цену за 1 ступень, позиция — комплект на 10): выше — цена нашей
                 единицы, она и уйдёт в 1С; цена поставщика — строкой ниже и в комментарии. --}}
            @if($r['unit'])
                <span class="pa-meta" title="Цена поставщика пересчитана на нашу единицу — в 1С уйдёт цена выше">поставщик: {{ $money($r['unit']['supplier_price']) }} {{ $r['currency'] }} за {{ $num($r['unit']['from']) }} → ×{{ $num($r['unit']['to'] / $r['unit']['from']) }}</span>
            @endif
            {{-- «Пересчитать» — только когда поставщик дал цену за другое количество (за кусок 135 м, упаковку, набор)
                 или пересчёт уже сделан. Просто непохожая на закупку цена пересчёта не требует — метку «проверьте
                 единицу» по сравнению с закупкой убрали (решение заказчика 19.11.2026, M26691). --}}
            @if(! $r['stale'] && $r['price'] !== null && ($r['unit'] || (float) ($r['price_for_qty'] ?? 0) > 1))
                @php
                    $uFrom = $r['unit']['from'] ?? ($r['price_for_qty'] ?? 1);
                    $uTo = $r['unit']['to'] ?? 1;
                @endphp
                <div x-data="{ open: false, from: @js($num($uFrom)), to: @js($r['unit'] ? $num($uTo) : '') }" style="display: flex; flex-direction: column; align-items: flex-end; gap: 4px;">
                    <button type="button" class="pa-link" style="align-self: flex-end;" x-on:click="open = ! open"
                            title="Поставщик дал цену не за нашу единицу (за штуку вместо комплекта, за кусок вместо метра) — пересчитать для выгрузки в 1С">⇄ {{ $r['unit'] ? 'пересчёт' : 'пересчитать' }}</button>
                    <div x-show="open" x-cloak x-on:click.outside="open = false" x-on:keydown.escape.window="open = false" class="pa-pop">
                        <div class="pa-pop-head">
                            <span class="pa-pop-title">Пересчёт единицы</span>
                            <button type="button" x-on:click="open = false" class="pa-pop-x" title="Закрыть" aria-label="Закрыть">✕</button>
                        </div>
                        <label class="pa-pop-row">цена поставщика за
                            <input type="text" inputmode="decimal" x-model="from" class="pa-input"></label>
                        <label class="pa-pop-row">нужна цена за
                            <input type="text" inputmode="decimal" x-model="to" class="pa-input"></label>
                        <div class="pa-pop-actions">
                            @if($r['unit'])<button type="button" class="pa-btn pa-btn-link" style="height: 26px; padding: 0 4px;" x-on:click="$wire.setUnit({{ $r['id'] }}, null, null); open = false" title="Убрать пересчёт">снять</button>@else<span></span>@endif
                            <button type="button" class="pa-btn pa-btn-secondary" style="height: 26px;" x-on:click="$wire.setUnit({{ $r['id'] }}, from, to); open = false">Применить</button>
                        </div>
                    </div>
                </div>
            @endif
        </div>

        <div class="pa-col pa-terms" style="opacity: {{ $ignored || $r['stale'] ? .55 : 1 }}">
            @forelse($terms as $i => $t)
                {{-- Длинные условия («цена за 135 m (≈ …)», «условия EXW Europe») переносятся, а не лезут в комментарий. --}}
                <span style="{{ $i > 0 ? 'color: var(--fg-3);' : '' }}{{ mb_strlen($t) > 16 ? ' white-space: normal; overflow-wrap: anywhere' : '' }}">{{ $t }}</span>
            @empty
                <span style="color: var(--fg-4)">—</span>
            @endforelse
        </div>

        <div class="pa-col" style="gap: 6px">
            @php $orig = $r['original'] ?? []; @endphp
            @if($kind !== 'original' && $r['product'])<span class="pa-note" @if(isset($orig['brand']) || isset($orig['part_number'])) title="Оригинал: {{ trim(($orig['brand'] ?? '').' '.($orig['part_number'] ?? '')) }}" @endif>{{ \App\Models\QuotePartsOffer::kindLabel($kind) }}: <span class="mono">{{ $r['product'] }}</span></span>@endif
            @if(! empty($r['photos']))
                {{-- Фото от поставщика — во встроенном просмотрщике, листаются стрелками. --}}
                @php $gallery = collect($r['photos'])->values()->map(fn ($u, $i) => ['src' => $u, 'name' => $r['supplier'].' · фото '.($i + 1), 'dl' => $u])->all(); @endphp
                <span class="pa-note" style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center">
                    @foreach($gallery as $i => $ph)
                        <a href="{{ $ph['src'] }}" x-on:click.prevent="$dispatch('open-image', {{ \Illuminate\Support\Js::from(['items' => $gallery, 'index' => $i]) }})"
                           title="Фото от поставщика" style="display: block; width: 44px; height: 44px; border: 1px solid var(--border); border-radius: 4px; overflow: hidden; cursor: zoom-in">
                            <img src="{{ $ph['src'] }}" alt="" loading="lazy" style="width: 100%; height: 100%; object-fit: cover"></a>
                    @endforeach
                    <span style="color: var(--fg-3); font-size: 12px">фото поставщика</span>
                </span>
            @endif
            @if(! empty($r['description']))<span class="pa-note" @isset($orig['description']) title="Оригинал: {{ $orig['description'] }}" @endisset>Наименование поставщика: <b style="font-weight: 600; color: var(--fg-1)">{{ $r['description'] }}</b>@isset($orig['description'])<span style="color: var(--fg-4); font-size: 11px"> · перевод</span>@endisset</span>@endif
            {{-- Перенесено с другой позиции: поставщик предложил это на запрос по ней. --}}
            @if($r['moved'] ?? null)
                <span class="pa-note">↪ {{ $r['moved'] }}@if(\App\Livewire\QuoteParts\PriceRequest::canSend()) · <button type="button" class="pa-link" style="display: inline" wire:click="moveOfferBack({{ $r['id'] }})" wire:loading.attr="disabled"
                    wire:confirm="Вернуть предложение к позиции, на запрос по которой оно пришло?">вернуть обратно</button>@endif</span>
            @endif
            @if($r['note'])<span class="pa-note" @isset($orig['note']) title="Оригинал: {{ $orig['note'] }}" @endisset>{{ ($r['entered'] ?? false) ? 'Примечание' : 'Поставщик' }}: «{{ $r['note'] }}»@isset($orig['note'])<span style="color: var(--fg-4); font-size: 11px"> · перевод</span>@endisset</span>@endif
            @if($clState === \App\Services\QuoteParts\OfferClarifications::ANSWERED)
                <span class="pa-pill pa-pill-info" style="align-self: flex-start; font-size: 12px; font-weight: 500; padding: 2px 8px">↩ ответил на уточнение {{ $cl['answered_at']->timezone($tz)->format('d.m H:i') }} — решите по ответу</span>
            @elseif($clWaiting)
                <span class="pa-note" style="color: var(--status-attn-fg)">Задан уточняющий вопрос — ждём ответа до {{ $cl['until']->timezone($tz)->format('d.m H:i') }}.</span>
            @elseif($cl)
                <span class="pa-note" style="color: var(--fg-3)">На уточнение не ответил за рабочий день.</span>
            @endif
            @if(! ($it['ckey'] ?? $r['cid']))
                <span class="pa-note" style="color: var(--status-attn-fg)">Нет в каталоге 1С — укажите M-артикул в шапке позиции, когда он станет известен.</span>
            @else
                {{-- Комментарий в выгрузке 1С: собран из предложения, снабжение может поправить (сохраняется при уходе из поля). --}}
                @php $exportComment = (string) ($r['export_comment'] ?? (isset($r['offer']) ? \App\Services\Procurement\PriceExportService::offerComment($r['offer']) : '')); @endphp
                {{-- Ключ — по тексту: собранный комментарий меняется вместе с ценой, НДС, поставщиком, а Alpine хранит прежний. --}}
                <div wire:key="po-comment-{{ $r['id'] }}-{{ md5($exportComment) }}" x-data="{ v: @js($exportComment), saved: @js($exportComment) }" class="pa-col" style="gap: 2px">
                    <input type="text" x-model="v" placeholder="комментарий для 1С" class="pa-input" title="Комментарий к этой цене в выгрузке 1С"
                           x-on:blur="if (v !== saved) { saved = v; $wire.saveComment({{ $r['id'] }}, v) }" x-on:keydown.enter="$el.blur()">
                    @if($r['comment_edited'] ?? false)
                        <span class="pa-meta" style="font-size: 11px">поправлено · <button type="button" wire:click="saveComment({{ $r['id'] }}, null)" class="pa-link">вернуть собранный</button></span>
                    @endif
                </div>
            @endif
        </div>

        <div class="pa-col pa-decide">
            @if($ignored)
                <span class="pa-state is-neutral"><span class="dot"></span>игнорируем</span>
                <button type="button" wire:click="ignore({{ $r['id'] }}, false)" class="pa-btn pa-btn-link">вернуть</button>
            @elseif($isChosen)
                <span class="pa-state is-ok"><span class="dot"></span>{{ $wasBought ? 'закупали · выгружено '.$pos->closed_at->timezone($tz)->format('d.m H:i') : ($pos?->in_export_at && $pos?->exported_at ? 'закупаем · выгружено' : 'закупаем') }}</span>
                <button type="button" wire:click="clearChoice(@js($it['ckey'] ?? $r['cid']))" class="pa-btn pa-btn-link" title="Снять выбор поставщика">вернуть</button>
            @elseif($clWaiting)
                <span class="pa-state is-info"><span class="dot"></span>запрошено уточнение</span>
                <button type="button" wire:click="clearClarification({{ $r['id'] }})" class="pa-btn pa-btn-link" title="Снять ожидание ответа и решить сейчас">вернуть</button>
            @else
                @if(($it['ckey'] ?? $r['cid']) && $r['key'] && ! $r['stale'])
                    <button type="button" wire:click="choose({{ $r['id'] }})" class="pa-btn pa-btn-secondary"
                            title="Закупаем у этого поставщика — идёт в выгрузку 1С как выбранный{{ $kind !== 'original' ? '; '.mb_strtolower(\App\Models\QuotePartsOffer::kindLabel($kind)).' — как цена позиции, с примечанием' : '' }}">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>Закупаем здесь</button>
                @endif
                @if($r['key'])
                    <button type="button" wire:click="$dispatch('qp-thread-offer', { offerId: {{ $r['id'] }} })" class="pa-btn pa-btn-secondary" title="Уточнить у поставщика — переписка по запросу или обращение">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>Уточнить</button>
                @endif
                <div class="pa-minor">
                @if(! $r['stale'] && \App\Livewire\QuoteParts\PriceRequest::canSend())
                    @if($r['entered'] ?? false)
                        <button type="button" wire:click="withdrawEntered({{ $r['id'] }})" wire:confirm="Убрать цену, внесённую вручную? В выгрузку 1С она не пойдёт."
                                class="pa-btn pa-btn-ghost" title="Цену внесли по ошибке — убрать">Убрать</button>
                    @elseif($section !== 'closed')
                        <button type="button" wire:click="$dispatch('qp-offer-move', { offerId: {{ $r['id'] }} })" class="pa-btn pa-btn-ghost"
                                title="Поставщик предложил товар, который есть у нас в каталоге под другим M-артикулом, — перенести предложение на ту позицию">Перенести…</button>
                    @endif
                @endif
                @unless($r['stale'] || ($r['entered'] ?? false))
                    <button type="button" wire:click="ignore({{ $r['id'] }}, true)" wire:confirm="Игнорировать это предложение? Его цена не пойдёт в выгрузку 1С."
                            class="pa-btn pa-btn-ghost" title="Поставщик предложил не то — цена не пойдёт в выгрузку 1С и в выбор">Игнорировать</button>
                @endunless
                </div>
            @endif
        </div>
    </div>
</div>
