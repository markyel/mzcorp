{{-- Позиция «Актуализации цен» и её предложения (дизайн «Актуализация цен», 10.2026). Ожидает $it, $section:
     new — сбор цен завершён, пришло новое предложение; ready — готово к актуализации; wait — ждём ответа и отказы.
     Статус позиции — цвет шапки и полоса слева; строки предложений всегда белые. Справа в шапке — «+ В выгрузку»
     той же ширины, что колонка решений (не прыгает). --}}
@php
    // Поля строки (кого спросили, «ждём ответ», «дослать группе»…) — только для позиции на экране (PriceOffers::details).
    $it = $this->details($it);
    $tz = config('app.timezone');
    $card = $it['cid'] ? ($this->openCards[$it['cid']] ?? null) : null;
    $last = $it['cid'] ? $this->lastPurchases->get($it['cid']) : null;
    $pos = $this->positionOf((string) $it['sku']);
    ['chosen' => $chosen] = $this->stateOf($it);
    $live = $it['offers']->reject(fn ($r) => $r['stale'] || ($r['ignored'] ?? false));
    // «Лучшее» — самое дешёвое из оригиналов, когда их хотя бы два.
    $originals = $live->filter(fn ($r) => ($r['kind'] ?? 'original') === 'original' && $r['rub'] !== null);
    $best = $originals->count() > 1 ? $originals->sortBy('rub')->first()['id'] : null;
    $only = $live->count() === 1;
    $suppliers = $it['offers']->pluck('key')->filter()->unique()->count();
    $movedOut = $it['moved_out'] ?? collect();
    $refusedAll = $it['offers']->isEmpty() && ($it['mail'] ?? collect())->isEmpty() && $movedOut->isEmpty()
        && ($it['declines']->isNotEmpty() || ($it['mail_declines'] ?? collect())->isNotEmpty()) && ($it['waiting'] ?? []) === [];
    $status = match (true) {
        $section === 'new' => 'new',
        $section === 'ready' => 'ready',
        $refusedAll => 'refused',
        default => 'wait',
    };
    $answered = $it['asked'] !== null
        ? 'ответили '.$it['offered'].' из '.$it['asked'].($it['declined'] ? ' · отказ '.$it['declined'] : '').($it['offers']->count() > $suppliers && $suppliers > 0 ? ' · предложений '.$it['offers']->count() : '')
        : 'без запроса · предложений '.$it['offers']->count();
    $rub = fn ($v) => number_format((float) $v, 0, ',', ' ');
    // Карточка заявки: предложения свёрнуты, в шапке — итог (PriceOffers::cardSummary). Что раскрыто, помнит страница
    // (price-offers-card, shown): обновление данных раскрытое не сворачивает, завершение сбора — сворачивает.
    $fold = $this->requestId !== null;
    $fkey = $it['sku'].($section === 'closed' ? ':closed' : '');
    $sum = $fold ? $this->cardSummary($it, $chosen) : null;
@endphp
<div wire:key="poi-{{ $fold ? 'card' : $section }}-{{ $it['sku'] }}" class="pa-pos is-{{ $status }}{{ $fold ? ' can-fold' : '' }}" @if($fold) x-bind:class="{ 'is-open': shown[@js($fkey)] }" @endif>
    <div class="pa-head" @if($fold) style="cursor: pointer" x-on:click="if (! $event.target.closest('button, input, a') && ! String(getSelection())) flip(@js($fkey))" @endif>
        <div class="pa-head-main">
            @if($it['cid'])
                <button type="button" wire:click="toggleItem({{ $it['cid'] }})" class="pa-sku" title="Карточка каталога">
                    <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="transition: transform 120ms; transform: rotate({{ $card ? 90 : 0 }}deg)"><path d="m9 18 6-6-6-6"/></svg>{{ $it['sku'] }}</button>
            @else
                <span class="pa-sku" style="cursor: default">{{ $it['sku'] ?: '—' }}</span>
            @endif
            @if($it['name'])<span class="pa-name">{{ $it['name'] }}</span>@endif
            {{-- В карточке заявки — цены по прежней карточке позиции (её отвязали или перепривязали после запроса цен). --}}
            @if(($prevOf = $this->requestPreviousSkus[mb_strtoupper((string) $it['sku'])] ?? null) !== null)
                <span class="pa-dim" style="font-size: 12px; white-space: nowrap" title="Цены спрашивали по этой карточке, потом позицию {{ $prevOf }} от неё отвязали или перепривязали — это цены не за текущую карточку позиции">прежняя карточка поз. {{ $prevOf }}</span>
            @endif
            {{-- Новая позиция (T-…): M-артикул, когда он стал известен. Есть в каталоге — привяжется к карточке,
                 нет — цены выгрузятся под ним, к карточке позиция привяжется, когда 1С выгрузит товар. --}}
            @if(! $it['cid'] && str_starts_with((string) $it['sku'], 'T-') && $section !== 'closed')
                @if($it['draft_sku'] ?? null)
                    <span style="display: inline-flex; align-items: center; gap: 6px; white-space: nowrap" title="M-артикул указан снабжением; в каталоге 1С пока нет — цены выгрузятся под ним">
                        <span class="pa-dim">→</span><b class="mono" style="font-weight: 600">{{ $it['draft_sku'] }}</b>
                        <span class="pa-dim" style="font-size: 12px">новый, в каталоге пока нет</span>
                        <button type="button" wire:click="clearDraftSku(@js($it['sku']))" class="pa-btn pa-btn-link" style="height: 20px">снять</button>
                    </span>
                @else
                    <span x-data="{ v: '' }" style="display: inline-flex; align-items: center; gap: 4px">
                        <input type="text" x-model="v" placeholder="M-артикул" class="pa-input" style="width: 110px; height: 26px"
                               title="Когда M-артикул станет известен: есть в каталоге — позиция привяжется к карточке, нет — цены выгрузятся под ним"
                               x-on:keydown.enter="if (v.trim()) $wire.setDraftSku(@js($it['sku']), v.trim())">
                        <button type="button" x-on:click="if (v.trim()) $wire.setDraftSku(@js($it['sku']), v.trim())" class="pa-btn pa-btn-secondary" style="height: 26px">Указать</button>
                    </span>
                @endif
            @endif
            <span class="pa-answered">{{ $answered }}</span>
            @if($it['requested_at'])<span class="pa-dim">запрос {{ $it['requested_at']->timezone($tz)->format('d.m H:i') }}</span>@endif
            @if($section === 'wait' && $it['wait_until'])<span style="color: var(--status-attn-fg); white-space: nowrap">· ждём до {{ $it['wait_until']->timezone($tz)->format('d.m H:i') }}</span>@endif
            @if($section === 'new')<span class="pa-pill pa-pill-new" style="font-size: 12px; padding: 1px 8px">новое предложение</span>@endif
            <span class="pa-last" title="Закупочная цена из каталога (1С) — с логистикой и таможней, с ценой поставщика напрямую не сравнивается">
                <span class="pa-dim">Последняя закупка</span>
                <b class="tnum">{{ $it['purchase'] !== null ? $rub($it['purchase']).' ₽' : '—' }}</b>
                <span class="pa-dim">@if($last)· {{ $last->supplier_name_1c }}{{ $last->priced_at ? ', '.$last->priced_at->format('d.m.Y') : '' }}@elseif($it['purchase'] === null)закупок не было@endif</span>
            </span>
            {{-- Заявки, где эта позиция есть, — в новом окне (25.12.2026). --}}
            @if($open = $this->openRequestsLink($it))
                @if($open['count'] > 0)
                    <a href="{{ $open['url'] }}" target="_blank" rel="noopener" title="Открыть в новом окне список заявок в работе с позицией {{ $it['sku'] }}"
                       style="display: inline-flex; align-items: center; gap: 4px; white-space: nowrap; font-weight: 500; color: var(--sky-700)">{{ $open['label'] }} · {{ $open['count'] }}<svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/></svg></a>
                @else
                    <span class="pa-dim">{{ $open['label'] }}: нет</span>
                @endif
            @endif
            @if($fold)
                <span x-show="! shown[@js($fkey)]" style="display: inline-flex; align-items: center; gap: 6px 8px; flex-wrap: wrap">
                    @if($section === 'closed')<span class="pa-pill pa-pill-neutral">{{ ! $pos?->closed_at ? 'не в работе' : (($pos->closed_offer['reason'] ?? null) === \App\Services\QuoteParts\PriceActualizationService::STOPPED ? 'сбор прекращён' : 'сбор завершён') }}</span>@endif
                    @if($sum['price'])
                        <span style="white-space: nowrap"><span class="pa-dim">{{ $sum['chosen'] ? 'Закупаем' : ($sum['cheaper'] ? 'Оригинал от' : 'Дешевле всего') }}</span>
                            <b class="tnum" style="color: {{ $sum['chosen'] ? 'var(--sky-700)' : 'var(--fg-1)' }}">{{ number_format($sum['price']['price'], 2, ',', ' ') }} {{ $sum['price']['currency'] }} · {{ $sum['price']['supplier'] }}</b>{{ $sum['price']['kind'] ? ' · '.$sum['price']['kind'] : '' }}@if($sum['cheaper']) · {{ $sum['cheaper']['kind'] }} от <b class="tnum">{{ number_format($sum['cheaper']['price'], 2, ',', ' ') }} {{ $sum['cheaper']['currency'] }}</b>@endif</span>
                    @endif
                    @if($sum['photos'])<span class="pa-pill pa-pill-info">есть фото</span>@endif
                    @if($sum['doubtful'])<span class="pa-pill pa-pill-attn" title="Поставщик ответил, но разбор не уверен в цене — раскройте позицию и решите">цена на проверке</span>@endif
                    @if($sum['gaps'] && $section !== 'closed' && \App\Livewire\QuoteParts\PriceRequest::canSend())<span class="pa-pill" style="background: #ede9fe; color: #5b21b6" title="В группе есть поставщики, которых не спрашивали, — раскройте позицию, чтобы дослать">не всех спросили</span>@endif
                </span>
            @endif
        </div>
        @php
            // «Прекратить сбор» (23.12.2026): ответили или отказали все, а в 1С переносить нечего — позиция отработана без
            // выгрузки. В одном ряду с «+ В выгрузку» (отдельной колонкой по центру шапки съезжала от неё, 23.12).
            $canStop = $this->requestId === null && in_array($section, ['new', 'ready', 'wait'], true) && ! ($section === 'wait' && $status === 'refused');
            // В «Ждём» — когда выбрана цена из письма (такая позиция в «Готово» не попадает: готовность считает QuoteParts), внесённая
            // вручную или перенесённая с другой позиции: остальные ещё не ответили, а закупаем уже здесь.
            $chosenByHand = is_string($chosen) || ($it['offers']->firstWhere('id', $chosen)['handmade'] ?? false);
            // В карточке заявки «+ В выгрузку» нет: выгружает её нижняя полоса (PriceOffers::$requestId).
            $showExport = $this->requestId === null && (! in_array($section, ['wait', 'closed'], true) || ($section === 'wait' && $chosen && $chosenByHand)) && ($it['ckey'] ?? $it['cid']);
            $mine = $showExport && $pos?->inExportOf(auth()->id());
        @endphp
        <div class="pa-head-side">
            @if($fold)
                <button type="button" x-on:click="flip(@js($fkey))" x-bind:aria-expanded="!! shown[@js($fkey)]" class="pa-btn pa-btn-secondary" style="height: 28px">
                    <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" x-bind:style="shown[@js($fkey)] ? 'transform: rotate(180deg)' : ''"><path d="m6 9 6 6 6-6"/></svg><span x-text="shown[@js($fkey)] ? 'Свернуть' : 'Показать предложения'">Показать предложения</span></button>
            @endif
            {{-- Отказали все — убрать из «Актуализации цен»; вернётся с предложением или новым запросом. --}}
            @if($this->requestId === null && $section === 'wait' && $status === 'refused')
                <button type="button" wire:click="closeRefused(@js($it['sku']))" wire:loading.attr="disabled" class="pa-btn pa-btn-secondary" style="height: 26px"
                        title="Все спрошенные поставщики отказали — убрать позицию из «Актуализации цен». Вернётся, если придёт предложение или её запросят снова.">Убрать · отказали все</button>
            @endif
            {{-- В списке выгрузки коллеги: выгрузит он; «+ В выгрузку» перенесёт позицию в мой список. --}}
            @if($showExport && ! $mine && $pos?->in_export_at)
                <span class="pa-dim" style="font-size: 12px; align-self: flex-end">в выгрузке у {{ $pos->inExportBy?->name ?? 'коллеги' }}</span>
            @endif
            @if($canStop || $showExport)
                <div class="pa-side-row">
                    @if($canStop)
                        <button type="button" class="pa-stop" wire:click="stopCollection(@js($it['sku']))" wire:loading.attr="disabled"
                                wire:confirm="Прекратить сбор цен по {{ $it['sku'] }}? В 1С ничего не выгружается, позиция уйдёт из списка и вернётся, если придёт новое предложение."
                                title="Прекратить сбор — работа с поставщиками по позиции завершена, в 1С ничего не переносим" aria-label="Прекратить сбор">
                            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><rect x="9" y="9" width="6" height="6" rx="1" fill="currentColor"/></svg>
                        </button>
                    @endif
                    @if($mine)
                        <span class="pa-export is-in">
                            <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>{{ $pos->exported_at ? 'выгружено '.$pos->exported_at->timezone($tz)->format('d.m H:i') : 'в выгрузке 1С' }}</span>
                    @elseif($showExport)
                        <button type="button" @if($chosen) wire:click="addToExport('{{ $it['sku'] }}')" wire:loading.attr="disabled" @else disabled @endif class="pa-export"
                                title="{{ ! $chosen ? 'Сначала выберите предложение — «Закупаем здесь»' : ($pos?->in_export_at ? 'Перенести в мою выгрузку 1С — из списка '.($pos->inExportBy?->name ?? 'коллеги') : 'Добавить в мою выгрузку 1С: все цены позиции, выбранная — «закупаем здесь»') }}">
                            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="M12 5v14"/></svg>В выгрузку</button>
                    @endif
                </div>
            @endif
            @if($mine)
                <button type="button" wire:click="removeFromExport('{{ $it['sku'] }}')" class="pa-btn pa-btn-link" style="align-self: flex-end; height: 20px">убрать</button>
            @endif
        </div>
    </div>

    @if($section === 'new' && $pos?->closed_at)
        @php $co = $pos->closed_offer ?? []; @endphp
        <div class="pa-reopen">Работа завершена {{ $pos->closed_at->timezone($tz)->format('d.m H:i') }}{{ ($co['reason'] ?? null) === \App\Services\QuoteParts\PriceActualizationService::STOPPED ? ' — сбор прекращён без выгрузки в 1С' : '' }}{{ ($co['supplier'] ?? null) ? ', в 1С выгружено: '.$co['supplier'].(isset($co['price']) ? ' · '.number_format((float) $co['price'], 2, ',', ' ').' '.($co['currency'] ?? '') : '') : '' }}. Пришло новое предложение — решите, менять ли поставщика, и выгрузите снова.</div>
    @endif
    @if($card)
        <div class="pa-card">
            @include('livewire.catalog._catalog-item-detail', ['cat' => $card['cat'], 'pc' => $card['pc'], 'iqp' => null, 'canIqot' => false, 'allowIqotAnalyze' => false, 'supplyHistoryOpen' => true])
        </div>
    @endif

    @if($fold)<div class="pa-fold" x-show="shown[@js($fkey)]" x-cloak>@endif
    {{-- Итог сбора — в карточке заявки внутри раскрытой позиции, в шапке свёрнутой — пометка (25.12.2026). --}}
    @if($section === 'closed' && $pos?->closed_at)
        @php $co = $pos->closed_offer ?? []; @endphp
        <div class="pa-reopen" style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap">
            <span style="flex: 1; min-width: 240px">Сбор цен {{ ($co['reason'] ?? null) === \App\Services\QuoteParts\PriceActualizationService::STOPPED ? 'прекращён без выгрузки в 1С' : 'завершён' }} {{ $pos->closed_at->timezone($tz)->format('d.m H:i') }}{{ $pos->closed_by_user_id ? ' · '.(\App\Models\User::query()->whereKey($pos->closed_by_user_id)->value('name') ?? '') : '' }}{{ ($co['supplier'] ?? null) ? ($pos->exported_at ? ', в 1С выгружено: ' : ($pos->price_export_id ? ', после выгрузки в 1С выбор изменили. Было: ' : ', без выгрузки в 1С. Выбрано: ')).$co['supplier'].(isset($co['price']) ? ' · '.number_format((float) $co['price'], 2, ',', ' ').' '.($co['currency'] ?? '') : '') : '' }}.</span>
            <button type="button" wire:click="reopen('{{ $it['sku'] }}')" @if($fold) x-on:click="shown[@js($it['sku'])] = true" @endif wire:loading.attr="disabled" class="pa-btn pa-btn-secondary">Вернуть в работу</button>
        </div>
    @endif

    @if($section === 'closed' && ! $pos?->closed_at)
        <div class="pa-reopen">Сейчас не в работе{{ $it['at'] ? ': последний ответ или запрос — '.$it['at']->timezone($tz)->format('d.m.Y') : '' }}. Сбор цен по позиции не завершали.</div>
    @endif
    @php $candShown = []; @endphp
    @foreach($it['offers'] as $r)
        @include('livewire.quoteparts._po-offer', ['r' => $r, 'it' => $it, 'chosen' => $chosen, 'best' => $best, 'only' => $only, 'pos' => $pos, 'reopened' => $section === 'new'])
        {{-- Цена «на проверке» от того же поставщика (вторая цена — «замена» рядом с оригиналом…) — под его первым предложением. --}}
        @if(filled($r['key'] ?? null) && ! isset($candShown[$r['key']]))
            @php $candShown[$r['key']] = true; @endphp
            @foreach($this->answeredCandidates[$it['sku'].'|'.$r['key']] ?? [] as $ac)
                @include('livewire.quoteparts._po-candidate', ['c' => $ac['c'], 'rfqRemoteId' => $ac['rfq']])
            @endforeach
        @endif
    @endforeach

    {{-- Предложение перенесли на другую позицию каталога: здесь — след, чтобы было видно, куда делся ответ. --}}
    @foreach($movedOut as $mo)
        <div wire:key="po-mo-{{ $mo['id'] }}" class="pa-offer">
            <div class="pa-grid pa-row" style="color: var(--fg-3)">
                <div class="pa-col">
                    <div class="pa-who"><span class="pa-sup">{{ $mo['supplier'] }}</span><span class="pa-pill pa-pill-neutral">перенесено</span></div>
                    <span class="pa-meta">{{ $mo['at']->timezone($tz)->format('d.m H:i') }}</span>
                </div>
                <div class="pa-col pa-price"><span class="pa-meta" style="font-size: 13px">{{ $mo['price'] !== null ? number_format($mo['price'], 2, ',', ' ').' '.$mo['currency'] : '—' }}</span></div>
                <div class="pa-col"></div>
                <div class="pa-col"><span class="pa-note">↪ Предложение ({{ \App\Models\QuotePartsOffer::kindLabel($mo['kind']) }}) теперь у позиции <b class="mono">{{ $mo['to_sku'] }}</b>{{ $mo['to_name'] ? ' · '.$mo['to_name'] : '' }}</span></div>
                <div class="pa-col pa-decide">
                    @if(\App\Livewire\QuoteParts\PriceRequest::canSend())
                        <button type="button" wire:click="moveOfferBack({{ $mo['id'] }})" wire:loading.attr="disabled" class="pa-btn pa-btn-link"
                                wire:confirm="Вернуть предложение к позиции {{ $it['sku'] }}?">вернуть сюда</button>
                    @endif
                </div>
            </div>
            @foreach($it['offers']->contains('key', $mo['key']) || $it['declines']->contains('key', $mo['key']) || $movedOut->firstWhere('key', $mo['key'])['id'] !== $mo['id'] ? [] : ($this->answeredCandidates[$it['sku'].'|'.$mo['key']] ?? []) as $ac)
                @include('livewire.quoteparts._po-candidate', ['c' => $ac['c'], 'rfqRemoteId' => $ac['rfq']])
            @endforeach
        </div>
    @endforeach

    {{-- Цены и отказы из писем мимо QuoteParts (MailPriceOffers): переписка запроса — тут же, под строкой. --}}
    @foreach(($it['mail'] ?? []) as $m)
        @include('livewire.quoteparts._po-mail-offer', ['m' => $m, 'it' => $it, 'chosen' => $chosen, 'pos' => $pos])
    @endforeach
    @foreach(($it['mail_declines'] ?? []) as $d)
        <div wire:key="po-mail-d-{{ $d['id'] }}" class="pa-offer">
            <div class="pa-grid pa-row">
                <div class="pa-col">
                    <div class="pa-who"><span class="pa-sup">{{ $d['supplier'] }}</span><span class="pa-pill pa-pill-over">отказ</span><span class="pa-pill pa-pill-neutral">письмом</span></div>
                    <span class="pa-meta">{{ $d['at']?->timezone($tz)->format('d.m H:i') }} · {{ $d['email'] }}</span>
                    @if(! empty($d['inquiry_id']))<button type="button" wire:click="$dispatch('qp-thread-mail', { inquiryId: {{ (int) $d['inquiry_id'] }}, sku: @js($it['sku']) })" class="pa-link">✉ переписка{{ $d['request_code'] ? ' · '.$d['request_code'] : '' }}</button>@endif
                </div>
                <div class="pa-col pa-price"><span class="pa-meta" style="font-size: 13px">цену не дал</span></div>
                <div class="pa-col"></div>
                <div class="pa-col">@if($d['reason'])<span class="pa-note">Поставщик: «{{ $d['reason'] }}»</span>@endif</div>
                <div class="pa-col pa-decide"></div>
            </div>
        </div>
    @endforeach

    {{-- Отказы: цены не дал — с причиной; переписка по запросу. --}}
    @foreach($it['declines'] as $d)
        <div wire:key="po-{{ $d['id'] }}" class="pa-offer">
            <div class="pa-grid pa-row">
                <div class="pa-col">
                    <div class="pa-who"><span class="pa-sup">{{ $d['supplier'] }}</span><span class="pa-pill pa-pill-over">отказ</span></div>
                    <span class="pa-meta">{{ $d['at']?->timezone($tz)->format('d.m H:i') }} · отказ</span>
                    @if(! empty($d['rfq_remote_id']))
                    <button type="button" wire:click="$dispatch('qp-thread-rfq', { rfqRemoteId: {{ (int) $d['rfq_remote_id'] }}, supplierKey: @js($d['key']), sku: @js($it['sku']) })" class="pa-link">✉ переписка</button>
                    @endif
                </div>
                <div class="pa-col pa-price"><span class="pa-meta" style="font-size: 13px">цену не дал</span></div>
                <div class="pa-col"></div>
                <div class="pa-col">@if($d['reason'])<span class="pa-note">Поставщик: «{{ $d['reason'] }}»</span>@endif</div>
                <div class="pa-col pa-decide">
                    @if(! empty($d['rfq_remote_id']))
                    <button type="button" wire:click="$dispatch('qp-thread-rfq', { rfqRemoteId: {{ (int) $d['rfq_remote_id'] }}, supplierKey: @js($d['key']), sku: @js($it['sku']) })" class="pa-btn pa-btn-secondary" title="Переспросить или уточнить — ответ уйдёт в ветку запроса">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>Написать</button>
                    @endif
                </div>
            </div>
            {{-- Отказал, но в том же письме цена «на проверке» (например, б/у вместо нового). Есть его предложение —
                 цена показана под ним. --}}
            @foreach(collect($it['offers'])->contains('key', $d['key']) ? [] : ($this->answeredCandidates[$it['sku'].'|'.$d['key']] ?? []) as $ac)
                @include('livewire.quoteparts._po-candidate', ['c' => $ac['c'], 'rfqRemoteId' => $ac['rfq']])
            @endforeach
        </div>
    @endforeach

    {{-- Спросили — ни цены, ни отказа. --}}
    @foreach(($it['waiting'] ?? []) as $w)
        @php
            // Строка запроса QuoteParts этого поставщика: переписка (наше письмо видно до ответа) и «Повторить запрос».
            $pr = $this->pendingOf((string) $it['sku'], (string) $w);
        @endphp
        <div wire:key="po-w-{{ $it['sku'] }}-{{ $loop->index }}" class="pa-offer">
            <div class="pa-grid pa-row">
                <div class="pa-col">
                    @php $pp = $it['postponed'][$w] ?? null; @endphp
                    <div class="pa-who"><span class="pa-sup">{{ $w }}</span>
                        {{-- Поставщик нажал «Отвечу позже»: до этого дня ответа не ждём. --}}
                        @if($pr && ! empty($pr['candidates']))
                            <span class="pa-pill pa-pill-attn" title="Поставщик ответил, но разбор не уверен в цене — решите ниже">ответил — цена на проверке</span>
                        @elseif($pp && $pp['until']->isFuture())
                            <span class="pa-pill" style="background: var(--neutral-100); color: var(--fg-2)" title="{{ $pp['note'] }}">отложил до {{ $pp['until']->format('d.m') }}</span>
                        @elseif($pr && ! empty($pr['lapsed']) && $pr['wrote'])
                            {{-- Запрос в QuoteParts закрылся по сроку, а разговор с поставщиком шёл (M33034, 24.12.2026). --}}
                            <span class="pa-pill pa-pill-attn" title="Поставщик писал, но цены не дал, а срок запроса вышел. Ответ в переписку дойдёт, и цена в нём станет предложением.">писал, цены нет — срок вышел</span>
                        @elseif($pr && ! empty($pr['lapsed']))
                            <span class="pa-pill pa-pill-neutral" title="Срок запроса вышел, поставщик так и не ответил. Поздний ответ всё равно станет предложением.">не ответил — срок вышел</span>
                        @else
                            <span class="pa-pill pa-pill-attn">ждём ответ</span>
                        @endif
                    </div>
                    @if($pp && filled($pp['note']))<span class="pa-meta">«{{ $pp['note'] }}»</span>@endif
                    @if($asked = $pr['at'] ?? $it['requested_at'])<span class="pa-meta">запрос {{ $asked->timezone($tz)->format('d.m H:i') }}</span>@endif
                    @if($pr)
                        <button type="button" wire:click="$dispatch('qp-thread-rfq', { rfqRemoteId: {{ (int) $pr['rfq_remote_id'] }}, supplierKey: @js($pr['key']), sku: @js($it['sku']) })" class="pa-link">✉ переписка{{ $pr['letters'] ? ' ('.$pr['letters'].')' : '' }}</button>
                    @endif
                </div>
                <div class="pa-col pa-price"><span class="pa-meta" style="font-size: 13px">—</span></div>
                <div class="pa-col"></div>
                <div class="pa-col">
                    @if($pr && $pr['reminders'])
                        <span class="pa-meta">Напоминаний: {{ $pr['reminders'] }}{{ $pr['last_reminder_at'] ? ', последнее '.$pr['last_reminder_at']->timezone($tz)->format('d.m H:i') : '' }}</span>
                    @endif
                </div>
                <div class="pa-col pa-decide">
                    @if($pr && empty($pr['lapsed']) && ! ($pp && $pp['until']->isFuture()))
                        <button type="button" wire:click="remindSupplier('{{ $pr['id'] }}')" wire:loading.attr="disabled" wire:target="remindSupplier('{{ $pr['id'] }}')" class="pa-btn pa-btn-secondary"
                                title="Отправить поставщику напоминание в ту же переписку — по позициям, на которые он ещё не ответил">
                            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 0 1 15-6.7L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-15 6.7L3 16"/><path d="M8 16H3v5"/></svg>Повторить запрос</button>
                    @endif
                </div>
            </div>
            {{-- Цена «на проверке» (17.11.2026): разбор QuoteParts не уверен — решение здесь, а не в кабинете QuoteParts. --}}
            @foreach(($pr['candidates'] ?? []) as $c)
                @include('livewire.quoteparts._po-candidate', ['c' => $c, 'rfqRemoteId' => $pr['rfq_remote_id']])
            @endforeach
        </div>
    @endforeach
    {{-- Цена поставщика, которого через QuoteParts не спрашивали: с сайта, из другого запроса, дана ранее (24.12.2026). --}}
    @if($section !== 'closed' && $it['sku'] && \App\Livewire\QuoteParts\PriceRequest::canSend())
        <div class="pa-add">
            <button type="button" class="pa-btn pa-btn-secondary" wire:click="$dispatch('qp-price-enter', { sku: @js($it['sku']), requestId: @js($this->requestId) })"
                    title="Поставщика через QuoteParts не спрашивали, но цена известна: с его сайта, из другого запроса или дана ранее">+ Внести цену поставщика</button>
        </div>
    @endif
    {{-- Спросили у части группы поставщиков — дослать остальным (24.11.2026): отдельной сиреневой строкой под
         поставщиками, в шапке кнопки терялись. Откроется «Запрос поставщикам» с позицией и отмеченными поставщиками
         группы; уходит, когда нажмут «Отправить». В карточке заявки (01.12.2026) — отмечает позицию и поставщиков в форме
         «Новый запрос» вкладки «Поставщики» (SupplierDispatchPanel::askGroupRest). --}}
    @if(($it['group_gaps'] ?? []) !== [] && $section !== 'closed' && \App\Livewire\QuoteParts\PriceRequest::canSend())
        <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 8px 16px 8px 20px; background: #f5f3ff; border-top: 1px solid #ddd6fe; color: #5b21b6; font-size: 12.5px">
            <span style="font-weight: 600">Не всех спросили:</span>
            @foreach($it['group_gaps'] as $gap)
                <span style="display: inline-flex; align-items: center; gap: 6px">
                    группа «{{ $gap['name'] }}» — {{ $gap['asked'] }} из {{ $gap['total'] }}
                    <button type="button" wire:click="requestGroup({{ (int) $it['cid'] }}, @js($gap['missing']))" class="pa-btn" style="height: 24px; background: #ede9fe; border-color: #c4b5fd; color: #5b21b6"
                            title="Открыть «Запрос поставщикам»: позиция и {{ count($gap['missing']) }} поставщик(ов) группы, кого не спрашивали, — отмечены. Письма уйдут, когда нажмёте «Отправить»">
                        дослать остальным {{ count($gap['missing']) }}</button>
                </span>
            @endforeach
        </div>
    @endif
    @if($fold)</div>@endif
</div>
