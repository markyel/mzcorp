{{-- Под сведениями шапки: итог последнего действия, состояние заявки и то, что ждёт решения менеджера. Каждое — одной строкой во всю ширину. --}}
@php
    use App\Enums\DetectorType;
    use App\Enums\RequestStatus;

    $fmtQty = fn ($q) => rtrim(rtrim(number_format((float) $q, 2, ',', ' '), '0'), ',');
    $pending = $canManage || $canReassign
        ? \App\Models\RequestItem::query()->where('request_id', $req->id)->where('suggestion_status', 'pending')->orderBy('position')->get()
        : collect();
    // Не показываем: ответ на уточнение (отдельной строкой ниже), «не понял» — применять нечего, и слабые догадки.
    $hints = $canManage
        ? $this->pendingAiDecisions->reject(fn ($s) => in_array($s->detector_type, [DetectorType::InboundClarificationResponse, DetectorType::InboundUnclear], true) || (float) $s->confidence < 0.7)
        : collect();
    $ball = $this->ballInfo;
    $pq = $this->partialQuote;
    $aq = $this->autoQuote;
@endphp

{{-- Итог действия: страница после отправки перезагружается, без этой строки человек не узнал бы, что письмо ушло. --}}
@if(session('status'))<div class="rh-note is-ok" role="status">{{ session('status') }}</div>@endif
@if(session('send_queued'))<div class="rh-note is-warn" role="status">{{ session('send_queued') }}</div>@endif
@error('status')<div class="rh-note is-bad" role="alert">{{ $message }}</div>@enderror
@if($ballWarning)<div class="rh-note is-warn" role="status">{{ $ballWarning }}</div>@endif
@if($autoQuoteNotice)<div class="rh-note {{ $autoQuoteFailed ? 'is-bad' : 'is-ok' }}" role="status">{{ $autoQuoteNotice }}</div>@endif

{{-- Состояние --}}
@if($req->status->isTerminal())
    <div class="rh-note {{ $req->status === RequestStatus::ClosedWon ? 'is-ok' : 'is-calm' }}">
        <div class="rh-t"><b class="rh-note-h">{{ $req->status === RequestStatus::ClosedWon ? 'Закрыта успешно' : 'Закрыта как потеря' }}{{ $req->closed_at ? ' '.$req->closed_at->format('d.m.Y H:i') : '' }}</b>@if($req->closed_lost_reason).
            Причина: {{ \App\Enums\ClosedLostReason::tryFrom($req->closed_lost_reason)?->label() ?? $req->closed_lost_reason }}@endif
            @if($req->closed_lost_comment)<p style="white-space: pre-wrap">{{ $req->closed_lost_comment }}</p>@endif
        </div>
    </div>
@elseif($req->status === RequestStatus::Paused)
    <div class="rh-note is-calm">
        <div class="rh-t"><b class="rh-note-h">На паузе{{ $req->paused_until ? ' до '.$req->paused_until->format('d.m.Y') : '' }}</b>@if($req->paused_until && $req->paused_from_status), потом сама вернётся в «{{ RequestStatus::tryFrom($req->paused_from_status)?->label() ?? $req->paused_from_status }}»@endif
            @if($req->paused_reason)<p style="white-space: pre-wrap">{{ $req->paused_reason }}</p>@endif
        </div>
    </div>
@endif
@if($ball)
    <div class="rh-note is-calm">Ждём от клиента{{ $ball['what'] ? ': ' : '' }}@if($ball['what'])<b class="rh-note-h">{{ $ball['what'] }}</b>@endif, с {{ $ball['since']->format('d.m') }}.
        @if($req->attention_required_at)Если промолчит, заявка всплывёт {{ $req->attention_required_at->format('d.m') }}.@endif</div>
@endif

{{-- Досылка полного КП: менеджер может её прекратить — клиент мог передумать, не дождавшись второй половины. --}}
@if($pq)
    <div class="rh-note is-warn">
        <div class="rh-row">
            <div class="rh-t"><b class="rh-note-h">Частичное КП: ждём цену</b>
                <p>@if($pq['stopped'])Досылка остановлена — полное КП само не уйдёт.
                    @elseif($pq['expired'])Две недели на досылку вышли — дальше только вручную.
                    @else Позиций без цены: {{ $pq['pending'] }}@if($pq['priced'] > 0), у {{ $pq['priced'] }} из них цена в 1С уже появилась@endif. Полное КП уйдёт само, когда цена будет у всех; частями — не чаще раза в два дня, до {{ $pq['until']->format('d.m.Y') }}.@endif</p>
            </div>
            @if($canManage && ($pq['stopped'] || ! $pq['expired']))
                <div class="rh-b">
                    @if($pq['stopped'])<button type="button" class="btn btn-sm" wire:click="resumePartialQuote">Возобновить досылку</button>
                    @else<button type="button" class="btn btn-sm" wire:click="stopPartialQuote" wire:confirm="Остановить досылку полного КП по этой заявке?">Остановить досылку</button>@endif
                </div>
            @endif
        </div>
    </div>
@endif

{{-- Готовое авто-КП: раскрывается ровно то, что уйдёт письмом, — кнопка отправки только рядом со строками. --}}
@if($aq)
    <div class="rh-note is-ok" wire:key="auto-quote-{{ $aq->id }}" x-data="{ open: false }">
        <div class="rh-row">
            <div class="rh-t"><b class="rh-note-h">Система подготовила КП на {{ number_format((float) $aq->total, 2, ',', ' ') }} ₽</b>
                <p>{{ $aq->pricing }}, посчитано {{ $aq->evaluated_at?->format('d.m H:i') }}. Позиций: {{ count($aq->lines) }}</p></div>
            <div class="rh-b"><button type="button" class="btn btn-sm rh-go" x-on:click="open = ! open" :aria-expanded="open" x-text="open ? 'Свернуть' : @js($canManage ? 'Проверить и отправить' : 'Показать строки')">{{ $canManage ? 'Проверить и отправить' : 'Показать строки' }}</button></div>
        </div>
        <div x-show="open" x-cloak style="max-width: 820px; margin-top: 8px">
            <table style="width: 100%; border-collapse: collapse">
                @foreach($aq->lines as $line)
                    <tr style="border-top: 1px solid var(--border)">
                        <td style="padding: 6px 12px 6px 0; overflow-wrap: anywhere">@if(($line['sku'] ?? '') !== '')<span class="mono" style="color: var(--fg-2)">{{ $line['sku'] }}</span> @endif{{ $line['name'] ?? '' }}</td>
                        <td class="tnum" style="padding: 6px 12px; text-align: right; white-space: nowrap; color: var(--fg-2)">{{ $fmtQty($line['qty'] ?? 0) }} {{ $line['unit'] ?? 'шт.' }} × {{ number_format((float) ($line['unit_price'] ?? 0), 2, ',', ' ') }} ₽</td>
                        <td class="tnum" style="padding: 6px 0; text-align: right; white-space: nowrap">{{ number_format((float) ($line['total'] ?? 0), 2, ',', ' ') }} ₽</td>
                    </tr>
                @endforeach
            </table>
            @if($canManage)
                <div class="rh-row" style="margin-top: 8px">
                    <div class="rh-b">
                        <button type="button" class="btn btn-sm btn-primary" wire:click="sendAutoQuote" wire:loading.attr="disabled" wire:target="sendAutoQuote"
                                wire:confirm="Отправить это КП клиенту на {{ $req->client_email }}?">Отправить клиенту</button>
                        <button type="button" class="btn btn-sm" wire:click="editAutoQuote">Поправить письмом</button>
                    </div>
                    <div class="rh-t"><p>КП с номером и PDF по шаблону уйдёт ответом в переписку на {{ $req->client_email ?: '— адреса нет' }}; заявка станет «КП отправлено».</p></div>
                </div>
            @endif
        </div>
    </div>
@endif

@include('livewire.requests.partials.header-answer')

{{-- Позиции из ответа клиента, которые система не решилась добавить сама. --}}
@if($pending->isNotEmpty())
    <div class="rh-note is-warn" x-data="{ all: false }">
        <div class="rh-note-h">В ответе клиента {{ $pending->count() === 1 ? 'есть товар, которого нет' : 'есть товары, которых нет' }} в заявке</div>
        @foreach($pending as $i => $pp)
            <div class="rh-row" wire:key="pending-{{ $pp->id }}" @if($i >= 3) x-show="all" x-cloak @endif>
                <div class="rh-t">{{ $pp->parsed_name ?: 'Без названия' }}@if($pp->parsed_article), арт. <span class="mono">{{ $pp->parsed_article }}</span>@endif{{ $pp->parsed_brand && ! str_contains(mb_strtolower((string) $pp->parsed_name), mb_strtolower($pp->parsed_brand)) ? ', '.$pp->parsed_brand : '' }}@if($pp->parsed_qty) — {{ $fmtQty($pp->parsed_qty) }} {{ $pp->parsed_unit ?: 'шт.' }}@endif
                    <p>{{ $pp->suggestion_reason ?: 'Система не уверена, что это новая позиция' }}</p></div>
                <div class="rh-b">
                    <button type="button" class="btn btn-sm rh-go" wire:click="applyPositionSuggestion({{ $pp->id }})"><x-action-icon name="plus" />Добавить в заявку</button>
                    <button type="button" class="btn btn-sm" wire:click="rejectPositionSuggestion({{ $pp->id }})">Не добавлять</button>
                </div>
            </div>
        @endforeach
        @if($pending->count() > 3)<button type="button" class="rh-link" style="margin-top: 8px" x-show="! all" x-on:click="all = true">Показать ещё {{ $pending->count() - 3 }}</button>@endif
    </div>
@endif

{{-- Подсказки системы по письмам --}}
@foreach($hints as $h)
    @php
        $isNew = $h->detector_type === DetectorType::InboundPossibleNewRequest;
        $to = $h->detector_type->targetStatus();
        $info = is_array($h->payload) ? $h->payload : [];
        $because = ($info['cited_phrase'] ?? null) ? '«'.\Illuminate\Support\Str::limit($info['cited_phrase'], 180).'»' : \Illuminate\Support\Str::limit((string) ($info['reasoning'] ?? ''), 180);
    @endphp
    <div class="rh-note is-info" wire:key="ai-{{ $h->id }}">
        <div class="rh-row">
            <div class="rh-t"><b class="rh-note-h">{{ $isNew ? 'Похоже, клиент прислал новую заявку' : $h->detector_type->label() }}</b>@if($to). Предлагаю статус «{{ $to->label() }}»@if($info['suggested_resume_date'] ?? null) до {{ \Illuminate\Support\Carbon::parse($info['suggested_resume_date'])->format('d.m.Y') }}@endif @endif
                <p>Подсказка системы, уверенность {{ (int) round((float) $h->confidence * 100) }}%{{ $because !== '' ? '. '.$because : '' }}</p></div>
            <div class="rh-b">
                @if($isNew)
                    <button type="button" class="btn btn-sm rh-go" wire:click="applyAiDecision({{ $h->id }})" wire:confirm="Создать ОТДЕЛЬНУЮ новую заявку из этого письма клиента? Текущая заявка не изменится.">Создать новую заявку</button>
                @elseif($to && in_array($to, $req->status->allowedTransitions(), true))
                    <button type="button" class="btn btn-sm rh-go" wire:click="applyAiDecision({{ $h->id }})"><x-action-icon name="tick" />Применить</button>
                @else
                    <button type="button" class="btn btn-sm" disabled title="Из текущего статуса перейти нельзя"><x-action-icon name="tick" />Применить</button>
                @endif
                <button type="button" class="btn btn-sm" wire:click="dismissAiDecision({{ $h->id }})">Скрыть</button>
            </div>
        </div>
    </div>
@endforeach
