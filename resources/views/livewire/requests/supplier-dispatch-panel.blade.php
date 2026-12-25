<div class="space-y-4">
    @php
        $items = $this->items;
        $opts = $this->supplierOptions;
        $atts = $this->requestAttachments;
        $staleCount = collect($items)->where('price_stale', true)->count();
        $selItems = collect($this->selectedItems)->filter()->count();
        $selSups = collect($this->selectedSuppliers)->filter()->count();
    @endphp

    @if(session('status'))
        <div class="ds-card"><div class="ds-card-body text-[13px] text-emerald-700">{{ session('status') }}</div></div>
    @endif

    {{-- Фоновая рассылка запросов: пока идёт — обновляется сама. --}}
    @if($run = $this->dispatchRun)
        <div class="ds-card" @if($run['active']) wire:poll.3s @endif>
            <div class="ds-card-body text-[13px] space-y-1">
                <div class="flex flex-wrap items-center gap-2">
                    @if($run['active'])
                        <span class="inline-block h-2 w-2 rounded-full bg-sky-500 animate-pulse"></span>
                        <b>Рассылка запросов идёт:</b> отправлено {{ $run['sent'] }} из {{ $run['total'] }}
                        @if($run['current'])<span class="text-fg-3">· сейчас: {{ $run['current'] }}</span>@endif
                    @elseif($run['status'] === 'failed')
                        <b class="text-red-700">Рассылка прервалась:</b> отправлено {{ $run['sent'] }} из {{ $run['total'] }}
                        @if($run['error'])<span class="text-red-700">· {{ $run['error'] }}</span>@endif
                    @else
                        <b class="text-emerald-700">Рассылка завершена:</b> отправлено {{ $run['sent'] }} из {{ $run['total'] }}
                    @endif
                    <span class="text-fg-4 text-[11.5px]">{{ $run['user_name'] }} · {{ \Illuminate\Support\Carbon::parse($run['started_at'])->timezone('Europe/Moscow')->format('H:i') }}</span>
                </div>
                @if($run['failed'] > 0)<div class="text-red-700 text-[12px]">Не ушло писем: {{ $run['failed'] }} — проверьте адреса поставщиков или отправьте им ещё раз.</div>@endif
                @if(! empty($run['skipped']))
                    <div class="text-fg-3 text-[12px]">Повторно не отправлено — эти позиции им уже ушли: {{ collect($run['skipped'])->map(fn ($x) => $x['supplier'].' в '.$x['at'])->implode(', ') }}</div>
                @endif
            </div>
        </div>
    @endif

    {{-- Заявка закрыта, а поставщики ещё готовят цены по новой номенклатуре (OpenPriceCollection, MZ2026-03813). --}}
    @if($open = $this->openPriceCollection)
        <div class="ds-card" style="border-color:#f59e0b">
            <div class="ds-card-body text-[13px] space-y-2">
                <div><b>Заявка закрыта, а сбор цен ещё идёт.</b> Поставщики готовят предложения по новым позициям и получают напоминания:</div>
                <ul class="list-disc" style="padding-left:20px">
                    @foreach($open['quoteparts'] as $x)
                        @foreach($x['items'] as $name)
                            <li><b>{{ $name }}</b> — {{ implode(', ', $x['suppliers']) ?: 'поставщики' }} <span class="text-fg-4">(QuoteParts {{ $x['rfq']->tag }})</span></li>
                        @endforeach
                    @endforeach
                    @foreach($open['email'] as $x)
                        @foreach($x['items'] as $name)
                            <li><b>{{ $name }}</b> — {{ $x['inquiry']->supplier_name ?: $x['inquiry']->supplier_email }} <span class="text-fg-4">(письмом)</span></li>
                        @endforeach
                    @endforeach
                </ul>
                @if($this->canDispatch)
                    <div class="flex flex-wrap items-center gap-3">
                        <button type="button" class="btn btn-sm" wire:click="stopPriceCollection" wire:loading.attr="disabled"
                                wire:confirm="Остановить сбор цен? Поставщики, которые ещё не ответили, получат письмо: «Наш клиент отказался от позиции, поэтому снимаем её с запроса расценки — предложение можно не готовить. Спасибо и извините за беспокойство». Напоминания прекратятся.">
                            <span wire:loading.remove wire:target="stopPriceCollection">Остановить сбор цен</span>
                            <span wire:loading wire:target="stopPriceCollection">Останавливаем…</span>
                        </button>
                        <span class="text-fg-3 text-[12px]">Ответившим поставщикам не пишем. Позиции каталога не трогаем.</span>
                    </div>
                @endif
            </div>
        </div>
    @endif

    {{-- Сводка, вопросы поставщиков, сравнение цен, поставщики и переписка (письма и QuoteParts вместе). --}}
    @include('livewire.requests._supplier-overview')
    {{-- Пришла цена, фото или вопрос поставщика, пока вкладка открыта, — она обновится сама. --}}
    <livewire:requests.supplier-news-watch :request-id="$requestId" :key="'supplier-news-'.$requestId" />

    {{-- Форма нового запроса — только тем, кто может отправить (см. send()).
         Менеджер по рекламациям и другие «читатели» видят выше отправленные
         запросы, переписку и расценки. --}}
    @if($this->canDispatch)
    @php $letterReady = $selItems > 0 && $selSups > 0; @endphp
    <style>
        #rs-new .ds-card{border:0;border-radius:0;box-shadow:none;border-bottom:1px solid var(--border);margin:0}
        #rs-new .ds-card:last-child{border-bottom:0}
        #rs-new .ds-card-header{border:0;padding:14px 20px 6px;background:transparent}
        #rs-new .ds-card-header h3{font-size:13px;font-weight:600}
        #rs-new .ds-card-body{padding:6px 20px 14px}
    </style>
    <section id="rs-new" class="rs-card" style="background: var(--bg-surface); border: 1px solid var(--border); border-radius: 8px; overflow: hidden">
        <div style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap; padding: 12px 20px; border-bottom: 1px solid var(--border)">
            <h2 style="margin: 0; font-size: 15px; font-weight: 600">Новый запрос цен</h2>
            <div style="display: flex; align-items: center; gap: 6px; font-size: 12px">
                @foreach([[1, 'Позиции', $selItems > 0], [2, 'Поставщики', $selSups > 0], [3, 'Письмо', $letterReady]] as [$n, $label, $done])
                    <span style="display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; color: {{ $done ? 'var(--fg-1)' : 'var(--fg-3)' }}">
                        <span style="width: 18px; height: 18px; border-radius: 999px; display: grid; place-items: center; font-size: 11px; font-weight: 600; background: {{ $done ? 'var(--fg-1)' : 'var(--bg-surface-2)' }}; color: {{ $done ? '#fff' : 'var(--fg-3)' }}">{{ $n }}</span>{{ $label }}@if($n < 3)<span style="color: var(--fg-4)">—</span>@endif</span>
                @endforeach
            </div>
        </div>
    {{-- 1. Позиции --}}
    <div class="ds-card">
        <div class="ds-card-header">
            <h3>1. Позиции</h3>
            <span class="text-[12px] text-fg-3 ml-2">выбрано {{ $selItems }} из {{ count($items) }}</span>
            <span class="flex-1"></span>
            @if($staleCount > 0)
                <button type="button" wire:click="selectStale" class="btn btn-sm" title="Отметить только позиции с неактуальной ценой">⚠ Только неактуальные ({{ $staleCount }})</button>
            @endif
        </div>
        <div class="ds-card-body overflow-x-auto">
            <table class="w-full text-[12.5px]">
                <thead class="text-fg-3 text-[10.5px] uppercase tracking-wider border-y border-border">
                    <tr>
                        <th class="px-2 py-2 w-[34px]"></th>
                        <th class="text-left px-2 py-2">Наименование</th>
                        <th class="text-left px-2 py-2">OEM / бренд</th>
                        <th class="text-right px-2 py-2">Кол-во</th>
                        <th class="text-left px-2 py-2">Цена</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($items as $it)
                        <tr class="border-b border-border-subtle {{ $it['price_stale'] ? 'bg-amber-50' : '' }}">
                            <td class="px-2 py-2 text-center"><input type="checkbox" wire:model.live="selectedItems.{{ $it['id'] }}"></td>
                            <td class="px-2 py-2">
                                <div class="text-fg-1">
                                    @if($it['catalog_item_id'])
                                        <button type="button" wire:click="toggleCard({{ $it['catalog_item_id'] }})" class="text-left hover:text-sky-700" title="Карточка товара и история поставщиков"><span class="text-fg-4 text-[10px] mr-0.5">{{ in_array($it['catalog_item_id'], $openCards, true) ? '▾' : '▸' }}</span>{{ \Illuminate\Support\Str::limit($it['name'], 70) }}</button>
                                    @else
                                        {{ \Illuminate\Support\Str::limit($it['name'], 70) }}
                                    @endif
                                    @if($it['requested'])<span class="chip chip-sky text-[10px] ml-1" title="Запрос уже отправлен — ждём предложение">📦 ждём</span>@endif
                                    @if($it['discontinued'])<span class="chip chip-warn text-[10px] ml-1" title="Все ответы поставщиков — отказ">🚫 возможно не поставляется</span>@endif
                                </div>
                                @if($it['client_name'])<div class="text-[11px] text-fg-4">клиент: {{ \Illuminate\Support\Str::limit($it['client_name'], 60) }}</div>@endif
                                @if($it['watched'])
                                    <button type="button" wire:click="toggleDiscontinued({{ $it['id'] }})"
                                            class="text-[10.5px] text-sky-700 hover:underline mt-0.5">
                                        {{ $it['discontinued'] ? 'Вернуть в подбор (поставляется)' : 'Пометить «не поставляется»' }}
                                    </button>
                                @endif
                            </td>
                            <td class="px-2 py-2 text-fg-3">{{ trim(implode(' · ', array_filter([$it['oem'], $it['brand']]))) ?: '—' }}</td>
                            <td class="px-2 py-2 text-right mono">{{ $it['qty'] ?: '—' }}</td>
                            <td class="px-2 py-2">
                                @if(! $it['has_catalog'])
                                    <span class="text-[11px] text-fg-4">не в каталоге</span>
                                @elseif($it['price_stale'])
                                    <span class="chip chip-warn text-[10.5px]">неактуальна</span>
                                @else
                                    <span class="chip chip-ok text-[10.5px]">актуальна</span>
                                @endif
                            </td>
                        </tr>
                        @if($hints = $this->catalogHints[$it['id']] ?? null)
                            <tr class="border-b border-border-subtle" wire:key="hint-row-{{ $it['id'] }}">
                                <td></td>
                                <td colspan="4" class="px-2 py-2">
                                    <div style="border: 1px solid var(--amber-300, #fcd34d); border-radius: 6px; background: var(--amber-50, #fffbeb); padding: 8px 10px; display: flex; flex-direction: column; gap: 5px; min-width: 0">
                                        <div style="font-size: 12px; color: var(--amber-800, #92400e)">{{ $hints[0]['by'] === 'sku' ? 'В позиции назван M-артикул, но она не привязана — поставщикам уйдёт текстом:' : 'Артикул '.$hints[0]['code'].' есть в каталоге. Если это та же деталь, привяжите — запрос уйдёт по M-артикулу:' }}</div>
                                        @foreach($hints as $h)
                                            @include('livewire.requests._catalog-card-hint', ['card' => $h['card'], 'itemId' => $it['id'], 'link' => "linkCard({$it['id']}, {$h['card']->id})"])
                                        @endforeach
                                    </div>
                                </td>
                            </tr>
                        @endif
                        @if($it['catalog_item_id'] && in_array($it['catalog_item_id'], $openCards, true) && ($card = $this->productCards[$it['catalog_item_id']] ?? null))
                            <tr class="border-b border-border-subtle bg-surface-2" wire:key="card-{{ $it['id'] }}">
                                <td colspan="5" class="px-4 py-2.5">
                                    @include('livewire.catalog._catalog-item-detail', ['cat' => $card['cat'], 'pc' => $card['pc'], 'iqp' => null, 'canIqot' => false, 'allowIqotAnalyze' => false, 'withSupplyHistory' => false])
                                    @include('livewire.suppliers._catalog-supplier-history', ['history' => $card['history']])
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="5" class="px-3 py-6 text-center text-fg-3">Нет активных позиций.</td></tr>
                    @endforelse
                </tbody>
            </table>
            {{-- Похожие по смыслу — отложенным запросом, форму не держат. --}}
            @if($this->similarFor !== [])
                <livewire:requests.catalog-similar :request-id="$requestId" :item-ids="$this->similarFor" wire:key="similar-{{ implode('-', $this->similarFor) }}" lazy />
            @endif
        </div>
    </div>

    {{-- 2. Поставщики --}}
    <div class="ds-card" style="opacity: {{ $selItems > 0 ? 1 : .55 }}">
        <div class="ds-card-header">
            <h3>2. Поставщики</h3>
            <span class="text-[12px] text-fg-3 ml-2">подобраны по матрице под выбранные позиции · отмечено {{ $selSups }}</span>
        </div>
        <div class="ds-card-body space-y-3">
            @if($selItems === 0)
                <div class="text-[12.5px] text-fg-3">Сначала выберите позиции выше.</div>
            @else
                @php $dupCount = collect($items)->filter(fn ($i) => ($this->selectedItems[$i['id']] ?? false) && $i['requested'])->count(); @endphp
                @if($dupCount > 0)
                    <div class="text-[11.5px] text-amber-800 bg-amber-50 border border-amber-200 rounded-md px-3 py-2">
                        ⚠ По {{ $dupCount }} из выбранных позиций запрос поставщику уже отправлен — не дублируйте без необходимости. Поставщики, от которых ждём ответ, помечены ниже.
                    </div>
                @endif
                @if($this->supplierGroups !== [])
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="text-[11px] text-fg-4">Группы:</span>
                        @foreach($this->supplierGroups as $g)
                            <button type="button" wire:click="toggleSupplierGroup({{ $g['id'] }})" wire:key="sg-{{ $g['id'] }}"
                                    class="btn btn-xs {{ $g['selected'] ? 'btn-primary' : '' }}"
                                    title="{{ $g['selected'] ? 'Снять всех поставщиков группы' : 'Выбрать всех поставщиков группы' }}">{{ $g['selected'] ? '✓ ' : '' }}{{ $g['name'] }} · {{ count($g['ids']) }}</button>
                        @endforeach
                    </div>
                @endif
                @php $groupsOf = []; foreach ($this->supplierGroups as $sg) { foreach ($sg['ids'] as $sid) { $groupsOf[$sid][] = $sg['name']; } } @endphp
                @php
                    $qpRouting = app(\App\Services\QuoteParts\QuotePartsRouting::class);
                    $qpRouted = $qpRouting->routedIds(collect($this->supplierOptions)->pluck('id'));
                    $qpOffsystem = $qpRouting->offsystemIds(collect($this->supplierOptions)->pluck('id'));
                    $nqByEmail = array_column($this->nonQuotingPicks, null, 'email');
                @endphp
                <div class="border border-border rounded-md divide-y divide-border-subtle">
                    @php $orgOpts = $opts; $prevOrgOpt = null; @endphp
                    @forelse($opts as $o)
                        @if($o['org_id'] && $o['org_id'] !== $prevOrgOpt)
                            @php $orgIds = array_column(array_filter($orgOpts, fn ($x) => $x['org_id'] === $o['org_id']), 'id'); $orgAll = $orgIds !== [] && collect($orgIds)->every(fn ($sid) => ! empty($selectedSuppliers[$sid])); @endphp
                            <div wire:key="sup-org-{{ $o['org_id'] }}" class="flex items-center gap-2 px-3 py-1.5 bg-surface-2">
                                <span class="text-[12.5px] font-semibold text-fg-1">🏢 {{ $o['org_name'] }}</span>
                                <span class="text-[11px] text-fg-3" title="Отмечен один адрес — кому именно отправить, выберет QuoteParts (первый контакт «Расценка»). Отмечено несколько или другой — запрос уйдёт на отмеченные.">адресов в списке: {{ $o['org_size'] }}</span>
                                <button type="button" wire:click="showOrganizationAddresses({{ $o['org_id'] }})" class="btn btn-xs ml-auto"
                                        title="Показать все адреса поставщика, чтобы отметить, кому именно отправить">все адреса</button>
                                <button type="button" wire:click="toggleOrganizationSuppliers({{ $o['org_id'] }})" class="btn btn-xs"
                                        title="Отметить или снять все адреса в списке — запрос уйдёт на каждый">{{ $orgAll ? 'снять всех' : 'выбрать всех' }}</button>
                            </div>
                        @endif
                        @php $prevOrgOpt = $o['org_id']; @endphp
                        <label wire:key="sup-opt-{{ $o['id'] }}" class="flex items-start gap-2 {{ $o['org_id'] ? 'pl-7' : 'pl-3' }} pr-3 py-2 cursor-pointer hover:bg-hover {{ ($o['already_awaiting'] ?? 0) > 0 ? 'bg-amber-50/60' : '' }}">
                            <input type="checkbox" wire:model.live="selectedSuppliers.{{ $o['id'] }}" class="mt-1">
                            <span class="flex-1">
                                <span class="text-[13px] text-fg-1 font-medium">{{ $o['name'] }}</span>
                                @if(isset($qpRouted[$o['id']]))<span class="chip chip-ok text-[10px] ml-1" title="Принял приглашение QuoteParts — запрос уйдёт через платформу, ответ формой или письмом">через QuoteParts</span>@endif@if(isset($qpOffsystem[$o['id']]))<span class="chip chip-info text-[10px] ml-1" title="Внесистемный поставщик — наше письмо уйдёт с orders@ через QuoteParts, ответ разберёт платформа, копия ответа — вам">через orders@</span>@endif
                                @foreach($groupsOf[$o['id']] ?? [] as $gn)<span class="chip chip-neutral text-[10px] ml-1" title="Группа поставщиков">{{ $gn }}</span>@endforeach
                                @if($o['matched'])
                                    <span class="chip chip-sky text-[10px] ml-1">подходит · {{ $o['item_count'] }} поз.</span>
                                @else
                                    <span class="chip chip-neutral text-[10px] ml-1">добавлен вручную</span>
                                @endif
                                @if(($o['already_awaiting'] ?? 0) > 0)
                                    <span class="chip chip-warn text-[10px] ml-1" title="Уже отправлен запрос — ждём ответ по этим позициям">⏳ уже ждём · {{ $o['already_awaiting'] }} поз.</span>
                                @endif
                                @if($o['email'])<span class="block text-[11px] text-fg-4"><span class="mono">{{ $o['email'] }}</span>@if(($o['topics'] ?? []) !== [])<span title="Роль адреса у поставщика"> · {{ implode(', ', $o['topics']) }}</span>@endif</span>@endif
                                {{-- Отмечен ящик не для расценки — сразу под ним, не только над кнопкой отправки (20.11.2026). --}}
                                @if(! empty($selectedSuppliers[$o['id']]) && ($nq = $nqByEmail[(string) $o['email']] ?? null))
                                    <span class="block text-[11.5px] mt-1" style="padding: 4px 8px; border: 1px solid var(--amber-300, #fcd34d); border-radius: 6px; background: var(--amber-50, #fffbeb); color: var(--amber-800, #92400e);">
                                        ⚠ Не для расценки — запрос уйдёт именно сюда.@if($nq['default']) Для расценки по умолчанию — <span class="mono">{{ $nq['default'] }}</span>.@endif
                                    </span>
                                @endif
                            </span>
                        </label>
                    @empty
                        <div class="px-3 py-3 text-[12px] text-amber-700">По выбранным позициям нет подходящих поставщиков — добавьте вручную ниже.</div>
                    @endforelse
                </div>

                {{-- Ручное добавление любого поставщика --}}
                <div>
                    <label class="block text-[11.5px] text-fg-3 mb-1">Добавить поставщика вручную</label>
                    <input type="search" wire:model.live.debounce.300ms="supplierSearch" placeholder="Поиск: название / email / домен"
                           class="h-[30px] w-full max-w-[420px] px-2 border border-border rounded-md bg-surface text-[13px] outline-none focus:border-sky-500">
                    @include('partials.supplier-manual-search-results', ['results' => $this->searchResults])
                </div>
            @endif
        </div>
    </div>

    {{-- 3. Превью письма + вложения --}}
    <div class="ds-card" style="opacity: {{ $letterReady ? 1 : .55 }}">
        <div class="ds-card-header"><h3>3. Письмо</h3></div>
        <div class="ds-card-body space-y-3">
            {{-- Превью письма НА ТОМ ЯЗЫКЕ, на котором улетит. Если выбраны
                 поставщики из разных языковых групп — несколько блоков. --}}
            @php $selItemsCount = collect($this->selectedItems)->filter()->count(); @endphp
            @if($selItemsCount === 0)
                <div class="text-[12px] text-fg-4 border border-border rounded-md p-3 bg-surface-2">Выберите позиции выше — появится превью письма.</div>
            @else
                @foreach($this->previewLanguages as $blk)
                    @php $rows = $this->previewRowsForLang($blk['lang']); @endphp
                    <div class="border border-border rounded-md p-3 bg-surface-2" wire:key="prev-{{ $blk['lang'] }}">
                        <div class="flex items-center justify-between gap-2 mb-2">
                            <span class="inline-flex items-center gap-1.5 text-[11px] uppercase tracking-wider text-fg-3">
                                <span class="chip {{ $blk['lang'] === 'en' ? 'chip-info' : 'chip-neutral' }} text-[10px]">{{ $blk['lang'] === 'en' ? '🌐 ' : '' }}{{ $blk['label'] }}</span>
                                Превью письма
                            </span>
                            <span class="flex items-center gap-2">
                                @if($blk['lang'] === 'en')
                                    <button type="button" wire:click="translateToEnglish" wire:loading.attr="disabled" wire:target="translateToEnglish"
                                            class="btn btn-sm" title="Перевести названия позиций на английский через ИИ">
                                        <span wire:loading.remove wire:target="translateToEnglish">🌐 Перевести позиции (ИИ)</span>
                                        <span wire:loading wire:target="translateToEnglish">Перевожу…</span>
                                    </button>
                                @endif
                                @if(!empty($blk['suppliers']))
                                    <span class="text-[10.5px] text-fg-4 text-right truncate" style="max-width:200px" title="{{ implode(', ', $blk['suppliers']) }}">→ {{ \Illuminate\Support\Str::limit(implode(', ', $blk['suppliers']), 40) }}</span>
                                @endif
                            </span>
                        </div>

                        {{-- Обращение (редактируемое, на языке письма) --}}
                        <div class="mb-2">
                            <input type="text" wire:model.lazy="{{ $blk['greeting_model'] }}"
                                   class="w-full px-2 h-[28px] border border-border rounded bg-surface text-[12.5px] outline-none focus:border-sky-500">
                            <div class="text-[10px] text-fg-4 mt-0.5">{поставщик} → контактное лицо из карточки поставщика (если заполнено), иначе название</div>
                        </div>

                        {{-- Вступительная фраза перед таблицей позиций (редактируемая + сохранение персонального дефолта) --}}
                        <div class="mb-2">
                            <div class="flex items-center gap-1.5">
                                <input type="text" wire:model.lazy="{{ $blk['intro_model'] }}"
                                       class="flex-1 px-2 h-[28px] border border-border rounded bg-surface text-[12.5px] outline-none focus:border-sky-500"
                                       title="Фраза перед списком позиций">
                                <button type="button" wire:click="savePersonalText('intro', '{{ $blk['lang'] }}')"
                                        class="btn btn-sm shrink-0" title="Сохранить как ваш текст по умолчанию — подставится в следующий раз">
                                    💾 Сохранить
                                </button>
                            </div>
                        </div>

                        {{-- Заголовки колонок --}}
                        <div class="flex items-center gap-2 text-[10px] uppercase tracking-wider text-fg-4 px-1 mb-1">
                            <span style="width:18px"></span>
                            <span class="flex-1">Наименование</span>
                            <span style="width:150px">Артикул / OEM</span>
                            <span style="width:96px" title="Необязательно: по умолчанию количество в запрос поставщику не идёт; впишите, только если нужно">Кол-во (опц.)</span>
                            <span style="width:78px" title="M-артикул каталога — не вставляется в письмо">M-арт.</span>
                        </div>

                        {{-- Номенклатура — название (по языку) + артикул + кол-во, всё редактируемое.
                             M-арт. → попап с OEM-артикулами каталога (клик добавляет/убирает в поле). --}}
                        <div class="space-y-1.5">
                            @foreach($rows as $i => $r)
                                @php
                                    $oem = $this->oemOptions[$r['id']] ?? ['sku' => '', 'name' => '', 'options' => []];
                                    $addedOem = collect(explode(',', (string) ($this->editedOem[$r['id']] ?? '')))
                                        ->map(fn ($p) => mb_strtolower(trim($p)))->filter()->values()->all();
                                @endphp
                                <div wire:key="prev-{{ $blk['lang'] }}-{{ $r['id'] }}" x-data="{ oem: false }">
                                    <div class="flex items-center gap-2">
                                        <span class="text-[11px] text-fg-4 text-right" style="width:18px">{{ $i + 1 }}.</span>
                                        <input type="text" wire:model.lazy="{{ $r['name_model'] }}.{{ $r['id'] }}"
                                               class="flex-1 px-2 h-[28px] border rounded bg-surface text-[12.5px] outline-none focus:border-sky-500 {{ $r['cyrillic'] ? 'border-amber-400' : 'border-border' }}">
                                        @if($r['cyrillic'])
                                            <span class="chip chip-warn text-[10px]" title="Похоже на русское название — переведите для англоязычного поставщика">⚠ рус.</span>
                                        @endif
                                        {{-- Компактное поле артикула; в режиме выбора OEM прячем — ниже широкое --}}
                                        <input type="text" wire:model.lazy="editedOem.{{ $r['id'] }}" placeholder="—" x-show="!oem"
                                               class="px-2 h-[28px] border border-border rounded bg-surface text-[12px] mono outline-none focus:border-sky-500" style="width:150px">
                                        <input type="text" wire:model.lazy="{{ $r['qty_model'] }}.{{ $r['id'] }}" placeholder="—"
                                               class="px-2 h-[28px] border border-border rounded bg-surface text-[12px] outline-none focus:border-sky-500" style="width:96px">
                                        {{-- M-артикул: показываем рядом, НЕ вставляем в письмо; клик — попап OEM --}}
                                        <button type="button" @click="oem = !oem" style="width:78px"
                                                class="chip mono text-[10px] truncate" :class="oem ? 'chip-sky' : 'chip-neutral'"
                                                title="M-артикул каталога (не идёт в письмо) — показать OEM-артикулы">{{ $oem['sku'] ?: '—' }}</button>
                                    </div>
                                    {{-- Попап: широкое поле «Артикул/OEM» на всю строку (видно все выбранные)
                                         + чипы OEM каталога с подсветкой уже добавленных. --}}
                                    <div x-show="oem" x-cloak class="mt-1 mb-1 p-2 rounded-md bg-surface border border-border-subtle" style="margin-left:26px">
                                        <div class="text-[11px] text-fg-2 font-medium mb-1.5">{{ $oem['name'] ?: '—' }}</div>
                                        <div class="flex items-center gap-1.5 mb-2">
                                            <span class="text-[10px] uppercase tracking-wider text-fg-4 shrink-0">Артикул / OEM</span>
                                            <input type="text" wire:model.lazy="editedOem.{{ $r['id'] }}" placeholder="—"
                                                   class="flex-1 px-2 h-[28px] border border-border rounded bg-surface text-[12px] mono outline-none focus:border-sky-500">
                                        </div>
                                        @if(!empty($oem['options']))
                                            <div class="text-[10px] uppercase tracking-wider text-fg-4 mb-1">OEM-артикулы каталога — клик добавляет / убирает</div>
                                            <div class="flex flex-wrap gap-1.5">
                                                @foreach($oem['options'] as $opt)
                                                    @php $isAdded = in_array(mb_strtolower($opt['article']), $addedOem, true); @endphp
                                                    <button type="button" wire:click="toggleOem({{ $r['id'] }}, @js($opt['article']))"
                                                            class="inline-flex items-center gap-1 px-2 py-1 rounded border border-border bg-surface-2 hover:bg-hover text-[11.5px]"
                                                            @style(['border-color:#10b981;background:#ecfdf5;color:#065f46' => $isAdded])
                                                            title="{{ $isAdded ? 'Убрать' : 'Добавить' }} {{ $opt['article'] }}">
                                                        <span class="font-semibold" @style(['color:#059669' => $isAdded, 'color:#0369a1' => !$isAdded])>{{ $isAdded ? '✓' : '＋' }}</span>
                                                        <span class="mono">{{ $opt['article'] }}</span>
                                                        @if($opt['brand'] !== '')<span class="text-fg-4 text-[10.5px]">· {{ $opt['brand'] }}</span>@endif
                                                    </button>
                                                @endforeach
                                            </div>
                                        @else
                                            <div class="text-[11.5px] text-fg-4">В каталоге нет отдельных OEM-артикулов для этой позиции.</div>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        {{-- Заключительная фраза после позиций (редактируемая + сохранение персонального дефолта) --}}
                        <div class="mt-2">
                            <div class="flex items-center gap-1.5">
                                <input type="text" wire:model.lazy="{{ $blk['closing_model'] }}"
                                       class="flex-1 px-2 h-[28px] border border-border rounded bg-surface text-[12.5px] outline-none focus:border-sky-500"
                                       title="Фраза после списка позиций (перед № заявки)">
                                <button type="button" wire:click="savePersonalText('closing', '{{ $blk['lang'] }}')"
                                        class="btn btn-sm shrink-0" title="Сохранить как ваш текст по умолчанию — подставится в следующий раз">
                                    💾 Сохранить
                                </button>
                            </div>
                        </div>
                        @if($blk['lang'] === 'en')
                            <div class="text-[10.5px] text-fg-4 mt-2">Каталожные позиции — английское название (name_en). Остальные — кнопка «Перевести позиции (ИИ)» или вручную (⚠ помечены кириллицей). Артикул и кол-во правятся при неверном распознавании.</div>
                        @endif
                    </div>
                @endforeach
            @endif

            <div>
                <label class="block text-[11.5px] text-fg-3 mb-1">Примечание <span class="text-fg-4">(необязательно)</span></label>
                <textarea wire:model.blur="note" rows="2" placeholder="Напр.: срочно; нужен аналог; уточните срок доставки"
                          class="w-full px-2 py-1.5 border border-border rounded-md bg-surface text-[12.5px] outline-none focus:border-sky-500"></textarea>
            </div>

            {{-- Вложения заявки: компактные превью с лайтбоксом (как в «Переписке»),
                 для остальных — ссылка скачать. Лайтбокс — общий (open-image). --}}
            @if($atts->isNotEmpty())
                @php
                    $imgExt = ['jpg','jpeg','png','gif','webp','bmp','tif','tiff','svg'];
                    $isImg = fn ($a) => ($a->mime_type && \Illuminate\Support\Str::startsWith(strtolower($a->mime_type), 'image/'))
                        || in_array(strtolower(\Illuminate\Support\Str::afterLast($a->filename, '.')), $imgExt, true);
                    $imgGallery = $atts->filter($isImg)->values()->map(fn ($a) => [
                        'src' => route('attachments.preview', $a->id),
                        'name' => $a->filename,
                        'dl' => route('attachments.download', $a->id),
                    ])->all();
                    $imgIdx = 0;
                @endphp
                <div>
                    <label class="block text-[11.5px] text-fg-3 mb-1">Файлы из переписки с клиентом <span class="text-fg-4">(все письма заказчика)</span></label>
                    <div class="flex flex-wrap gap-2" x-data="{ items: @js($imgGallery) }">
                        @foreach($atts as $a)
                            <div class="border border-border rounded-md overflow-hidden {{ ($selectedAttachments[$a->id] ?? false) ? 'ring-1 ring-sky-400' : '' }} bg-surface" style="width:116px">
                                @if($isImg($a))
                                    <button type="button"
                                            x-on:click="$dispatch('open-image', { items: items, index: {{ $imgIdx }} })"
                                            class="block text-left" title="Просмотр: {{ $a->filename }}" style="width:116px">
                                        <img src="{{ route('attachments.preview', $a->id) }}" alt="{{ $a->filename }}" loading="lazy"
                                             style="width:116px;height:80px;object-fit:cover;display:block">
                                    </button>
                                    @php $imgIdx++; @endphp
                                @else
                                    @include('partials.file-link', ['url' => route('attachments.preview', $a->id), 'fileDl' => route('attachments.download', $a->id), 'name' => (string) $a->filename, 'mime' => $a->mime_type,
                                        'fileClass' => 'flex items-center justify-center bg-surface-2 text-sky-700 hover:bg-hover text-[11px]', 'fileStyle' => 'width:116px;height:80px',
                                        'fileLabel' => '<span class="text-center"><span class="text-[18px] block">📄</span>'.e(\Illuminate\Support\Str::upper(\Illuminate\Support\Str::afterLast($a->filename, '.')) ?: 'BIN').'</span>'])
                                @endif
                                <label class="flex items-center gap-1 px-1.5 py-1 cursor-pointer border-t border-border-subtle">
                                    <input type="checkbox" wire:model.live="selectedAttachments.{{ $a->id }}">
                                    <span class="text-[10.5px] text-fg-2 truncate" title="{{ $a->filename }}">{{ \Illuminate\Support\Str::limit($a->filename, 12) }}</span>
                                </label>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            {{-- Второй ряд: фото из КАТАЛОГА по выбранным позициям. Отмеченные
                 прикрепляются к RFQ каждому поставщику (attachPhoto). --}}
            @php $catPhotos = $this->selectedCatalogPhotos; @endphp
            @if(! empty($catPhotos))
                <div>
                    <label class="block text-[11.5px] text-fg-3 mb-1">Фото из каталога <span class="text-fg-4">(по выбранным позициям)</span></label>
                    <div class="flex flex-wrap gap-2">
                        @foreach($catPhotos as $ph)
                            <div wire:key="catphoto-{{ $ph['item_id'] }}"
                                 class="border border-border rounded-md overflow-hidden {{ ($attachPhoto[$ph['item_id']] ?? false) ? 'ring-1 ring-sky-400' : '' }} bg-surface" style="width:116px">
                                <a href="{{ $ph['full'] }}" target="_blank" rel="noopener noreferrer" class="block"
                                   title="Открыть полноразмерное: {{ $ph['name'] }}" style="width:116px">
                                    <img src="{{ $ph['thumb'] }}" alt="{{ $ph['name'] }}" loading="lazy"
                                         style="width:116px;height:80px;object-fit:cover;display:block">
                                </a>
                                <label class="flex items-center gap-1 px-1.5 py-1 cursor-pointer border-t border-border-subtle">
                                    <input type="checkbox" wire:model.live="attachPhoto.{{ $ph['item_id'] }}">
                                    <span class="text-[10.5px] text-fg-2 truncate" title="{{ $ph['name'] }}">{{ \Illuminate\Support\Str::limit($ph['name'], 12) }}</span>
                                </label>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            {{-- Файлы с диска --}}
            <div>
                <label class="block text-[11.5px] text-fg-3 mb-1">Прикрепить файлы с диска</label>
                <input type="file" wire:model="newFiles" multiple class="text-[12px]">
                @error('newFiles.*') <div class="text-[11px] text-red-600 mt-0.5">{{ $message }}</div> @enderror
                @if(count($newFiles) > 0)
                    <div class="flex flex-wrap gap-2 mt-1.5">
                        @foreach($newFiles as $idx => $f)
                            <span class="inline-flex items-center gap-1 text-[11.5px] bg-surface border border-border rounded px-2 py-0.5">
                                {{ \Illuminate\Support\Str::limit($f->getClientOriginalName(), 30) }}
                                <button type="button" wire:click="removeNewFile({{ $idx }})" class="text-red-600">×</button>
                            </span>
                        @endforeach
                    </div>
                @endif
            </div>

            @error('send') <div class="text-[12px] text-red-600">{{ $message }}</div> @enderror
            {{-- Англоязычному поставщику — только английские названия: пока не готовы, отправка недоступна (19.11.2026). --}}
            @php $enGaps = $this->englishNameGaps; @endphp
            @if($enGaps !== [])
                <div class="text-[12px]" style="padding: 8px 10px; border: 1px solid var(--amber-300, #fcd34d); border-radius: 6px; background: var(--amber-50, #fffbeb); color: var(--amber-800, #92400e);">
                    <b>Не удалось подготовить английские названия</b> для англоязычных поставщиков: «{{ implode('», «', $enGaps) }}».
                    Нажмите «🌐 Перевести позиции (ИИ)» или впишите названия по-английски — до этого отправка недоступна.
                </div>
            @endif
            {{-- Отмечен ящик без роли «Расценка» — запрос уйдёт именно туда (20.11.2026, alex@unisystem.si). Не запрет. --}}
            @foreach($this->nonQuotingPicks as $nq)
                <div wire:key="nq-{{ $nq['email'] }}" class="text-[12px]" style="padding: 8px 10px; border: 1px solid var(--amber-300, #fcd34d); border-radius: 6px; background: var(--amber-50, #fffbeb); color: var(--amber-800, #92400e);">
                    <b class="mono">{{ $nq['email'] }}</b> — {{ $nq['topics'] !== [] ? 'контакт: '.mb_strtolower(implode(', ', $nq['topics'])) : 'контакт без роли' }}, не для расценки. Запрос уйдёт именно на этот адрес.
                    @if($nq['default'])Для расценки по умолчанию — <span class="mono">{{ $nq['default'] }}</span>.@endif
                </div>
            @endforeach

            <div class="flex items-center gap-2 pt-2 border-t border-border-subtle">
                <button type="button" wire:click="openEmailPreview" wire:loading.attr="disabled" wire:target="openEmailPreview,newFiles"
                        class="btn" @disabled($selItems === 0 || $selSups === 0)
                        title="Посмотреть письмо каждого поставщика — ровно как оно уйдёт">
                    <span wire:loading.remove wire:target="openEmailPreview">👁 Предпросмотр письма</span>
                    <span wire:loading wire:target="openEmailPreview">Собираю…</span>
                </button>
                <button type="button" wire:click="send" wire:loading.attr="disabled" wire:target="send,newFiles"
                        class="btn btn-primary" @disabled($selItems === 0 || $selSups === 0 || $enGaps !== [])
                        @if($enGaps !== []) title="Нет английских названий — переведите позиции" @endif>
                    <span wire:loading.remove wire:target="send">Отправить запросы ({{ $selSups }})</span>
                    <span wire:loading wire:target="send">Отправляю…</span>
                </button>
                <span class="text-[11.5px] text-fg-3">каждому поставщику — отдельное письмо с его позициями</span>
                @if($draftSavedAt)
                    <span class="ml-auto text-[11.5px] text-fg-3" title="Выбор и тексты сохраняются сами — можно уйти на другую вкладку и вернуться. Файлы, загруженные с компьютера, в черновике не сохраняются.">
                        Черновик сохранён · {{ $draftSavedAt }}
                        <button type="button" class="text-sky-700 hover:underline ml-1" wire:click="resetDraft"
                                wire:confirm="Сбросить черновик? Выбор позиций, поставщиков и правки текста вернутся к начальным.">Сбросить</button>
                    </span>
                @endif
            </div>
        </div>
    </div>

    </section>

    {{-- ─────────── МОДАЛКА «Предпросмотр письма» ───────────
         Рендерит РОВНО то, что уйдёт (та же view emails.supplier-rfq, те же
         правки/язык/обращение) — по табу на каждого отмеченного поставщика.
         x-teleport=body обязателен: у предков есть transform, fixed без
         телепорта уезжает в подвал (см. плавающий композер). --}}
    @if($previewOpen && $this->emailPreview)
        @php $p = $this->emailPreview; @endphp
        <template x-teleport="body">
            <div style="position: fixed; inset: 0; z-index: 70; background: rgba(15, 23, 42, 0.45);
                        display: flex; align-items: center; justify-content: center; padding: 16px;"
                 wire:click.self="closeEmailPreview">
                <div style="width: min(780px, 96vw); max-height: 92vh; display: flex; flex-direction: column;
                            background: var(--bg-surface); border: 1px solid var(--border-strong);
                            border-radius: 10px; box-shadow: 0 18px 50px rgba(15, 23, 42, 0.35); overflow: hidden;">
                    {{-- Шапка + табы поставщиков --}}
                    <div style="flex: 0 0 auto; display: flex; align-items: center; gap: 8px; flex-wrap: wrap;
                                padding: 10px 14px; background: var(--bg-surface-2); border-bottom: 1px solid var(--border-subtle);">
                        <span class="text-[13px] font-semibold text-fg-1">👁 Предпросмотр письма</span>
                        @foreach($this->previewSupplierTabs as $tab)
                            <button type="button" wire:click="setPreviewSupplier({{ $tab['id'] }})"
                                    class="chip {{ $tab['id'] === $previewSupplierId ? 'chip-info' : 'chip-neutral' }}">
                                {{ \Illuminate\Support\Str::limit($tab['label'], 28) }}@if($tab['lang'] === 'en') · EN @endif
                            </button>
                        @endforeach
                        <span style="flex: 1;"></span>
                        <button type="button" wire:click="closeEmailPreview"
                                class="text-fg-3 hover:text-fg-1 text-[14px]" style="padding: 2px 6px; line-height: 1;">✕</button>
                    </div>

                    {{-- Кому / Тема --}}
                    <div style="flex: 0 0 auto; padding: 8px 14px; border-bottom: 1px solid var(--border-subtle);"
                         class="text-[12.5px]">
                        <div><span class="text-fg-3 uppercase text-[11px] tracking-wider font-semibold">Кому:</span>
                            <span class="text-fg-1 mono">{{ $p['supplier'] }} &lt;{{ $p['to'] }}&gt;</span></div>
                        <div class="mt-0.5"><span class="text-fg-3 uppercase text-[11px] tracking-wider font-semibold">Тема:</span>
                            <span class="text-fg-1">{{ $p['subject'] }}</span></div>
                    </div>

                    {{-- Само письмо (изолированно в iframe — стили письма не текут в CRM) --}}
                    <iframe sandbox="" srcdoc="{{ $p['html'] }}"
                            style="flex: 1 1 auto; width: 100%; min-height: 320px; height: 52vh; border: none; background: #f5f6f8;"></iframe>

                    {{-- Вложения + подпись --}}
                    <div style="flex: 0 0 auto; padding: 8px 14px; border-top: 1px solid var(--border-subtle);" class="text-[12px]">
                        @if(count($p['attachments']) > 0)
                            <div class="text-fg-2">📎 Вложения ({{ count($p['attachments']) }}):
                                {{ \Illuminate\Support\Str::limit(implode(', ', $p['attachments']), 160) }}</div>
                        @endif
                        <div class="text-fg-3 mt-0.5">К письму автоматически добавится подпись менеджера.</div>
                    </div>

                    {{-- Действия --}}
                    <div style="flex: 0 0 auto; display: flex; align-items: center; gap: 8px;
                                padding: 10px 14px; background: var(--bg-surface-2); border-top: 1px solid var(--border-subtle);">
                        <button type="button" wire:click="send" wire:loading.attr="disabled" wire:target="send"
                                class="btn btn-primary" @disabled($this->englishNameGaps !== [])
                                @if($this->englishNameGaps !== []) title="Нет английских названий — вернитесь к правкам и переведите позиции" @endif>
                            <span wire:loading.remove wire:target="send">Отправить запросы ({{ $selSups }})</span>
                            <span wire:loading wire:target="send">Отправляю…</span>
                        </button>
                        <button type="button" wire:click="closeEmailPreview" class="btn">Вернуться к правкам</button>
                    </div>
                </div>
            </div>
        </template>
    @endif
    @endif {{-- canDispatch --}}

    {{-- Пилот QuoteParts (отдельная кнопка «Запрос через QuoteParts») убран 20.11.2026: «Отправить запросы» выше сама
         отправляет через QuoteParts тем, кто в нём, остальным — письмом; вторая кнопка путала. --}}

    {{-- Нижняя полоса «Выбрано N из M» и выгрузка в 1С — в блоке предложений (PriceOffers в режиме заявки), та же, что в
         «Актуализации цен» (02.12.2026). Прежняя своя полоса заявки (_supplier-bar) знала только запросы этой заявки. --}}
</div>
