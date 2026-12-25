<div wire:poll.30s class="relative" x-data="{ open: @entangle('open') }" @click.outside="$wire.close()">
    @php $count = $this->unreadCount; @endphp
    <button type="button" wire:click="toggle"
            class="relative inline-flex items-center justify-center w-8 h-8 rounded-md text-fg-2 hover:text-fg-1 hover:bg-[var(--bg-surface-2)]"
            title="Уведомления ({{ $count }})">
        <span class="text-[16px]">🔔</span>
        @if($count > 0)
            <span class="absolute -top-0.5 -right-0.5 min-w-[16px] h-[16px] px-1 rounded-full bg-[var(--red-600)] text-white text-[10px] font-bold leading-[16px] text-center">
                {{ $count > 99 ? '99+' : $count }}
            </span>
        @endif
    </button>

    @if($open)
        @php $items = $this->recent; @endphp
        <div class="absolute right-0 top-full mt-1 z-50 w-[360px] max-h-[480px] overflow-auto bg-surface border border-border rounded-md shadow-lg text-[12.5px]"
             wire:click.stop>
            <div class="px-3 py-2 border-b border-border-subtle flex items-center gap-2">
                <span class="font-semibold text-fg-1">Уведомления</span>
                <span class="text-fg-3 text-[11.5px]">непрочитанных: {{ $count }}</span>
                <span class="flex-1"></span>
                @if($count > 0)
                    <button type="button" wire:click="markAllRead" class="text-[11.5px] text-sky-700 hover:underline">Прочитать всё</button>
                @endif
            </div>

            @if($items->isEmpty())
                <div class="p-6 text-center text-fg-3">Пока тут пусто.</div>
            @else
                <ul>
                    @foreach($items as $n)
                        @php
                            $data = $n->data;
                            $isUnread = $n->read_at === null;
                            $kind = $data['kind'] ?? 'unknown';
                            $icon = match($kind) {
                                'request_assigned' => '📥',
                                'delegated_activity' => '🤝',
                                'organization_link_pending' => '🔗',
                                'attention_overdue' => '⚡',
                                'openai_circuit_opened' => '⛔',
                                'routerai_low_balance' => '💳',
                                'catalog_sync_failed' => '📦',
                                'queue_stalled' => '⏳',
                                'support_reply' => '✉',
                                'outgoing_send_failed' => '⚠',
                                'bot_message' => '💬',
                                'plan_step_wrong' => '⚑',
                                'quoteparts_reply' => '📨',
                                'quoteparts_question' => '❓',
                                'quoteparts_ready' => '✅',
                                'quoteparts_photos' => '📷',
                                'quoteparts_conversation' => '🗂',
                                'quoteparts_price_list' => '📋',
                                'quoteparts_letter' => '📭',
                                default => '🔔',
                            };
                            $title = match($kind) {
                                'request_assigned' => 'Новая заявка ' . ($data['internal_code'] ?? ''),
                                'delegated_activity' => 'Делегированная ' . ($data['internal_code'] ?? '') . ' · новое сообщение',
                                'attention_overdue' => 'Просрочено: ' . ($data['internal_code'] ?? ''),
                                'organization_link_pending' => 'Проверьте реквизиты в ' . ($data['document_in'] ?? 'КП') . ' ' . ($data['internal_code'] ?? ''),
                                'openai_circuit_opened' => 'OpenAI недоступен — категоризатор на паузе',
                                'routerai_low_balance' => 'Пора пополнить RouterAI',
                                'catalog_sync_failed' => 'Каталог из 1С не обновляется',
                                'queue_stalled' => 'Очередь задач встала — письма не разбираются',
                                'support_reply' => 'Ответ по обращению #' . ($data['ticket_id'] ?? ''),
                                'outgoing_send_failed' => 'Письмо не отправлено' . (! empty($data['internal_code']) ? ' · ' . $data['internal_code'] : ''),
                                'bot_message' => 'Клиент написал в ' . ($data['channel'] ?? 'бот') . ' · ' . ($data['internal_code'] ?? ''),
                                'plan_step_wrong' => 'Шаг плана неверный · ' . ($data['internal_code'] ?? ''),
                                'quoteparts_reply' => 'Поставщик ответил · ' . ($data['tag'] ?? 'QuoteParts') . (! empty($data['internal_code']) ? ' · ' . $data['internal_code'] : ''),
                                'quoteparts_question' => 'Поставщик спрашивает · ' . ($data['tag'] ?? 'QuoteParts') . (! empty($data['internal_code']) ? ' · ' . $data['internal_code'] : ''),
                                'quoteparts_ready' => 'Цены собраны, можно выбирать · ' . ($data['tag'] ?? 'QuoteParts') . (! empty($data['internal_code']) ? ' · ' . $data['internal_code'] : ''),
                                'quoteparts_photos' => 'Поставщик добавил фото · ' . ($data['tag'] ?? 'QuoteParts') . (! empty($data['internal_code']) ? ' · ' . $data['internal_code'] : ''),
                                'quoteparts_price_list' => 'Прайс поставщика' . (! empty($data['supplier']) ? ' · ' . $data['supplier'] : ''),
                                'quoteparts_letter' => 'Письмо поставщика без запроса' . (! empty($data['from']) ? ' · ' . $data['from'] : ''),
                                'quoteparts_conversation' => ($data['topic'] ?? '') === 'support' ? 'Письмо в поддержку QuoteParts: ' . ($data['subject'] ?? '') : (($data['started_by'] ?? '') === 'supplier' ? 'Поставщик написал: ' . ($data['subject'] ?? '') : 'Ответ в обращении: ' . ($data['subject'] ?? '')),
                                default => 'Уведомление',
                            };
                            $subtitle = match($kind) {
                                'request_assigned' => ($data['client_name'] ?? '') . ' · ' . ($data['subject'] ?? ''),
                                'delegated_activity' => ($data['client_name'] ?? '') . ' · ' . ($data['subject'] ?? ''),
                                'attention_overdue' => ($data['status_label'] ?? '') . ' · ' . ($data['attention_reason'] ?? ''),
                                'organization_link_pending' => ($data['organization_name'] ?? '') . ' → ' . ($data['email'] ?? '') . ' · привязка не создана',
                                'openai_circuit_opened' => 'Подряд ошибок: ' . ($data['fail_count'] ?? 0) . ' · пауза ' . ($data['cooldown_minutes'] ?? 15) . ' мин',
                                'routerai_low_balance' => 'Остаток ' . number_format((float) ($data['credits'] ?? 0), 0, ',', ' ') . ' ₽ · порог ' . number_format((float) ($data['threshold'] ?? 0), 0, ',', ' ') . ' ₽',
                                'catalog_sync_failed' => 'Последняя загрузка ' . (! empty($data['last_import_at']) ? \Illuminate\Support\Carbon::parse($data['last_import_at'])->timezone('Europe/Moscow')->format('d.m H:i') : '—') . ' · ' . ($data['error'] ?? '') . ' · попыток подряд: ' . ($data['failed_runs'] ?? 0),
                                'queue_stalled' => collect($data['stalled'] ?? [])->map(fn ($m, $q) => $q . ': ' . ($m['count'] ?? 0) . ' задач, ждут ' . ($m['oldest_minutes'] ?? 0) . ' мин')->implode(' · '),
                                'support_reply' => ($data['subject'] ?? '') . ' · ' . \Illuminate\Support\Str::limit($data['reply_preview'] ?? '', 60),
                                'outgoing_send_failed' => ($data['recipient'] ?? '') . ' · ' . ($data['subject'] ?? '') . ' · осталось черновиком',
                                'bot_message' => ($data['client_name'] ?? '') . ' · ' . ($data['preview'] ?? ''),
                                'plan_step_wrong' => ($data['manager'] ?? '') . ': ' . ($data['reason'] ?? '') . ' — «' . ($data['step'] ?? '') . '»',
                                'quoteparts_price_list' => 'цен записано: ' . ($data['offers'] ?? 0) . ' · на проверку: ' . ($data['check'] ?? 0) . ' · не найдено: ' . ($data['none'] ?? 0),
                                'quoteparts_ready' => ! empty($data['request_id']) ? 'выберите предложение во вкладке «Поставщики»' : 'выберите предложение в «Актуализации цен»',
                                'quoteparts_letter' => ($data['subject'] ?? '') . ' · привяжите к запросу в QuoteParts → «Письма без запроса»',
                                'quoteparts_reply', 'quoteparts_question', 'quoteparts_photos', 'quoteparts_conversation' => ($data['supplier'] ?? 'поставщик') . (! empty($data['preview']) ? ' · ' . $data['preview'] : ''),
                                default => '',
                            };
                            $reqId = $data['request_id'] ?? null;
                            $href = match($kind) {
                                'openai_circuit_opened' => 'https://platform.openai.com/account/billing',
                                'routerai_low_balance' => 'https://routerai.ru',
                                'catalog_sync_failed' => '#',
                                'queue_stalled' => '#',
                                'support_reply' => $data['ticket_id'] ?? null ? route('support.show', $data['ticket_id']) : '#',
                                'outgoing_send_failed' => $reqId
                                    ? route('requests.show', $reqId)
                                    : route('mail.inbox', ['mbox' => $data['mailbox_id'] ?? null, 'folder' => 'drafts', 'open' => $data['draft_id'] ?? null]),
                                // Ответ / вопрос поставщика через QuoteParts — туда, откуда запрос отправлен: из заявки — её вкладка
                                // «Поставщики», из «Снабжения» — «Актуализация цен» / «Вопросы поставщиков» по номеру запроса.
                                'quoteparts_reply', 'quoteparts_ready', 'quoteparts_photos' => \App\Models\QuotePartsRfq::authorUrl($data['request_id'] ?? null, $data['tag'] ?? null, 'offers'),
                                'quoteparts_question' => \App\Models\QuotePartsRfq::authorUrl($data['request_id'] ?? null, $data['tag'] ?? null, 'question'),
                                'quoteparts_price_list' => route('quoteparts.index', ['tab' => 'pricelists', 'pl' => $data['price_list_id'] ?? null]),
                                'quoteparts_letter' => route('quoteparts.index', ['tab' => 'letters']),
                                'quoteparts_conversation' => ($data['topic'] ?? '') === 'support' ? route('quoteparts.index', ['tab' => 'support']) : (! empty($data['supplier_id']) ? route('suppliers.registry-edit', $data['supplier_id']) : route('procurement.index')),
                                'organization_link_pending' => isset($data['link_request_id']) ? route('clients.link-requests.show', $data['link_request_id']) : '#',
                                default => $reqId ? route('requests.show', $reqId) : '#',
                            };
                        @endphp
                        <li wire:key="notif-{{ $n->id }}" class="border-b border-border-subtle last:border-b-0 {{ $isUnread ? 'bg-[var(--sky-50)]' : '' }}">
                            <a href="{{ $href }}"
                               @if(str_starts_with($href, 'http')) target="_blank" rel="noopener" @endif
                               wire:click="markRead('{{ $n->id }}')"
                               class="block px-3 py-2 hover:bg-surface-2">
                                <div class="flex items-start gap-2">
                                    <span class="text-[16px] leading-none mt-0.5 shrink-0">{{ $icon }}</span>
                                    <div class="flex-1 min-w-0">
                                        <div class="text-fg-1 font-medium truncate">{{ $title }}</div>
                                        @if($subtitle !== ' · ')
                                            <div class="text-fg-3 text-[11.5px] truncate">{{ $subtitle }}</div>
                                        @endif
                                        <div class="text-fg-4 text-[10.5px] mt-0.5">{{ $n->created_at->diffForHumans() }}</div>
                                    </div>
                                    @if($isUnread)
                                        <span class="w-2 h-2 rounded-full bg-[var(--sky-600)] mt-1.5 shrink-0"></span>
                                    @endif
                                </div>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif
</div>
