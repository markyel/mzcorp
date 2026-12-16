<?php

namespace App\Console\Commands;

use App\Enums\ClientNotificationType;
use App\Enums\DetectorType;
use App\Enums\InvoiceStatus;
use App\Enums\QuotationStatus;
use App\Enums\RequestStatus;
use App\Models\CatalogItem;
use App\Models\CatalogPriceChange;
use App\Models\ClarificationBatch;
use App\Models\ClientNotificationSent;
use App\Models\ClientNotificationTemplate;
use App\Models\EmailMessage;
use App\Models\Invoice;
use App\Models\OutboundQuote;
use App\Models\Quotation;
use App\Models\Request;
use App\Services\Calendar\RussianWorkingDayService;
use App\Services\Mail\ClientNotificationService;
use App\Services\Settings\SettingsService;
use App\Support\ClientText;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Cron: рассылка автоматических уведомлений клиентам по 4 cron-типам.
 *
 * OrderReceived — НЕ через cron (синхронный hook в AssignmentService).
 *
 * Threshold (через сколько слать reminder) берётся из:
 *   1. ClientNotificationTemplate.threshold_hours / warning_days (override);
 *   2. Если null — fallback на соответствующий attention deadline:
 *       - clarification_reminder → attention.awaiting_clarification_days
 *       - quote_followup_reminder → attention.quoted_first_followup_days
 *       - invoice_expiring_soon → template.warning_days (по умолчанию 3)
 *       - invoice_expired → 0 (сразу после expires_at)
 *
 * Идемпотентность — через uniq(request_id, type, scope_key) в
 * client_notifications_sent. dispatch'ам шлёт только ENABLED-типы.
 *
 * Usage:
 *   php artisan notifications:dispatch-client
 *   php artisan notifications:dispatch-client --type=clarification_reminder
 *   php artisan notifications:dispatch-client --dry-run
 */
class NotificationsDispatchClientCommand extends Command
{
    protected $signature = 'notifications:dispatch-client
        {--type= : Один конкретный тип (clarification_reminder | quote_followup_reminder | invoice_expiring_soon | invoice_expired)}
        {--dry-run : Только показать кандидатов, не отправлять}
        {--force : Отправлять даже в выходной/праздник (обычно рассылка пропускается)}';

    protected $description = 'Cron-рассылка автоматических уведомлений клиенту (4 типа).';

    public function handle(
        ClientNotificationService $notifier,
        SettingsService $settings,
        RussianWorkingDayService $cal,
    ): int {
        $onlyType = $this->option('type');
        $dryRun = (bool) $this->option('dry-run');

        // В выходные и праздники клиенту не пишем: письмо «ответьте по КП»
        // в субботу смысла не имеет — адресат его увидит только в понедельник,
        // зато счётчик тишины успевает истечь и заявка закрывается до того, как
        // человек вышел на работу (кейс M-2026-7976: ремайндер в воскресенье
        // 14:00 → авто-закрытие в понедельник 08:00 → ответ клиента в 10:50).
        // Крон ежечасный — рассылка сама возобновится в первый рабочий день.
        // --force для ручного прогона.
        if (! $this->option('force') && ! $cal->isBusinessDay(now())) {
            $this->info(sprintf(
                'Сегодня (%s) не рабочий день — клиентские рассылки пропущены. --force чтобы отправить.',
                now()->format('d.m.Y'),
            ));

            return self::SUCCESS;
        }

        $stats = [
            ClientNotificationType::ClarificationReminder->value => 0,
            ClientNotificationType::QuoteFollowupReminder->value => 0,
            ClientNotificationType::InvoiceExpiringSoon->value => 0,
            ClientNotificationType::InvoiceExpired->value => 0,
            ClientNotificationType::RevivalOffer->value => 0,
        ];

        $types = ClientNotificationType::cronTriggerCases();
        if ($onlyType) {
            $types = array_filter($types, fn ($t) => $t->value === $onlyType);
        }

        foreach ($types as $type) {
            $template = ClientNotificationTemplate::forType($type);
            if (! $template->is_enabled) {
                $this->line("· {$type->value}: disabled, skip");

                continue;
            }

            $candidates = match ($type) {
                ClientNotificationType::ClarificationReminder => $this->collectClarificationReminders($template, $settings),
                ClientNotificationType::QuoteFollowupReminder => $this->collectQuoteFollowupReminders($template, $settings),
                ClientNotificationType::InvoiceExpiringSoon => $this->collectInvoiceExpiringSoon($template),
                ClientNotificationType::InvoiceExpired => $this->collectInvoiceExpired($template),
                ClientNotificationType::RevivalOffer => $this->collectRevivalOffers($template, $settings),
                default => [],
            };

            $this->line(sprintf('· %s: %d candidate(s)', $type->value, count($candidates)));

            foreach ($candidates as $c) {
                /** @var Request $request */
                $request = $c['request'];
                $scopeKey = $c['scope_key'];
                $replyTo = $c['reply_to'];
                $extra = $c['extra'] ?? [];

                $exists = ClientNotificationSent::where('request_id', $request->id)
                    ->where('type', $type->value)
                    ->where('scope_key', $scopeKey)
                    ->exists();
                if ($exists) {
                    continue;
                }

                if ($dryRun) {
                    $this->line(sprintf(
                        '   DRY: %s scope=%s → %s',
                        $request->internal_code,
                        $scopeKey ?: '-',
                        $request->client_email ?: '?'
                    ));

                    continue;
                }

                try {
                    $ok = $notifier->dispatch(
                        request: $request,
                        type: $type,
                        scopeKey: $scopeKey,
                        replyTo: $replyTo,
                        extra: $extra,
                    );
                    if ($ok) {
                        $stats[$type->value]++;
                        $this->line(sprintf('   SENT: %s → %s', $request->internal_code, $request->client_email));
                    }
                } catch (\Throwable $e) {
                    Log::error('notifications:dispatch-client: failed', [
                        'request_id' => $request->id,
                        'type' => $type->value,
                        'error' => $e->getMessage(),
                    ]);
                    $this->error(sprintf('   ERR : %s — %s', $request->internal_code, $e->getMessage()));
                }
            }
        }

        $this->newLine();
        $this->info(sprintf('Готово. Отправлено: %s', json_encode($stats, JSON_UNESCAPED_UNICODE)));

        return self::SUCCESS;
    }

    /**
     * @return array<int, array{request: Request, scope_key: string, reply_to: EmailMessage, extra: array}>
     */
    private function collectClarificationReminders(ClientNotificationTemplate $tmpl, SettingsService $settings): array
    {
        $thresholdHours = $tmpl->threshold_hours
            ?? ((int) $settings->get('attention.awaiting_clarification_days', 2) * 24);
        $cutoff = now()->subHours($thresholdHours);

        $batches = ClarificationBatch::with(['request.emailMessage'])
            ->where('status', 'sent')
            ->whereNull('answered_at')
            ->where('sent_at', '<', $cutoff)
            ->get();

        $result = [];
        foreach ($batches as $batch) {
            $request = $batch->request;
            if (! $request || ! $request->client_email) {
                continue;
            }
            if (in_array($request->status?->value, ['paused', 'closed_won', 'closed_lost'], true)) {
                continue;
            }
            $replyTo = $this->resolveThreadAnchor($request);
            if (! $replyTo) {
                continue;
            }
            $result[] = [
                'request' => $request,
                'scope_key' => 'batch_'.$batch->id,
                'reply_to' => $replyTo,
                'extra' => [
                    'days_since_sent' => max(1, (int) $batch->sent_at->diffInDays(now())),
                    'questions_summary' => $this->buildQuestionsSummary($batch),
                ],
            ];
        }

        // Уточнение без формального пакета вопросов: «Жду клиента» ставит детектор по обычному письму менеджера с
        // вопросом или кнопка «Мяч у клиента» — так почти всегда. Без этого напоминания такие заявки закрывались после
        // одного вопроса (разбор потерь 16.12.2026: 42 из 55). Один раз на каждый вход в статус.
        $requests = Request::query()
            ->where('status', RequestStatus::AwaitingClientClarification->value)
            ->whereNotNull('client_email')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('clarification_batches')
                ->whereColumn('clarification_batches.request_id', 'requests.id')
                ->where('clarification_batches.status', 'sent')->whereNull('clarification_batches.answered_at'))
            ->get();
        foreach ($requests as $request) {
            $entered = \App\Models\RequestStateChange::query()->where('request_id', $request->id)
                ->where('to_status', RequestStatus::AwaitingClientClarification->value)->latest('id')->first();
            if ($entered === null || $entered->created_at->gt($cutoff)) {
                continue;
            }
            // Клиент писал после — значит, ответил; ждём уже мы.
            $answered = EmailMessage::query()->where('related_request_id', $request->id)->where('direction', 'inbound')
                ->where('sent_at', '>', $entered->created_at)->exists()
                || \App\Models\MessengerMessage::query()->where('request_id', $request->id)->where('direction', 'in')
                    ->where('created_at', '>', $entered->created_at)->exists();
            if ($answered) {
                continue;
            }
            // Напоминаем о нашем вопросе — без вопроса напоминать не о чем.
            $asked = \App\Services\Request\ClientContact::last($request, $entered->created_at->copy()->addMinutes(10));
            $replyTo = $this->resolveThreadAnchor($request);
            if ($asked === null || $replyTo === null) {
                continue;
            }
            $result[] = [
                'request' => $request,
                'scope_key' => 'awaiting_'.$entered->id,
                'reply_to' => $replyTo,
                'extra' => [
                    'days_since_sent' => max(1, (int) $asked['at']->diffInDays(now())),
                    'questions_summary' => ClientText::listItem(mb_substr($asked['text'], 0, 300)),
                ],
            ];
        }

        return $result;
    }

    /**
     * @return array<int, array{request: Request, scope_key: string, reply_to: EmailMessage, extra: array}>
     */
    private function collectQuoteFollowupReminders(ClientNotificationTemplate $tmpl, SettingsService $settings): array
    {
        $quotedCutoff = now()->subHours(
            $tmpl->threshold_hours
            ?? ((int) $settings->get('attention.quoted_first_followup_days', 3) * 24)
        );
        // UnderReview («На согласовании») — тот же тип напоминания (КП уже у
        // клиента, ждём решение), но со своим порогом under_review_days. Пустой
        // scope_key + uniq(request_id, type) означают: если напоминание уже
        // ушло в статусе Quoted, при переходе в UnderReview повторно НЕ шлём —
        // клиент уже нагнан, не спамим.
        $underReviewCutoff = now()->subHours(
            (int) $settings->get('attention.under_review_days', 3) * 24
        );

        // Заявки в Quoted / UnderReview (КП отправлено, решения нет) + давно,
        // каждый статус — со своим порогом тишины.
        $candidates = Request::with(['emailMessage'])
            ->where(function ($q) use ($quotedCutoff, $underReviewCutoff) {
                // «Частичное КП» — как «КП отправлено» (23.11.2026); «ответим позже» отсеивается ниже.
                $q->where(function ($x) use ($quotedCutoff) {
                    $x->whereIn('status', [RequestStatus::Quoted->value, RequestStatus::PartiallyQuoted->value])
                        ->where('updated_at', '<', $quotedCutoff);
                })->orWhere(function ($x) use ($underReviewCutoff) {
                    $x->where('status', RequestStatus::UnderReview->value)
                        ->where('updated_at', '<', $underReviewCutoff);
                });
            })
            ->get();

        $result = [];
        foreach ($candidates as $request) {
            if (! $request->client_email) {
                continue;
            }
            // «Частичное КП»: мяч у нас («ответим позже») или КП ушло до включения правила — не напоминаем.
            if ($request->status === RequestStatus::PartiallyQuoted && ! \App\Services\Quotes\QuoteCoverageService::partialFollowsQuoteTimers($request)) {
                continue;
            }

            // Реальное отправленное КП заявки (UI-Quotation ИЛИ распарсенное
            // внешнее OutboundQuote). Берём его номер/сумму/дату И его
            // исходящее письмо как якорь треда — напоминание садится в ветку
            // самого КП, клиент видит, о каком номере речь.
            $quote = $this->resolveLastSentQuote($request);

            // Страховка: не шлём напоминание, пока не можем ДОСТОВЕРНО назвать
            // КП (номер + дата отправки) — иначе письмо вида «КП — от — … N дн.
            // назад» с фейковыми днями от updated_at. Сюда попадают Quoted-
            // заявки без сматченного КП (нет system Quotation и нет
            // распарсенного OutboundQuote — парс ещё не прошёл/упал). Когда КП
            // определится (в т.ч. крон quotes:reparse-failed) — напомним
            // корректно в следующий прогон.
            if (empty($quote['number']) || empty($quote['sent_at'])) {
                continue;
            }

            // Якорь: письмо с КП, иначе fallback на последнее входящее клиента.
            $replyTo = ($quote['anchor'] ?? null) ?: $this->resolveThreadAnchor($request);
            if (! $replyTo) {
                continue;
            }

            $result[] = [
                'request' => $request,
                'scope_key' => '',
                'reply_to' => $replyTo,
                'extra' => [
                    'days_since_quoted' => max(1, (int) $quote['sent_at']->diffInDays(now())),
                    'quote_number' => (string) $quote['number'],
                    'quote_date' => $quote['date'] ?? '—',
                ],
            ];
        }

        return $result;
    }

    /**
     * Найти последнее реально отправленное клиенту КП заявки.
     *
     * Два источника (Foundation §«2 варианта КП»):
     *   1. Quotation (status=Sent) — КП сформировано в нашем UI и отправлено
     *      через mzcorp. Авторитетный номер = internal_code, сумма = total,
     *      якорь = sent_email_message_id.
     *   2. OutboundQuote (document_type=outbound_quotation_full|partial) —
     *      внешнее КП, отправленное менеджером по почте и распознанное
     *      детектором. Номер = document_number, сумма = total_amount,
     *      якорь = email_message_id.
     *
     * UI-КП, отправленное через mzcorp, может попасть в ОБА (исходящее письмо
     * парсится детектором). Поэтому при равенстве по времени приоритет у
     * Quotation (там номер авторитетный). Иначе — у того, что отправлено
     * позже.
     *
     * @return array{number: ?string, amount: ?float, date: ?string, sent_at: ?Carbon, anchor: ?EmailMessage}
     */
    private function resolveLastSentQuote(Request $request): array
    {
        $empty = ['number' => null, 'amount' => null, 'date' => null, 'sent_at' => null, 'anchor' => null, 'lines' => []];

        $quotation = Quotation::with(['sentEmailMessage', 'items:id,quotation_id,snapshot_sku,snapshot_name'])
            ->where('request_id', $request->id)
            ->where('status', QuotationStatus::Sent->value)
            ->whereNotNull('sent_at')
            ->orderByDesc('sent_at')
            ->first();

        $outbound = OutboundQuote::with(['emailMessage', 'items:id,outbound_quote_id,raw_article,raw_name'])
            ->where('request_id', $request->id)
            ->whereIn('document_type', [
                DetectorType::OutboundQuotationFull->value,
                DetectorType::OutboundQuotationPartial->value,
            ])
            ->whereIn('status', [OutboundQuote::STATUS_PARSED, OutboundQuote::STATUS_MATCHED])
            ->orderByDesc('id')
            ->first();

        $fromQuotation = $quotation ? [
            'number' => (string) $quotation->internal_code,
            'amount' => $quotation->total !== null ? (float) $quotation->total : null,
            'date' => optional($quotation->sent_at)->format('d.m.Y'),
            'sent_at' => $quotation->sent_at,
            'anchor' => $quotation->sentEmailMessage,
            // Строки КП КАК ИХ ВИДЕЛ КЛИЕНТ: M-артикул + имя из КП. Отслеживаем
            // цену строго по этим M-артикулам, без привязки к request_items/матчу.
            'lines' => $quotation->items
                ->map(fn ($i) => ['sku' => (string) $i->snapshot_sku, 'name' => (string) $i->snapshot_name])
                ->all(),
        ] : null;

        $outboundSentAt = $outbound
            ? ($outbound->emailMessage?->sent_at
                ?? ($outbound->document_date ? Carbon::parse((string) $outbound->document_date) : null))
            : null;
        $fromOutbound = $outbound ? [
            'number' => $outbound->document_number !== null && $outbound->document_number !== ''
                ? (string) $outbound->document_number
                : null,
            'amount' => $outbound->total_amount !== null ? (float) $outbound->total_amount : null,
            'date' => $outbound->document_date?->format('d.m.Y'),
            'sent_at' => $outboundSentAt,
            'anchor' => $outbound->emailMessage,
            // Строки КП из распарсенного PDF: M-артикул (raw_article) + имя (raw_name)
            // как их видел клиент. Имя каталога не используем — один M-артикул
            // может числиться в каталоге под другим названием (кейс M-2026-4755).
            'lines' => $outbound->items
                ->map(fn ($i) => ['sku' => (string) $i->raw_article, 'name' => (string) $i->raw_name])
                ->all(),
        ] : null;

        if (! $fromQuotation && ! $fromOutbound) {
            return $empty;
        }
        if ($fromQuotation && ! $fromOutbound) {
            return $fromQuotation;
        }
        if ($fromOutbound && ! $fromQuotation) {
            return $fromOutbound;
        }

        // Оба есть — берём отправленное позже; при равенстве/неизвестном
        // времени приоритет Quotation (авторитетный номер).
        $qAt = $fromQuotation['sent_at'];
        $oAt = $fromOutbound['sent_at'];
        if ($qAt && $oAt) {
            return $oAt->gt($qAt) ? $fromOutbound : $fromQuotation;
        }

        return $fromQuotation;
    }

    /**
     * @return array<int, array{request: Request, scope_key: string, reply_to: EmailMessage, extra: array}>
     */
    private function collectInvoiceExpiringSoon(ClientNotificationTemplate $tmpl): array
    {
        $warningDays = $tmpl->warning_days ?: 3;
        $windowEnd = now()->addDays($warningDays);

        $invoices = Invoice::with(['request.emailMessage', 'emailMessage'])
            ->where('status', InvoiceStatus::Pending->value)
            ->where('expires_at', '>', now())
            ->where('expires_at', '<=', $windowEnd)
            ->get();

        $result = [];
        foreach ($invoices as $inv) {
            $request = $inv->request;
            if (! $request || ! $request->client_email) {
                continue;
            }
            // Якорь — исходящее письмо самого счёта (Invoice.email_message_id),
            // чтобы напоминание село в ветку счёта; fallback на последнее
            // входящее клиента.
            $replyTo = $inv->emailMessage ?: $this->resolveThreadAnchor($request);
            if (! $replyTo) {
                continue;
            }
            $daysUntil = max(0, (int) now()->diffInDays($inv->expires_at, false));
            $result[] = [
                'request' => $request,
                'scope_key' => 'invoice_'.$inv->id,
                'reply_to' => $replyTo,
                'extra' => [
                    'invoice_number' => (string) $inv->invoice_number,
                    'invoice_amount' => $this->formatAmount($inv->amount_snapshot),
                    'invoice_expires_at' => $inv->expires_at?->format('d.m.Y'),
                    'days_until_expiry' => $daysUntil,
                ],
            ];
        }

        return $result;
    }

    /**
     * @return array<int, array{request: Request, scope_key: string, reply_to: EmailMessage, extra: array}>
     */
    private function collectInvoiceExpired(ClientNotificationTemplate $tmpl): array
    {
        $invoices = Invoice::with(['request.emailMessage', 'emailMessage'])
            ->whereIn('status', [InvoiceStatus::Pending->value, InvoiceStatus::Expired->value])
            ->where('expires_at', '<', now())
            ->get();

        $result = [];
        foreach ($invoices as $inv) {
            $request = $inv->request;
            if (! $request || ! $request->client_email) {
                continue;
            }
            // Якорь — исходящее письмо самого счёта; fallback на последнее
            // входящее клиента.
            $replyTo = $inv->emailMessage ?: $this->resolveThreadAnchor($request);
            if (! $replyTo) {
                continue;
            }
            $daysSince = max(1, (int) $inv->expires_at->diffInDays(now()));
            $result[] = [
                'request' => $request,
                'scope_key' => 'invoice_'.$inv->id,
                'reply_to' => $replyTo,
                'extra' => [
                    'invoice_number' => (string) $inv->invoice_number,
                    'invoice_amount' => $this->formatAmount($inv->amount_snapshot),
                    'invoice_expired_at' => $inv->expires_at?->format('d.m.Y'),
                    'days_since_expiry' => $daysSince,
                ],
            ];
        }

        return $result;
    }

    /**
     * «Оживляющие» письма: проигранные за период заявки с КП, по позициям
     * которых цена в каталоге упала сильнее порога уже ПОСЛЕ отправки КП.
     * Одно письмо на КП (scope_key = номер КП).
     *
     * @return array<int, array{request: Request, scope_key: string, reply_to: EmailMessage, extra: array}>
     */
    private function collectRevivalOffers(ClientNotificationTemplate $tmpl, SettingsService $settings): array
    {
        $periodDays = (int) $settings->get('notifications.revival.period_days', (int) config('services.notifications.revival.period_days', 14));
        $thresholdPct = (float) $settings->get('notifications.revival.drop_threshold_pct', (float) config('services.notifications.revival.drop_threshold_pct', 15));
        $replyKeyword = (string) $settings->get('notifications.revival.reply_keyword', (string) config('services.notifications.revival.reply_keyword', 'прислать новое КП'));

        $cutoff = now()->subDays(max(1, $periodDays));

        $requests = Request::with(['emailMessage'])
            ->where('status', RequestStatus::ClosedLost->value)
            ->whereNotNull('closed_at')
            ->where('closed_at', '>=', $cutoff)
            ->whereNotNull('client_email')
            ->get();

        $result = [];
        foreach ($requests as $request) {
            if (! $request->client_email) {
                continue;
            }

            // Реально отправленное КП + якорь треда (письмо с КП).
            $quote = $this->resolveLastSentQuote($request);
            if (($quote['number'] ?? null) === null || ($quote['anchor'] ?? null) === null) {
                continue;
            }
            // Падение цены В КАТАЛОГЕ уже ПОСЛЕ ДНЯ выставления КП: снижения в
            // САМ день КП клиент уже видел в его цене (кейс M-2026-4639: каталог
            // в тот же день «догнал» цену КП), поэтому отсекаем по концу дня КП.
            // Сравниваем каталог old_price→new_price (одна база) — цена клиента
            // со скидкой меняется пропорционально, % падения тот же; сравнивать
            // цену КП (со скидкой/НДС) с розницей НЕЛЬЗЯ. Нет sent_at → fallback
            // на закрытие заявки.
            $sentAt = $quote['sent_at'] ? Carbon::parse($quote['sent_at']) : null;
            $priceGate = $sentAt ? $sentAt->copy()->endOfDay() : $request->closed_at;

            // Отслеживаем цену строго по M-артикулам строк КП (что видел клиент),
            // имя — тоже из КП. Без привязки к request_items и без матча.
            $dropped = $this->collectPriceDrops($priceGate, $thresholdPct, $quote['lines'] ?? []);
            if ($dropped === []) {
                continue;
            }

            $result[] = [
                'request' => $request,
                'scope_key' => 'quote_'.$quote['number'], // 1 письмо на КП
                'reply_to' => $quote['anchor'],
                'extra' => [
                    'quote_number' => $quote['number'],
                    'quote_date' => $quote['date'] ?? '—',
                    'dropped_summary' => $this->buildDroppedSummary($dropped),
                    'reply_keyword' => $replyKeyword,
                ],
            ];
        }

        return $result;
    }

    /**
     * Позиции ИЗ КП (по M-артикулу строк, что видел клиент), по которым
     * каталожная цена РЕАЛЬНО снизилась сильнее $thresholdPct уже ПОСЛЕ $since.
     *
     * Источник истины — строки самого КП (Quotation/OutboundQuote), а НЕ
     * request_items и НЕ матч: отслеживаем ровно те M-артикулы, что были в
     * высланном клиенту документе. Каждый M-артикул резолвим в каталог по sku,
     * имя берём из КП. Сравниваем каталог old_price→new_price (одна база): цена
     * клиента со скидкой меняется пропорционально, поэтому % падения каталога =
     * % падения для клиента. Берём по одному (самому свежему) изменению на sku.
     *
     * @param  array<int, array{sku: string, name: string}>  $quoteLines  строки КП как их видел клиент
     * @return array<int, array{name: string, sku: ?string, old: float, new: float, pct: float}>
     */
    private function collectPriceDrops(mixed $since, float $thresholdPct, array $quoteLines): array
    {
        // M-артикул → имя строки в КП (что видел клиент). Нормализуем sku.
        $nameBySku = [];
        foreach ($quoteLines as $line) {
            $sku = mb_strtoupper(trim((string) ($line['sku'] ?? '')));
            if ($sku === '') {
                continue; // строка без артикула — каталожную цену не отследить
            }
            if (! isset($nameBySku[$sku])) {
                $nameBySku[$sku] = trim((string) ($line['name'] ?? ''));
            }
        }
        if ($nameBySku === []) {
            return [];
        }

        // Резолвим M-артикулы в каталог по sku (CatalogPriceChange ведётся по
        // catalog_item_id). Артикул, которого нет в каталоге, отслеживать нельзя.
        $skuToCatId = CatalogItem::query()
            ->whereIn('sku', array_keys($nameBySku))
            ->pluck('id', 'sku')
            ->all();
        if ($skuToCatId === []) {
            return [];
        }
        $catIdToSku = [];
        foreach ($skuToCatId as $sku => $cid) {
            $catIdToSku[(int) $cid] = (string) $sku;
        }

        $changes = CatalogPriceChange::query()
            ->whereIn('catalog_item_id', array_keys($catIdToSku))
            ->whereNotNull('old_price')
            ->whereNotNull('new_price')
            ->whereColumn('new_price', '<', 'old_price')
            ->when($since, fn ($q) => $q->where('changed_at', '>=', $since))
            ->orderByDesc('id')
            ->get();

        $byItem = [];
        foreach ($changes as $ch) {
            $cid = (int) $ch->catalog_item_id;
            if (isset($byItem[$cid])) {
                continue; // уже взяли самое свежее изменение (orderByDesc id)
            }
            $old = (float) $ch->old_price;
            $new = (float) $ch->new_price;
            if ($old <= 0) {
                continue;
            }
            $pct = round(($old - $new) / $old * 100, 1);
            if ($pct < $thresholdPct) {
                continue;
            }
            $sku = $catIdToSku[$cid] ?? null;
            $quoteName = $sku !== null ? trim((string) ($nameBySku[$sku] ?? '')) : '';
            $byItem[$cid] = [
                'name' => $quoteName !== '' ? $quoteName : ($sku ?? '—'),
                'sku' => $sku,
                'old' => $old,
                'new' => $new,
                'pct' => $pct,
            ];
        }

        $rows = array_values($byItem);
        usort($rows, fn ($a, $b) => $b['pct'] <=> $a['pct']);

        return $rows;
    }

    /**
     * @param  array<int, array{name: string, sku: ?string, old: float, new: float, pct: float}>  $dropped
     */
    private function buildDroppedSummary(array $dropped): string
    {
        $lines = [];
        foreach (array_slice($dropped, 0, 5) as $d) {
            // Показываем только % снижения: он одинаков для каталога и для цены
            // клиента (скидка — множитель, в проценте сокращается). Абсолюты не
            // показываем — каталожная розница ≠ цене из КП клиента (со скидкой).
            // Пункт Markdown-списка (строки через «· » в HTML сливались в
            // один абзац), процент по-русски — «12,5%».
            $lines[] = ClientText::listItem(
                mb_substr((string) $d['name'], 0, 80).' — дешевле на '.ClientText::percent((float) $d['pct'])
            );
        }
        if (count($dropped) > 5) {
            $lines[] = ClientText::listItem('…и другие позиции');
        }

        return implode("\n", $lines);
    }

    /**
     * Найти последнее inbound-письмо клиента в треде заявки — нам нужен
     * In-Reply-To anchor. Если такого нет (странно) — берём origin.
     */
    private function resolveThreadAnchor(Request $request): ?EmailMessage
    {
        $lastInbound = EmailMessage::query()
            ->where('related_request_id', $request->id)
            ->where('direction', 'inbound')
            ->whereRaw("(detected_artifacts->>'cross_mailbox_copy_of') IS NULL")
            ->orderByDesc('id')
            ->first();

        return $lastInbound ?? $request->emailMessage;
    }

    private function buildQuestionsSummary(ClarificationBatch $batch): string
    {
        $questions = $batch->questions()->limit(5)->get();
        if ($questions->isEmpty()) {
            return $batch->general_question ?: '—';
        }
        $lines = [];
        if ($batch->general_question) {
            $lines[] = ClientText::listItem(trim($batch->general_question));
        }
        foreach ($questions as $q) {
            $lines[] = ClientText::listItem(mb_substr(trim((string) $q->question), 0, 150));
        }

        return implode("\n", $lines);
    }

    private function formatAmount(mixed $amount): string
    {
        if ($amount === null) {
            return '—';
        }

        return number_format((float) $amount, 2, ',', ' ').' ₽';
    }
}
