{{-- «Сводка» заявки по её картине (App\Services\Request\Picture): позиции и работа по ним, кто кому должен, документы,
     поставщики, переписка, расхождения, последнее событие. Detail::requestPicture. --}}
@php
    $rp = $this->requestPicture;
    $p = $rp['picture'];
    $B = \App\Services\Request\Picture\RequestPictureBuilder::class;
    $d = fn (?string $at) => $B::human($at);
    $days = function (?string $at) {
        if (! $at) return null;
        $h = (int) \Illuminate\Support\Carbon::parse($at)->diffInHours(now(), false);
        return $h < 24 ? 'сегодня' : intdiv($h, 24).' дн.';
    };
    $positions = collect($p['positions'] ?? []);
    $active = $positions->where('active', true);
    $stateShort = [
        'paid' => 'оплачено', 'invoiced' => 'в счёте', 'invoiced_probably' => 'в счёте', 'quoted' => 'в КП', 'quoted_probably' => 'в КП',
        'resolved' => 'закрыто без КП', 'deferred' => 'ответим позже', 'supplier_price' => 'выбрать поставщика', 'suggested' => 'предложено',
        'waiting_supplier' => 'собираем цены', 'ask_more' => 'дозапросить', 'matched' => 'к КП готово', 'matched_noprice' => 'цены нет', 'chosen' => 'актуализировать цену', 'unmatched' => 'не подобрано',
    ];
    $stateTone = ['paid' => 'chip-ok', 'invoiced' => 'chip-ok', 'invoiced_probably' => 'chip-ok', 'quoted' => 'chip-info', 'quoted_probably' => 'chip-info',
        'waiting_supplier' => 'chip-neutral', 'ask_more' => 'chip-warn', 'supplier_price' => 'chip-warn', 'chosen' => 'chip-warn', 'matched' => 'chip-ok', 'matched_noprice' => 'chip-warn', 'unmatched' => 'chip-warn'];
    $byState = $active->groupBy(fn ($x) => ($x['no_offer'] ?? false) ? 'не можем предложить' : $stateShort[$x['state']] ?? $x['state_label']);
    $suggested = $positions->where('active', false)->where('state', 'suggested')->count();
    $removed = $positions->where('active', false)->where('state', '!=', 'suggested')->count();
    $addedLater = $active->where('added_later', true)->count();
    $party = ['we' => 'Мы', 'client' => 'Клиент', 'supplier' => 'Поставщик'];
    $to = ['we' => 'нам', 'client' => 'клиенту', 'supplier' => 'поставщику'];
    $owed = collect($p['owed'] ?? []);
    $docs = collect($p['documents'] ?? []);
    $suppliers = collect($p['suppliers'] ?? []);
    $dialog = $p['dialog'] ?? null;
    $openQ = collect($dialog['questions'] ?? [])->whereNull('answer_letter_id')->values();
    // Слова клиента, которые важно сверить с системой; «просят счёт» уже в «Должны».
    $claims = collect($dialog['claims'] ?? [])->where('who', 'клиент')->reject(fn ($c) => in_array($c['kind'], ['просят счёт', 'другое'], true))->values();
    // Последнее настоящее событие — письмо, документ, статус, цена; служебные записи истории картины — нет.
    $last = collect($p['chronicle'] ?? [])->reject(fn ($c) => ($c['kind'] ?? null) === 'change')->last();
    $row = 'display: grid; grid-template-columns: 96px minmax(0, 1fr); gap: 2px 10px; padding: 8px 0; border-top: 1px solid var(--border-subtle);';
    $label = 'font-size: 12px; color: var(--fg-3); padding-top: 1px;';
@endphp
<div class="ds-card" style="min-width: 0; overflow-wrap: anywhere;">
    <div class="ds-card-header">
        <h3>Сводка</h3>
        <span class="flex-1"></span>
        @if($rp['stale'])<span class="chip chip-neutral">обновляется</span>@endif
        {{-- Карточка открыта давно, а заявка изменилась в фоне — сводка и шаг подтянутся сами (Detail::pictureCheck). --}}
        <div wire:poll.30s="pictureCheck" style="display: none"></div>
    </div>
    <div class="ds-card-body" style="padding-top: 4px; font-size: 13px; color: var(--fg-1);">
        {{-- Позиции --}}
        <div style="{{ $row }} border-top: 0;">
            <div style="{{ $label }}">Позиции</div>
            <div>
                <div style="display: flex; flex-wrap: wrap; gap: 4px; align-items: center;">
                    <b>{{ $active->count() }}</b>
                    @foreach($byState as $state => $list)
                        <span class="chip {{ $stateTone[$list->first()['state']] ?? 'chip-neutral' }}">{{ $state }} {{ $list->count() }}</span>
                    @endforeach
                </div>
                @if($addedLater || $suggested || $removed)
                    <div style="font-size: 12px; color: var(--fg-3); margin-top: 3px;">
                        {{ collect([$addedLater ? 'добавлено позже '.$addedLater : null, $suggested ? 'предложено, ждёт решения '.$suggested : null, $removed ? 'убрано '.$removed : null])->filter()->implode(' · ') }}
                    </div>
                @endif
            </div>
        </div>

        {{-- Кто кому что должен --}}
        <div style="{{ $row }}">
            <div style="{{ $label }}">Должны</div>
            <div style="display: flex; flex-direction: column; gap: 3px;">
                @forelse($owed->take(5) as $o)
                    @php $ow = \App\Services\Request\Picture\RequestPictureWords::owed($o, $p); @endphp
                    <div>
                        <span style="color: {{ $o['who'] === 'we' ? 'var(--red-700, #b91c1c)' : 'var(--fg-2)' }}; font-weight: {{ $o['who'] === 'we' ? 600 : 400 }};">{{ $ow['who'] }}:</span>
                        {{ $ow['text'] }}
                        <span style="font-size: 12px; color: var(--fg-3);">· {{ $days($o['since']) }}@if(! empty($o['due'])) · срок до {{ $d($o['due']) }}@endif</span>
                    </div>
                @empty
                    <div style="color: var(--fg-3);">никто никому — работа по заявке закончена или она закрыта</div>
                @endforelse
                @if($owed->count() > 5)<div style="font-size: 12px; color: var(--fg-3);">и ещё {{ $owed->count() - 5 }}</div>@endif
            </div>
        </div>

        {{-- Документы --}}
        @if($docs->isNotEmpty())
            <div style="{{ $row }}">
                <div style="{{ $label }}">Документы</div>
                <div style="display: flex; flex-direction: column; gap: 3px;">
                    @foreach($docs as $doc)
                        @php $pay = $doc['payment'] ?? null; @endphp
                        <div>
                            {{ $doc['type'] === 'КП' ? 'КП' : 'Счёт' }} <span class="mono">№{{ $doc['number'] }}</span>
                            · {{ $B::money((float) $doc['total'], $doc['currency']) }}
                            <span style="font-size: 12px; color: var(--fg-3);">· {{ $d($doc['at']) }}@if(($doc['versions'] ?? 1) > 1) · версий {{ $doc['versions'] }}@endif</span>
                            @if($pay)
                                <span class="chip {{ ['paid' => 'chip-ok', 'partial' => 'chip-warn', 'cancelled' => 'chip-neutral', 'unpaid' => 'chip-warn'][$pay['state']] ?? 'chip-neutral' }}">
                                    {{ ['paid' => 'оплачен', 'partial' => 'частично', 'cancelled' => 'отменён', 'unpaid' => 'не оплачен'][$pay['state']] ?? $pay['state'] }}@if($pay['state'] === 'unpaid' && $pay['expires_at']) до {{ $d($pay['expires_at']) }}@endif
                                </span>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        {{-- Поставщики --}}
        @if($suppliers->isNotEmpty())
            <div style="{{ $row }}">
                <div style="{{ $label }}">Поставщики</div>
                <div>
                    спросили {{ $suppliers->count() }} · ответили {{ $suppliers->where('replied', true)->count() }}
                    @php $prices = (int) $suppliers->sum('prices'); @endphp
                    @if($prices) · цен {{ $prices }}@endif
                    @php $silent = $suppliers->where('replied', false)->pluck('who')->take(3); @endphp
                    @if($silent->isNotEmpty())
                        <div style="font-size: 12px; color: var(--fg-3); margin-top: 2px;">ждём: {{ $silent->implode(', ') }}@if($suppliers->where('replied', false)->count() > 3) и др.@endif</div>
                    @endif
                </div>
            </div>
        @endif

        {{-- Переписка: вопросы без ответа и слова клиента --}}
        @if($openQ->isNotEmpty() || $claims->isNotEmpty())
            <div style="{{ $row }}">
                <div style="{{ $label }}">Переписка</div>
                <div style="display: flex; flex-direction: column; gap: 3px;">
                    @foreach($openQ->take(3) as $q)
                        <div><span style="color: var(--fg-3);">{{ $q['from'] === 'мы' ? 'Ждём ответа '.($q['to'] === 'клиент' ? 'клиента' : 'поставщика') : ($q['from'] === 'клиент' ? 'Клиент спросил' : 'Поставщик спросил') }}, {{ $d($q['at']) }}:</span> «{{ rtrim($q['q'], '.') }}»</div>
                    @endforeach
                    @foreach($claims->take(3) as $c)
                        <div><span style="color: var(--fg-3);">клиент {{ $d($c['at']) }}:</span> {{ $c['kind'] }} — {{ $c['text'] }}</div>
                    @endforeach
                </div>
            </div>
        @endif

        {{-- Расхождения письма ↔ система --}}
        @if(! empty($p['discrepancies']))
            <div style="{{ $row }}">
                <div style="{{ $label }}">Расхождения</div>
                <div style="display: flex; flex-direction: column; gap: 3px; color: var(--amber-800, #92400e);">
                    @foreach(array_slice($p['discrepancies'], 0, 4) as $x)
                        <div>{{ $x }}</div>
                    @endforeach
                </div>
            </div>
        @endif

        {{-- Последнее событие --}}
        @if($last)
            <div style="{{ $row }}">
                <div style="{{ $label }}">Последнее</div>
                @php
                    // Статус — без служебных пометок («AI detector: …», «Авто-распределение после парсинга позиций»).
                    $lastText = (string) $last['text'];
                    if (($last['kind'] ?? null) === 'status' && preg_match('/^статус: .*?→\s*(.+?)(?:\s+—\s+(.*))?$/u', $lastText, $sm)) {
                        $why = trim(preg_replace('/^AI detector:\s*/u', '', (string) ($sm[2] ?? '')));
                        $why = $why === 'Авто-распределение после парсинга позиций.' || $why === 'Авто-распределение после парсинга позиций' ? 'назначена автоматически' : $why;
                        $lastText = 'Статус «'.trim($sm[1]).'»'.($why !== '' ? ' — '.mb_strtolower(mb_substr($why, 0, 1)).mb_substr(rtrim($why, '.'), 1) : '');
                    }
                @endphp
                <div><span style="font-size: 12px; color: var(--fg-3);">{{ $d($last['at']) }}</span> {{ \Illuminate\Support\Str::limit($lastText, 160) }}</div>
            </div>
        @endif

        <div style="{{ $row }}">
            <div style="{{ $label }}">Пришла</div>
            <div style="color: var(--fg-2);">
                {{-- $email — письмо заявки из карточки; в «Моём плане» его нет — ящик не показываем. --}}
                {{ $p['request']['channel'] ?? '—' }}@if(($email ?? null)?->mailbox) · {{ $email->mailbox->email }}@endif
                · {{ $d($p['request']['created_at'] ?? null) }}
            </div>
        </div>
    </div>
</div>
