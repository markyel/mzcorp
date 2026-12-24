{{-- Шапка заявки (24.12.2026): кто и что просит, действия одной строкой, сведения, связанные заявки и то, что ждёт решения. Что кнопкой, а что в меню — RequestCardActions.
     $canManage, $canReply, $canReassign, $canSplit, $lastInbound — из detail.blade.php. --}}
@php
    use App\Enums\MessengerChannel;
    use App\Enums\RequestStatus;

    $acts = app(\App\Services\Request\RequestCardActions::class);
    $links = app(\App\Services\Request\RequestCardLinks::class);
    $statusActs = $canManage || ($canReassign && $req->status === RequestStatus::ClosedLost) ? $acts->buttons($req->status) : [];
    $menuActs = $canManage ? $acts->menu($req->status) : [];

    $badge = $req->displayedStatusBadge;
    $managerHint = $links->managerHint($this->sticky);
    $linkGroups = $links->groups($req, $this->sticky, $this->stickyConnections, $this->twinLinks);
    $delegation = $req->activeDelegations()->with('actingUser:id,name')->first();
    $manualFlag = $req->attention_reason === \App\Enums\AttentionReason::Manual;
    $canFlag = $canManage || $canReassign;
    // Секретарю флаг не даёт и сервер (Detail::toggleManualAttention). На закрытой заявке его можно только снять.
    $canAttend = $canFlag && ! auth()->user()?->hasRole('secretary') && ($manualFlag || ! $req->status->isTerminal());
    $canMarkReseller = $req->client_email && ($req->isAccessibleBy(auth()->user()) || auth()->user()?->hasRole('manager'));
    $canSeeMail = auth()->user()?->hasAnyRole(['manager', 'head_of_sales', 'admin', 'director']);
    $canMerge = $canFlag && ! in_array($req->status, [RequestStatus::Paused, RequestStatus::ClosedWon, RequestStatus::ClosedLost, RequestStatus::Pending, RequestStatus::Paid], true);
    $canSplitHere = $canSplit && ! $req->status->isTerminal() && $req->status !== RequestStatus::Pending
        && ($thread->count() >= 2 || ($req->messenger_chat_id && \App\Models\MessengerMessage::query()->where('request_id', $req->id)->fromClient()->exists()));
    // «КП отправлено» нажато вручную, а ни КП, ни счёта в системе нет — отметку можно снять.
    $quoteMark = $canManage ? app(\App\Services\Request\ManualQuoteMark::class)->find($req) : null;
    $canUnlink = $canFlag && $req->isInheritanceChild();
    $working = ! $req->status->isTerminal() && $req->status !== RequestStatus::Paused;

    // Каталожные цены уже с НДС; без карточки позиция в сумму не входит. Разбивка — внизу вкладки «Позиции».
    $priced = $items->filter(fn ($i) => $i->catalogItem?->price !== null && (float) $i->parsed_qty > 0);
    $sum = $priced->sum(fn ($i) => (float) $i->catalogItem->price * (float) $i->parsed_qty);
    $rub = fn ($v) => number_format((float) $v, 2, ',', ' ').' ₽';
    $total = $items->count();
    $word = trans_choice('позиция|позиции|позиций', $total, [], 'ru');

    $quote = $req->outboundQuotes->first();
    $quoteLinked = $quote?->items->whereNotNull('matched_request_item_id')->count();
    $channel = $req->source || $req->messenger_chat_id ? (MessengerChannel::tryFrom((string) $req->source)?->label() ?? $req->source) : null;
@endphp
@include('livewire.requests.partials.header-style')

<div class="ds-card rh">
    <div class="rh-top">
        <div class="rh-main">
            <div class="rh-line">
                <button type="button" class="rh-code" title="Скопировать номер заявки" x-data="{ done: false }"
                        x-on:click="navigator.clipboard.writeText(@js($req->internal_code)).then(() => { done = true; setTimeout(() => done = false, 1500) }).catch(() => {})">
                    {{ $req->internal_code }}
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                    <span x-show="done" x-cloak style="font: 400 12px var(--font-sans); color: var(--emerald-700)">скопирован</span>
                </button>

                {{-- Номер из 1С обязателен у каждой заявки. Ввод и изменение — менеджер заявки или РОП/директор. --}}
                @if($req->onec_number && ! $editingOneCNumber)
                    <span title="Номер заявки или КП в 1С">1С <b class="mono" style="color: var(--fg-1)">{{ $req->onec_number }}</b></span>
                    @if($this->canChangeOneCNumber())
                        <button type="button" class="rh-link" wire:click="startEditOneCNumber">изменить</button>
                    @endif
                @else
                    <span style="display: inline-flex; flex-wrap: wrap; align-items: center; gap: 6px">
                        <label for="onec-{{ $req->id }}" style="font-weight: 500; color: var(--amber-700)" title="Номер из 1С нужен у каждой заявки, даже если КП ещё не выдано">{{ $editingOneCNumber ? 'Номер 1С' : 'Нет номера 1С' }}</label>
                        <input id="onec-{{ $req->id }}" type="text" class="rh-in" wire:model="oneCNumberInput" wire:keydown.enter="saveOneCNumber" placeholder="номер из 1С">
                        <button type="button" class="btn btn-sm" wire:click="saveOneCNumber">Сохранить</button>
                        @if($editingOneCNumber)
                            <button type="button" class="btn btn-sm btn-ghost" wire:click="cancelEditOneCNumber">Отмена</button>
                            <button type="button" class="btn btn-sm btn-ghost" style="color: var(--red-700)" wire:click="clearOneCNumber"
                                    wire:confirm="Сбросить номер 1С у заявки? Она снова будет помечена «нет № 1С», менеджер сможет ввести номер заново.">Сбросить номер</button>
                        @elseif($this->oneCNumberSuggestion)
                            <button type="button" class="rh-link" wire:click="applyOneCNumberSuggestion" title="Номер распознан в отправленном КП или счёте">подставить {{ $this->oneCNumberSuggestion }} из письма</button>
                        @endif
                    </span>
                @endif

                <span title="Создана {{ $req->created_at?->format('d.m.Y H:i') }}, обновлена {{ $req->updated_at?->format('d.m.Y H:i') }}">от {{ $req->created_at?->format('d.m.Y') ?? '—' }}, {{ $req->created_at?->diffForHumans(['short' => true, 'parts' => 2]) }}</span>
                @if($req->source)
                    <span class="chip chip-info" title="Клиент оформил заявку в боте, адрес почты подтверждён кодом">из {{ $channel }}</span>
                @elseif($email?->mailbox)
                    <span title="Ящик, на который пришло письмо">через {{ $email->mailbox->email }}</span>
                @endif
                @if($canSeeMail)<a class="rh-link" href="{{ route('mail.inbox', ['request' => $req->id]) }}" title="Вся переписка по этой заявке в разделе «Почта»"><x-action-icon name="mail" size="14" />Письма заявки</a>@endif
            </div>

            <h1>{{ $req->subject ?: 'Без темы' }}
                @if($req->isParsingInFlight())
                    <span class="chip chip-info" style="vertical-align: middle" title="Позиции ещё читаются из письма, страница обновится сама">читаю позиции…</span>
                @elseif($total > 0)
                    <small>{{ $total }} {{ $word }}</small>
                @endif
            </h1>

            <div class="rh-line is-client">
                @if($req->client_name)<span style="font-weight: 500; color: var(--fg-1)">{{ $req->client_name }}</span>@endif
                @if($req->client_company)<span>{{ $req->client_company }}</span>@endif
                @if($req->client_email)
                    <button type="button" class="rh-link" style="cursor: copy" x-data="{ done: false }" x-bind:title="done ? 'Скопирован' : 'Скопировать адрес'"
                            x-on:click="navigator.clipboard.writeText(@js((string) $req->client_email)).then(() => { done = true; setTimeout(() => done = false, 1500) }).catch(() => {})">{{ $req->client_email }}<span x-show="done" x-cloak style="margin-left: 6px; font-size: 12px; color: var(--emerald-700)">скопирован</span></button>
                @endif
                @if($req->client_phone)<a class="rh-link" href="tel:{{ $req->client_phone }}">{{ $req->client_phone }}</a>@endif
                @if($req->client_address)<span>{{ $req->client_address }}</span>@endif
                @if($this->clientIsReseller)<span class="chip chip-warn" title="Отметка на адресе клиента, видна во всех его заявках">перепродавец</span>@endif
                @if($req->client_email)
                    {{-- Контрагенты, скидки, статистика заявок. --}}
                    <span class="relative inline-flex">
                        <button type="button" class="rh-link" wire:click="toggleClientCard" wire:loading.attr="disabled" wire:target="toggleClientCard" aria-expanded="{{ $clientCardOpen ? 'true' : 'false' }}"><x-action-icon name="card" />Карточка клиента</button>
                        @if($clientCardOpen && ($card = $this->clientCard))
                            @include('livewire.requests.partials.client-card', ['card' => $card])
                        @endif
                    </span>
                @endif
                @if($canMarkReseller)<button type="button" class="rh-link" wire:click="toggleReseller" title="Отметка на адресе клиента, видна во всех его заявках"><x-action-icon name="tag" />{{ $this->clientIsReseller ? 'снять «перепродавец»' : 'Пометить перепродавцом' }}</button>@endif
            </div>
        </div>

        @if($working && $canReply)
            <div class="rh-acts">
                @if($req->messenger_chat_id)
                    {{-- Клиент пришёл из мессенджера — пишем ему там же: бот замолкает, окно поверх сайта (BotLiveChatService). --}}
                    <button type="button" class="btn btn-primary" wire:click="$dispatch('take-messenger-live', { requestId: {{ $req->id }} })"
                            title="Живой чат с клиентом: бот молчит, пока вы ведёте разговор"><x-action-icon name="chat" />Написать в {{ $channel ?? 'мессенджер' }}</button>
                @endif
                {{-- Плавающее окно ответа: вкладка не меняется, можно писать письмо и смотреть «Позиции». --}}
                <button type="button" class="btn {{ $req->messenger_chat_id ? '' : 'btn-primary' }}" wire:click="composeReply({{ $lastInbound?->id ?: 'null' }})"><x-action-icon :name="$req->messenger_chat_id ? 'mail' : 'reply'" />{{ $req->messenger_chat_id ? 'Письмо' : 'Ответить' }}</button>
            </div>
        @endif
    </div>

    {{-- Слева — статус (редкое — в меню), справа — что сделать с самой заявкой. --}}
    @if($statusActs !== [] || $menuActs !== [] || $canFlag)
        <div class="rh-bar">
            @if($statusActs !== [] || $menuActs !== [] || $canAttend)
                <div class="rh-set" role="group" aria-label="Статус">
                    @foreach($statusActs as $key => $a)
                        <button type="button" class="btn {{ $a['tone'] ? 'is-'.$a['tone'] : '' }}" wire:key="act-{{ $req->status->value }}-{{ $key }}" wire:click="{{ $a['call'] }}" wire:loading.attr="disabled" wire:target="transitionStatus,ballToClient,resumeFromPause,manualReanimate"
                                @if($a['confirm']) wire:confirm="{{ $a['confirm'] }}" @endif @if($a['title']) title="{{ $a['title'] }}" @endif>
                            <x-action-icon :name="$a['icon']" />
                            @if($key === 'ball')<span wire:loading.remove wire:target="ballToClient">{{ $a['label'] }}</span><span wire:loading wire:target="ballToClient">Читаю переписку…</span>@else{{ $a['label'] }}@endif
                        </button>
                    @endforeach
                    @if($menuActs !== [] || $canAttend)
                        <div class="rh-more" wire:key="menu-{{ $req->status->value }}" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape="open = false; $refs.b.focus()">
                            <button type="button" class="btn" x-ref="b" x-on:click="open = ! open" aria-haspopup="true" :aria-expanded="open"><x-action-icon name="swap" />{{ $menuActs !== [] ? 'Сменить статус' : 'Ещё' }}
                                <x-action-icon name="down" size="13" />
                            </button>
                            <div class="rh-menu" x-show="open" x-cloak x-on:click="open = false">
                                @foreach($menuActs as $key => $a)
                                    <button type="button" wire:key="menu-act-{{ $key }}" class="{{ $a['tone'] ? 'is-'.$a['tone'] : '' }}" wire:click="{{ $a['call'] }}" @if($a['confirm']) wire:confirm="{{ $a['confirm'] }}" @endif @if($a['title']) title="{{ $a['title'] }}" @endif><x-action-icon :name="$a['icon']" />{{ $a['label'] }}</button>
                                @endforeach
                                @if($canAttend)
                                    @if($menuActs !== [])<hr>@endif
                                    <button type="button" class="is-warn" wire:click="toggleManualAttention" title="Поднять заявку в списке, чтобы не забыть"><x-action-icon name="flag" />{{ $manualFlag ? 'Снять флаг внимания' : 'Отметить: требует внимания' }}</button>
                                @endif
                            </div>
                        </div>
                    @endif
                </div>
            @endif
            @if($canFlag)
                <div class="rh-set" role="group" aria-label="Заявка">
                    @if($canReassign)<button type="button" class="btn" wire:click="$dispatch('open-reassign-dialog')" title="Передать другому менеджеру"><x-action-icon name="person" />Переподчинить</button>@endif
                    @if($canMerge)<button type="button" class="btn" wire:click="$dispatch('open-merge-dialog')" title="Перенести сюда письма и позиции другой заявки"><x-action-icon name="merge" />Объединить</button>@endif
                    @if($canSplitHere)<button type="button" class="btn" wire:click="$dispatch('open-split-dialog')" title="Вынести часть писем, сообщений мессенджера и позиций в отдельную заявку"><x-action-icon name="split" />Разъединить</button>@endif
                </div>
            @endif
        </div>
    @endif

    <div class="rh-facts">
        <div class="rh-f">
            <span class="rh-l">Статус</span>
            <span class="rh-v">
                <span class="chip {{ $badge['chipClass'] }}"><span class="dot"></span>{{ $badge['label'] }}</span>
                @if($badge['label'] !== $req->status->label())<small title="Заявка дошла до «{{ $badge['label'] }}», а работа сейчас идёт здесь">сейчас: {{ $req->status->label() }}</small>@endif
                @if($quoteMark)<button type="button" class="btn btn-sm" style="height: 24px; padding: 0 8px; font-size: 11.5px" wire:click="undoQuoteMark" wire:loading.attr="disabled" wire:confirm="Снять отметку «{{ $req->peak_status->label() }}»? Её поставили вручную {{ $quoteMark->created_at?->format('d.m в H:i') }}, КП и счёта в системе нет." title="Поставили по ошибке — вернуть, как было"><x-action-icon name="back" size="13" />Отметка ошибочна — снять</button>@endif
                @if($req->price_refresh_state)<span class="chip {{ $req->price_refresh_state->chipClass() }}" title="Обновление цен у поставщиков">{{ $req->price_refresh_state->label() }}</span>@endif
                @if(($req->reanimated_count ?? 0) > 0 && $req->reanimated_at)
                    @php $back = (int) abs(now()->startOfDay()->diffInDays($req->reanimated_at->copy()->startOfDay())); @endphp
                    <span class="chip chip-paused" title="{{ $req->reanimated_at->format('d.m.Y H:i') }}, всего раз: {{ $req->reanimated_count }}">реанимирована {{ match ($back) { 0 => 'сегодня', 1 => 'вчера', default => $req->reanimated_at->format('d.m.Y') } }}@if($req->reanimated_count > 1), {{ $req->reanimated_count }} {{ trans_choice('раз|раза|раз', $req->reanimated_count, [], 'ru') }}@endif</span>
                @endif
                @if($manualFlag)
                    <span class="chip chip-over">требует внимания
                        @if($canAttend)<button type="button" wire:click="toggleManualAttention" wire:confirm="Снять флаг внимания с заявки?" title="Снять флаг" aria-label="Снять флаг внимания" style="padding: 0 0 0 2px; border: 0; background: none; color: inherit; font-size: 14px; line-height: 1; cursor: pointer">×</button>@endif
                    </span>
                @endif
            </span>
        </div>
        <div class="rh-f">
            <span class="rh-l">Менеджер</span>
            <span class="rh-v">
                @if($req->assignedUser)
                    @if($avatar = $req->assignedUser->avatarUrlForStatus($req->status))
                        <img src="{{ $avatar }}" alt="" style="width: 36px; height: 36px; margin: -8px 0; border-radius: 50%; object-fit: cover">
                    @endif
                    {{ $req->assignedUser->name }}
                    @if($managerHint)<small>{{ $managerHint }}</small>@endif
                @else
                    <small>не назначен</small>
                @endif
                @if($delegation)
                    <span class="chip chip-warn" title="На время отсутствия менеджера{{ $req->assignedUser?->unavailable_until ? ' до '.$req->assignedUser->unavailable_until->format('d.m.Y') : '' }}">замещает {{ $delegation->actingUser?->name }}</span>
                @endif
            </span>
        </div>
        @if($total > 0)
            <div class="rh-f" title="Сумма по ценам каталога с НДС, по позициям с карточкой и ценой. Разбивка — внизу вкладки «Позиции»">
                <span class="rh-l">По ценам каталога</span>
                <span class="rh-v tnum">{{ $sum > 0 ? $rub($sum) : '—' }}
                    @if($priced->count() < $total)<small>{{ $priced->count() }} из {{ $total }} {{ trans_choice('позиции|позиций|позиций', $total, [], 'ru') }}</small>@endif</span>
            </div>
        @endif
        @if($quote)
            @php $isInvoice = $quote->document_type?->value === 'outbound_invoice'; @endphp
            <div class="rh-f" title="{{ $quote->document_type?->label() }}{{ $quote->document_number ? ' №'.$quote->document_number : '' }}. Строк, сопоставленных с позициями заявки: {{ $quoteLinked }} из {{ $quote->items->count() }}">
                <span class="rh-l">{{ $isInvoice ? 'Счёт' : 'КП' }}{{ $quote->document_date ? ' от '.$quote->document_date->format('d.m.Y') : '' }}</span>
                <span class="rh-v tnum">{{ $quote->total_amount !== null ? $rub($quote->total_amount) : '—' }}
                    @if($quoteLinked < $quote->items->count())<small>сопоставлено {{ $quoteLinked }} из {{ $quote->items->count() }} строк</small>@endif</span>
            </div>
        @endif
        @if($req->complexity_level)
            @php
                $paths = $items->where('is_active', true)->countBy(fn ($i) => $i->match_path?->value ?? 'manual');
                $why = collect(\App\Enums\MatchPath::cases())->filter(fn ($p) => $paths[$p->value] ?? 0)->map(fn ($p) => $p->label().': '.$paths[$p->value]);
            @endphp
            <div class="rh-f" title="Баллов: {{ (int) $req->complexity_score }}. {{ $why->implode(', ') }}">
                <span class="rh-l">Сложность</span>
                <span class="rh-v">{{ $req->complexity_level->label() }}</span>
            </div>
        @endif
    </div>

    @if($linkGroups !== [])
        <div class="rh-links">
            @foreach($linkGroups as $g)
                {{-- Без wire:navigate: после перехода внутри одной страницы вкладки и диалоги перестают отвечать. --}}
                <span class="rh-lg" x-data="{ all: false }"><span class="rh-tag {{ $g['tone'] ? 'is-'.$g['tone'] : '' }}" title="{{ $g['title'] }}"><x-action-icon :name="$g['icon']" size="13" />{{ $g['label'] }}</span>
                    @foreach($g['links'] as $i => $l)<span @if($i >= 4) x-show="all" x-cloak @endif><a href="{{ route('requests.show', $l['request']) }}" title="{{ $l['title'] }}" class="{{ $l['request']->status->isTerminal() ? 'is-closed' : '' }}">{{ $l['request']->internal_code }}</a>{{ $loop->last ? '' : ', ' }}</span>@endforeach
                    @if(count($g['links']) > 4)<button type="button" class="rh-link" x-show="! all" x-on:click="all = true">ещё {{ count($g['links']) - 4 }}</button>@endif
                    @if($g['note'])<span>{{ $g['note'] }}</span>@endif
                    @if($canUnlink && $g['key'] === 'parent')<button type="button" class="rh-link" wire:click="unlinkInheritance" title="Если заявка по ошибке считается продолжением архивной"
                        wire:confirm="Отвязать эту заявку от архивной {{ $req->inheritanceParent?->internal_code }}? Связи позиций будут деактивированы (история сохранится).">отвязать</button>@endif
                </span>
            @endforeach
        </div>
    @endif

    <div class="rh-notes">@include('livewire.requests.partials.header-notices')</div>

    {{-- Окна действий: открываются событиями с кнопок выше. lazy — содержимое грузится отдельно от страницы. --}}
    @if($canReassign)<livewire:requests.reassign-dialog :request="$req" wire:key="reassign-{{ $req->id }}" lazy />@endif
    @if($canMerge)<livewire:requests.merge-dialog :request="$req" wire:key="merge-{{ $req->id }}" lazy />@endif
    @if($canSplitHere)<livewire:requests.split-dialog :request="$req" wire:key="split-{{ $req->id }}" lazy />@endif
    <livewire:requests.pause-dialog :request="$req" wire:key="pause-{{ $req->id }}" lazy />
    <livewire:requests.postpone-dialog :request="$req" wire:key="postpone-{{ $req->id }}" lazy />
    <livewire:requests.close-lost-dialog :request="$req" wire:key="close-lost-{{ $req->id }}" lazy />
    <livewire:requests.issue-invoice-dialog :request="$req" wire:key="issue-invoice-{{ $req->id }}" lazy />
    {{-- Отправка клиенту КП/счёта — НЕ lazy: диалог ловит событие open-send-client-document --}}
    <livewire:requests.send-client-document-dialog :request-id="$req->id" wire:key="send-doc-{{ $req->id }}" />
    <livewire:requests.quotes.match-request-item-dialog :request="$req" wire:key="quote-match-{{ $req->id }}" lazy />
</div>
