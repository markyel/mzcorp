<?php

namespace App\Jobs\Quotes;

use App\Enums\AiDecisionStatus;
use App\Enums\DetectorType;
use App\Models\AiDecision;
use App\Models\EmailAttachment;
use App\Models\EmailMessage;
use App\Models\OutboundQuote;
use App\Models\OutboundQuoteItem;
use App\Models\Request;
use App\Services\DocumentDetector\AiDecisionService;
use App\Services\Quotes\OutboundQuoteCatalogEnricher;
use App\Services\Quotes\OutboundQuoteItemMatcher;
use App\Services\Quotes\OutboundQuoteParsingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Парсер одного исходящего вложения (PDF/XLSX/DOCX), которое DocumentDetector
 * пометил как `outbound_quotation_full` или `outbound_invoice`.
 *
 * Pipeline:
 *   1. firstOrCreate OutboundQuote (status=parsing) — idempotency по attachment_id
 *   2. OutboundQuoteParsingService::extractContent → text + images
 *   3. parseWithGPT → document + items
 *   4. Запись items в outbound_quote_items (truncate если $force)
 *   5. OutboundQuoteItemMatcher::match → matched_* поля
 *   6. OutboundQuoteCatalogEnricher::enrich → auto-link request_items.catalog_item_id
 *
 * Сбой на любом шаге → status=failed + parse_error в OutboundQuote.
 *
 * Диспатчится из:
 *   - MailRouter после OutboundDocumentDetector/Classifier нашёл quotation/invoice
 *   - CLI quotes:parse-outbound для backfill
 *
 * Idempotent: ShouldBeUnique key = ('quote-parse:<attachment_id>'), 30 минут.
 * Force-режим: повторный run с $force=true перезаписывает items (truncate +
 * recreate) и пересчитывает matcher.
 */
class ParseOutboundQuoteJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 300; // PDF Vision-вызов может занять до ~90s

    public function __construct(
        public readonly int $emailAttachmentId,
        // Не readonly: файл без говорящего имени, унаследовавший тип письма «КП», оказывается счётом (promoteToInvoice).
        public string $documentType,
        public readonly bool $force = false,
    ) {
    }

    public function uniqueId(): string
    {
        return 'quote-parse:'.$this->emailAttachmentId.($this->force ? ':force' : '');
    }

    public function uniqueFor(): int
    {
        return 30 * 60;
    }

    public function handle(
        OutboundQuoteParsingService $parser,
        OutboundQuoteItemMatcher $matcher,
        OutboundQuoteCatalogEnricher $enricher,
    ): void {
        $attachment = EmailAttachment::with('emailMessage')->find($this->emailAttachmentId);
        if (! $attachment) {
            Log::info('ParseOutboundQuoteJob: attachment not found', ['id' => $this->emailAttachmentId]);

            return;
        }

        $message = $attachment->emailMessage;
        if (! $message instanceof EmailMessage || $message->related_request_id === null) {
            Log::info('ParseOutboundQuoteJob: no linked request, skip', [
                'attachment_id' => $attachment->id,
                'email_message_id' => $message?->id,
            ]);

            return;
        }

        $request = Request::find($message->related_request_id);
        if (! $request) {
            Log::info('ParseOutboundQuoteJob: request not found', [
                'request_id' => $message->related_request_id,
            ]);

            return;
        }

        // Guard 1: расширение файла поддерживается.
        $ext = strtolower((string) pathinfo((string) $attachment->filename, PATHINFO_EXTENSION));
        $parseable = (array) config('services.quotes.parseable_extensions', ['pdf', 'xlsx', 'xls', 'docx']);
        if (! in_array($ext, $parseable, true)) {
            Log::info('ParseOutboundQuoteJob: extension not parseable', [
                'attachment_id' => $attachment->id,
                'ext' => $ext,
            ]);

            return;
        }

        // Guard 2: размер файла.
        $maxBytes = (int) config('services.quotes.max_attachment_bytes', 15 * 1024 * 1024);
        if ($attachment->size_bytes > $maxBytes) {
            Log::warning('ParseOutboundQuoteJob: attachment too large', [
                'attachment_id' => $attachment->id,
                'size_bytes' => $attachment->size_bytes,
                'max_bytes' => $maxBytes,
            ]);

            return;
        }

        // Guard 3: файл физически существует.
        $disk = $attachment->disk ?: 'local';
        if (! Storage::disk($disk)->exists($attachment->file_path)) {
            Log::warning('ParseOutboundQuoteJob: file missing on storage', [
                'attachment_id' => $attachment->id,
                'disk' => $disk,
                'file_path' => $attachment->file_path,
            ]);

            return;
        }

        // Idempotency: уже распарсено и НЕ force?
        $existing = OutboundQuote::where('email_attachment_id', $attachment->id)->first();
        if ($existing && in_array($existing->status, [OutboundQuote::STATUS_PARSED, OutboundQuote::STATUS_MATCHED], true) && ! $this->force) {
            Log::info('ParseOutboundQuoteJob: already parsed, skip (use --reset to force)', [
                'attachment_id' => $attachment->id,
                'quote_id' => $existing->id,
            ]);

            return;
        }

        $quote = $existing ?? new OutboundQuote([
            'request_id' => $request->id,
            'email_message_id' => $message->id,
            'email_attachment_id' => $attachment->id,
            'source' => OutboundQuote::SOURCE_ATTACHMENT,
            'document_type' => $this->documentType,
            'currency' => 'RUB',
        ]);
        $quote->status = OutboundQuote::STATUS_PARSING;
        $quote->parse_error = null;
        $quote->save();

        try {
            $this->parseAndApply($attachment, $message, $request, $quote, $ext, $disk, $parser, $matcher, $enricher);
        } finally {
            // Разбор завершён (любой исход). Решения, которые парсер подтвердил,
            // уже не suggested; остальные — показать менеджеру (снимаем
            // «ждём разбор», см. AiDecision::PAYLOAD_AWAITING_PARSE_UNTIL).
            try {
                app(AiDecisionService::class)->markDocumentParseFinished($message);
            } catch (\Throwable $e) {
                Log::warning('ParseOutboundQuoteJob: markDocumentParseFinished failed (non-fatal)', [
                    'email_message_id' => $message->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function parseAndApply(
        EmailAttachment $attachment,
        EmailMessage $message,
        Request $request,
        OutboundQuote $quote,
        string $ext,
        string $disk,
        OutboundQuoteParsingService $parser,
        OutboundQuoteItemMatcher $matcher,
        OutboundQuoteCatalogEnricher $enricher,
    ): void {
        try {
            $absolutePath = Storage::disk($disk)->path($attachment->file_path);
            $content = $parser->extractContent($absolutePath, $ext, isAbsolute: true);

            $parsed = $parser->parseWithGPT(
                $content['text'] ?? null,
                $content['images'] ?? [],
                $request,
                $this->extractEmailBody($message),
            );

            $document = $parsed['document'] ?? [];
            $items = $parsed['items'] ?? [];
            $promoted = $this->promoteToInvoice($attachment, $quote, $document, $items);

            DB::transaction(function () use ($quote, $document, $items) {
                $quote->document_number = isset($document['number']) ? mb_substr((string) $document['number'], 0, 128) : null;
                $quote->document_date = ! empty($document['date']) ? (string) $document['date'] : null;
                // Срок действия / резерва — только явная календарная дата YYYY-MM-DD.
                // Парсер мог вернуть мусор/период текстом — отсекаем по формату,
                // чтобы date-cast не упал при save().
                $validUntil = isset($document['valid_until']) ? trim((string) $document['valid_until']) : '';
                $quote->valid_until = preg_match('/^\d{4}-\d{2}-\d{2}$/', $validUntil) === 1
                    ? $validUntil
                    : null;
                $quote->currency = (string) ($document['currency'] ?? $quote->currency ?? 'RUB');
                $quote->subtotal = isset($document['subtotal']) && is_numeric($document['subtotal'])
                    ? (string) $document['subtotal'] : null;
                $quote->vat_amount = isset($document['vat_amount']) && is_numeric($document['vat_amount'])
                    ? (string) $document['vat_amount'] : null;
                $quote->total_amount = isset($document['total_amount']) && is_numeric($document['total_amount'])
                    ? (string) $document['total_amount'] : null;
                $quote->vat_rate = isset($document['vat_rate']) && is_numeric($document['vat_rate'])
                    ? (string) $document['vat_rate'] : null;
                $quote->prices_include_vat = isset($document['prices_include_vat'])
                    ? (bool) $document['prices_include_vat'] : null;

                $quote->status = OutboundQuote::STATUS_PARSED;
                $quote->parsed_at = now();
                $quote->save();

                // Сбрасываем старые items (force-режим или просто грязный previous run).
                OutboundQuoteItem::where('outbound_quote_id', $quote->id)->delete();

                $position = 0;
                foreach ($items as $raw) {
                    if (! is_array($raw)) {
                        continue;
                    }
                    $position++;

                    OutboundQuoteItem::create([
                        'outbound_quote_id' => $quote->id,
                        'position' => $position,
                        'raw_name' => mb_substr((string) ($raw['name'] ?? ''), 0, 1000),
                        'raw_article' => isset($raw['article']) && $raw['article'] !== ''
                            ? mb_substr((string) $raw['article'], 0, 128) : null,
                        'raw_brand' => isset($raw['brand']) && $raw['brand'] !== ''
                            ? mb_substr((string) $raw['brand'], 0, 128) : null,
                        'quantity' => isset($raw['quantity']) && is_numeric($raw['quantity'])
                            ? (string) $raw['quantity'] : null,
                        'unit_measure' => isset($raw['unit_measure']) && $raw['unit_measure'] !== ''
                            ? mb_substr((string) $raw['unit_measure'], 0, 32) : null,
                        'unit_quantity' => isset($raw['unit_quantity']) && is_numeric($raw['unit_quantity'])
                            ? (string) $raw['unit_quantity'] : null,
                        'unit_price' => isset($raw['unit_price']) && is_numeric($raw['unit_price'])
                            ? (string) $raw['unit_price'] : null,
                        'base_unit_price' => isset($raw['base_unit_price']) && is_numeric($raw['base_unit_price'])
                            ? (string) $raw['base_unit_price'] : null,
                        'discount_percent' => isset($raw['discount_percent']) && is_numeric($raw['discount_percent'])
                            ? (string) $raw['discount_percent'] : null,
                        'line_price' => isset($raw['price']) && is_numeric($raw['price'])
                            ? (string) $raw['price'] : null,
                        'line_total' => isset($raw['total']) && is_numeric($raw['total'])
                            ? (string) $raw['total'] : null,
                        'delivery_days' => isset($raw['delivery_days']) && is_numeric($raw['delivery_days'])
                            ? (int) $raw['delivery_days'] : null,
                        'is_analog' => (bool) ($raw['is_analog'] ?? false),
                        'notes' => isset($raw['notes']) && $raw['notes'] !== ''
                            ? mb_substr((string) $raw['notes'], 0, 1000) : null,
                        'payload' => [
                            'qty_available' => $raw['qty_available'] ?? null,
                            'vat_applied' => $raw['vat_applied'] ?? null,
                        ],
                    ]);
                }
            });

            // КП с номером 1С другой заявки этого клиента, отправленный в чужой тред, —
            // дальше (матчинг, каталог, статус «КП отправлено») работаем с его заявкой.
            $request = $this->rerouteToDocumentOwner($request, $message, $quote);

            // Cтоп: items нет — нечего матчить.
            $quote->refresh();
            if ($quote->items()->count() === 0) {
                Log::warning('ParseOutboundQuoteJob: parser returned 0 items', [
                    'quote_id' => $quote->id,
                ]);

                return;
            }

            // Сохраняем raw LLM-ответ для диагностики (после транзакции, чтобы не раздувать её).
            $quote->ai_raw_response = $parsed['raw'] ?? null;
            $quote->save();

            $matchStats = $matcher->match($quote);
            $quote->refresh();
            $quote->status = OutboundQuote::STATUS_MATCHED;
            $quote->matched_at = now();
            $payloadPatch = ['match_stats' => $matchStats];
            // Validation warnings от парсера (см. validateLineTotals): row arithmetic
            // mismatch и Σ items.total vs document.total_amount mismatch. Сохраняем
            // в payload для UI badge в табе «КП».
            //
            // КРИТИЧНО: при force-reparse'е (когда autoFixRowArithmetic починил
            // прежние warnings) старые ключи в payload должны быть СБРОШЕНЫ, иначе
            // в UI висит stale «расхождение 5608.30» поверх свежей правильной таблицы.
            // Поэтому всегда пишем `null`, а не «skip key when empty».
            $parserWarnings = data_get($document, '_warnings');
            $payloadPatch['warnings'] = is_array($parserWarnings) && ! empty($parserWarnings)
                ? $parserWarnings
                : null;
            // Явный сигнал «распарсены не все позиции» (Σ строк ≪ итога). Не
            // роняем разбор (status остаётся matched, чтобы downstream работал),
            // но логируем ERROR и помечаем needs_review — чтобы КП не уходил в
            // ревайвл/экспорт молча как полный. UI уже бейджит warnings.
            $missingRows = collect(is_array($parserWarnings) ? $parserWarnings : [])
                ->firstWhere('type', 'likely_missing_rows');
            if ($missingRows !== null) {
                $payloadPatch['needs_review'] = [
                    'reason' => 'likely_missing_rows',
                    'diff_pct' => $missingRows['diff_pct'] ?? null,
                    'flagged_at' => now()->toIso8601String(),
                ];
                Log::error('ParseOutboundQuoteJob: likely incomplete parse (missing rows)', [
                    'quote_id' => $quote->id,
                    'request_id' => $request->id,
                    'document_number' => $quote->document_number,
                    'items_count' => $quote->items()->count(),
                    'sum_got' => $missingRows['got'] ?? null,
                    'total_expected' => $missingRows['expected'] ?? null,
                    'diff_pct' => $missingRows['diff_pct'] ?? null,
                ]);
            } else {
                // Сброс stale-флага при успешном переразборе.
                $payloadPatch['needs_review'] = null;
            }
            // Retry telemetry: если парсер делал второй проход с feedback'ом
            // (см. parseWithGPT::buildRetryFeedbackPrompt), сохраняем delta'ы
            // обеих попыток и какая выбрана — для аудита качества Vision'а.
            $attempts = data_get($document, '_attempts');
            $payloadPatch['attempts'] = is_array($attempts) && ! empty($attempts)
                ? $attempts
                : null;
            $quote->payload = array_merge(
                is_array($quote->payload) ? $quote->payload : [],
                $payloadPatch
            );
            $quote->save();

            $enrichStats = $enricher->enrich($quote);

            // Наш счёт с одним из вариантов позиции — его клиент и выбрал (RequestItemVariantService, 07.12.2026).
            try {
                app(\App\Services\Request\RequestItemVariantService::class)->applyInvoice($quote);
            } catch (\Throwable $e) {
                Log::warning('ParseOutboundQuoteJob: variant choice from invoice failed (non-fatal)', ['quote_id' => $quote->id, 'error' => $e->getMessage()]);
            }

            // КП разобрано и сопоставлено — покрывает ли оно (со всеми прежними) все позиции: «Частичное КП» или
            // «КП отправлено» (QuoteCoverageService, 18.11.2026). Строки бывают готовы позже перехода в «КП отправлено».
            // document_type — enum (cast): со строкой сравнение всегда ложно, пересчёт не запускался (до 07.12.2026).
            if ($quote->document_type === DetectorType::OutboundQuotationFull) {
                try {
                    app(\App\Services\Quotes\QuoteCoverageService::class)->sync($request, 'quote_parsed');
                } catch (\Throwable $e) {
                    Log::warning('ParseOutboundQuoteJob: quote coverage sync failed (non-fatal)', ['quote_id' => $quote->id, 'error' => $e->getMessage()]);
                }
            }

            // Покупатель «закупка + наценка» (Liftway): цена в КП/счёте выше
            // режимной — письмо менеджеру. Позиции уже сопоставлены с каталогом.
            try {
                app(\App\Services\Quotes\CostPlusPriceGuard::class)->check($quote->fresh(), $request);
            } catch (\Throwable $e) {
                Log::warning('ParseOutboundQuoteJob: cost-plus price guard failed (non-fatal)', [
                    'quote_id' => $quote->id,
                    'request_id' => $request->id,
                    'error' => $e->getMessage(),
                ]);
            }

            // Если это счёт — создаём parallel Invoice-запись, чтобы документ
            // попал на таб «Счета» и в /dashboard/invoices с возможностью
            // отметить оплаченным. Идемпотентно. Non-fatal: парсинг уже
            // успешно завершён, инвойс — отдельная сущность.
            if ($this->documentType === \App\Enums\DetectorType::OutboundInvoice->value) {
                $invoice = null;
                try {
                    $invoice = app(\App\Services\Invoices\InvoiceService::class)
                        ->autoIssueFromOutboundQuote($quote->fresh());
                } catch (\Throwable $e) {
                    Log::warning('ParseOutboundQuoteJob: auto-issue invoice failed (non-fatal)', [
                        'quote_id' => $quote->id,
                        'request_id' => $request->id,
                        'error' => $e->getMessage(),
                    ]);
                }

                // Статус «Счёт отправлен» — только по распознанному счёту
                // (DetectorType::requiresDocumentEvidence). Invoice создан →
                // есть номер, позиции, сумма → применяем отложенный AiDecision.
                // Нет Invoice (не счёт / без номера / договор) — suggestion
                // остаётся менеджеру на плашке.
                if ($invoice !== null && $promoted) {
                    app(AiDecisionService::class)->recordSuggestion(DetectorType::OutboundInvoice, $request, $message, 0.95, [
                        'signals' => ['document_parsed_as_invoice'],
                        'promoted_from' => DetectorType::OutboundQuotationFull->value,
                        'attachment' => $attachment->filename,
                    ]);
                }
                if ($invoice !== null) {
                    $this->applyDecisionAfterDocumentEvidence($request, $message, DetectorType::OutboundInvoice, [
                        'invoice_id' => $invoice->id,
                        'invoice_number' => $invoice->invoice_number,
                        'amount' => $invoice->amount_snapshot,
                        'outbound_quote_id' => $quote->id,
                        'items_count' => $quote->items()->count(),
                    ]);
                } else {
                    Log::info('ParseOutboundQuoteJob: no invoice recognized — Invoiced status not applied', [
                        'quote_id' => $quote->id,
                        'request_id' => $request->id,
                        'document_number' => $quote->document_number,
                        'total_amount' => $quote->total_amount,
                    ]);
                }

                // Заявка без позиций (как правило — созданная из счёта в триаже
                // «Непривязанные», InvoiceToRequestService): посеять позиции из
                // распарсенного счёта, чтобы карточка не была пустой. Гард «нет
                // активных позиций» → обычные заявки (КП→счёт) не трогаются.
                try {
                    $this->seedRequestItemsFromInvoiceIfEmpty($request, $quote->fresh());
                } catch (\Throwable $e) {
                    Log::warning('ParseOutboundQuoteJob: seed request_items failed (non-fatal)', [
                        'quote_id' => $quote->id,
                        'request_id' => $request->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Клиент прислал НАШЕ КП обратно («обновите/дошлите») → у заявки может
            // не остаться каталожных позиций (наш КП-PDF и инлайн-спеки в разбор не
            // идут). Засеваем позиции из матченных строк этого КП (M-коды). Гард
            // внутри: только если у заявки нет каталожно-сматченных позиций → обычные
            // заявки (КП сделан ИЗ них) не трогаются. Non-fatal.
            if ($this->documentType === DetectorType::OutboundQuotationFull->value) {
                try {
                    app(\App\Services\Request\OwnQuoteRequestItemSeeder::class)
                        ->seedForRequest($request->fresh(), $message->id);
                } catch (\Throwable $e) {
                    Log::warning('ParseOutboundQuoteJob: seed request_items from own КП failed (non-fatal)', [
                        'quote_id' => $quote->id,
                        'request_id' => $request->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // КП: статус «КП отправлено» — только по распознанному КП с
            // позициями (DetectorType::requiresDocumentEvidence). Сюда доходим
            // после гарда «0 items → return», т.е. позиции есть.
            $quotationType = match ($this->documentType) {
                DetectorType::OutboundQuotationFull->value => DetectorType::OutboundQuotationFull,
                DetectorType::OutboundQuotationPartial->value => DetectorType::OutboundQuotationPartial,
                default => null,
            };
            if ($quotationType !== null) {
                $this->applyDecisionAfterDocumentEvidence($request, $message, $quotationType, [
                    'outbound_quote_id' => $quote->id,
                    'items_count' => $quote->items()->count(),
                    'document_number' => $quote->document_number,
                    'total_amount' => $quote->total_amount,
                    'matched_request_count' => $matchStats['matched_request'] ?? 0,
                ]);
            }

            Log::info('ParseOutboundQuoteJob: success', [
                'quote_id' => $quote->id,
                'request_id' => $request->id,
                'document_type' => $this->documentType,
                'items_count' => $quote->items()->count(),
                'total_amount' => $quote->total_amount,
                'match_stats' => $matchStats,
                'enrich_stats' => $enrichStats,
            ]);

            // Feedback к AiDecision: успешный matching items↔request_items —
            // сильнейший сигнал «это действительно КП/счёт». Если detector
            // ранее дал слабый confidence (rule-based 0.6, body-keyword-only,
            // filename битый из-за MIME-decode bug), AiDecision застрял в
            // 'suggested'. Бустим до 0.95 и триггерим auto-apply если auto_mode
            // включён. См. M-2026-1589.
            $matchedRequestCount = (int) ($matchStats['matched_request'] ?? 0);
            if ($matchedRequestCount > 0) {
                $this->boostAiDecisionFromQuoteMatch($request, $message, $matchStats);
            }
        } catch (\Throwable $e) {
            $quote->status = OutboundQuote::STATUS_FAILED;
            $quote->parse_error = mb_substr($e->getMessage(), 0, 1000);
            $quote->save();

            // Скормить transient-ошибку (429/insufficient_quota/503/timeout)
            // circuit-breaker'у — чтобы простой квоты при разборе счетов тоже
            // открыл circuit и уведомил админа (раньше его кормил только
            // MailCategoryClassifier). Self-healing подберёт failed-quote позже
            // через `quotes:reparse-failed`. Non-fatal: breaker — best-effort.
            try {
                $breaker = app(\App\Services\AI\OpenAiCircuitBreaker::class);
                if ($breaker->isTransientError($e)) {
                    $breaker->recordFailure($e->getMessage(), [
                        'source' => 'ParseOutboundQuoteJob',
                        'quote_id' => $quote->id,
                        'attachment_id' => $attachment->id,
                    ]);
                }
            } catch (\Throwable $ignore) {
                // breaker не должен ронять основной flow
            }

            Log::error('ParseOutboundQuoteJob: failed', [
                'quote_id' => $quote->id,
                'attachment_id' => $attachment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Посеять позиции заявки из строк распарсенного счёта, ЕСЛИ у заявки ещё
     * нет активных позиций. Кейс: заявка создана из самого счёта
     * (InvoiceToRequestService, раздел «Непривязанные») — карточка пустая, пока
     * не перенесём строки счёта в request_items. catalog_item_id берём из
     * matched_catalog_item_id (matcher уже отработал). Идемпотентно по гарду
     * «нет активных позиций».
     */
    private function seedRequestItemsFromInvoiceIfEmpty(Request $request, OutboundQuote $quote): void
    {
        if ($request->items()->where('is_active', true)->exists()) {
            return;
        }
        $quoteItems = $quote->items()->orderBy('position')->get();
        if ($quoteItems->isEmpty()) {
            return;
        }

        $seeded = 0;
        DB::transaction(function () use ($request, $quoteItems, &$seeded) {
            $position = 0;
            foreach ($quoteItems as $qi) {
                $name = trim((string) $qi->raw_name);
                if ($name === '') {
                    continue;
                }
                $position++;
                \App\Models\RequestItem::create([
                    'request_id' => $request->id,
                    'position' => $position,
                    'parsed_name' => mb_substr($name, 0, 1000),
                    'parsed_article' => $qi->raw_article,
                    'parsed_brand' => $qi->raw_brand,
                    'parsed_qty' => $qi->quantity !== null ? (float) $qi->quantity : 1,
                    'parsed_unit' => $qi->unit_measure ?: 'шт.',
                    'catalog_item_id' => $qi->matched_catalog_item_id,
                    'data_source' => 'outbound_invoice',
                    'is_active' => true,
                ]);
                $seeded++;
            }
        });

        if ($seeded > 0) {
            Log::info('ParseOutboundQuoteJob: seeded request_items from invoice', [
                'request_id' => $request->id,
                'quote_id' => $quote->id,
                'seeded' => $seeded,
            ]);
        }
    }

    /**
     * КП, отправленный в тред другой заявки того же клиента, переходит к заявке, чей номер
     * 1С на нём стоит (OutboundQuoteRequestResolver). Письмо остаётся в своём треде; решение
     * «Отправлено КП», записанное по письму заявке треда, переносится на заявку документа.
     * Счёт не переносим: его номер — не номер заявки в 1С.
     */
    private function rerouteToDocumentOwner(Request $request, EmailMessage $message, OutboundQuote $quote): Request
    {
        $quotationTypes = [DetectorType::OutboundQuotationFull, DetectorType::OutboundQuotationPartial];
        if (! in_array(DetectorType::tryFrom($this->documentType), $quotationTypes, true)) {
            return $request;
        }
        $owner = app(\App\Services\Quotes\OutboundQuoteRequestResolver::class)->resolve($request, $quote->document_number);
        if ($owner === null) {
            return $request;
        }

        $quote->request_id = $owner->id;
        $quote->payload = array_merge(is_array($quote->payload) ? $quote->payload : [], [
            'rerouted_from_request_id' => $request->id,
            'rerouted_reason' => 'document_number_is_onec_number',
        ]);
        $quote->save();
        $quote->setRelation('request', $owner);

        $decisions = app(AiDecisionService::class);
        $suggested = AiDecision::query()
            ->where('request_id', $request->id)
            ->where('email_message_id', $message->id)
            ->whereIn('detector_type', array_map(fn (DetectorType $t) => $t->value, $quotationTypes))
            ->where('status', AiDecisionStatus::Suggested->value)
            ->get();
        foreach ($suggested as $decision) {
            $decisions->dismiss($decision);
            $decisions->recordSuggestion($decision->detector_type, $owner, $message, (float) $decision->confidence, array_merge(
                is_array($decision->payload) ? $decision->payload : [],
                ['rerouted_from_request_id' => $request->id, 'rerouted_from_decision_id' => $decision->id],
            ));
        }

        Log::info('ParseOutboundQuoteJob: quote belongs to the request with its 1C number — rerouted', [
            'quote_id' => $quote->id,
            'document_number' => $quote->document_number,
            'thread_request_id' => $request->id,
            'owner_request_id' => $owner->id,
            'decisions_moved' => $suggested->pluck('id')->all(),
        ]);

        return $owner;
    }

    /**
     * Текст сопроводительного письма для парсера: предпочитаем plain-text,
     * иначе грубо чистим HTML. Нужен как второй источник для valid_until —
     * срок резерва нередко указывают в теле письма, а не в самом счёте.
     */
    private function extractEmailBody(EmailMessage $message): ?string
    {
        $plain = trim((string) ($message->body_plain ?? ''));
        if ($plain !== '') {
            return $plain;
        }

        $html = (string) ($message->body_html ?? '');
        if ($html === '') {
            return null;
        }

        // <br>/<p>/<div> → переносы строк, затем strip_tags + декод entity.
        $text = preg_replace('/<(br|\/p|\/div|\/tr)\b[^>]*>/i', "\n", $html) ?? $html;
        $text = trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return $text !== '' ? $text : null;
    }

    /**
     * Отложенный auto-apply AiDecision «Отправлен счёт» / «Отправлено КП» —
     * после того как документ реально разобран (счёт → создан Invoice с
     * номером и суммой; КП → OutboundQuote с позициями). См.
     * DetectorType::requiresDocumentEvidence и
     * AiDecisionService::applyAfterDocumentEvidence. Non-fatal.
     *
     * Ищем suggested-решение ТОГО ЖЕ типа по этому письму. Письмо-КП с
     * вложением «Счет …» даёт decision типа quotation (тип письма), а job
     * бежит с типом invoice (тип вложения) — тогда decision'а нет, ничего
     * не делаем: статус заявки задаёт тип письма, а не файла.
     *
     * @param  array<string, mixed>  $evidence
     */
    /**
     * Вложение без говорящего имени (Scan.pdf, «спецификация») унаследовало тип письма «КП», а разбор нашёл
     * в нём счёт — номер, позиции, сумма (M-2026-20320: счёт 11135 сканом в ответе на согласие клиента;
     * письмо «КП», документ записан КП, статус не сдвинулся). Тип документа — по содержимому. Файл, имя
     * которого само говорит «КП» или «счёт», не трогаем.
     *
     * @param  array<string, mixed>  $document
     * @param  array<int, mixed>  $items
     */
    private function promoteToInvoice(EmailAttachment $attachment, OutboundQuote $quote, array $document, array $items): bool
    {
        if ($this->documentType !== DetectorType::OutboundQuotationFull->value
            || mb_strtolower((string) ($document['type'] ?? '')) !== 'invoice'
            || trim((string) ($document['number'] ?? '')) === ''
            || $items === []
            || ! is_numeric($document['total_amount'] ?? null)
            || app(\App\Services\DocumentDetector\OutboundDocumentDetector::class)->classifyAttachmentByFilename((string) $attachment->filename) !== null) {
            return false;
        }
        $this->documentType = DetectorType::OutboundInvoice->value;
        $quote->document_type = $this->documentType;
        Log::info('ParseOutboundQuoteJob: the document is an invoice — type taken from its content', [
            'quote_id' => $quote->id, 'attachment' => $attachment->filename, 'number' => $document['number'] ?? null,
        ]);

        return true;
    }

    private function applyDecisionAfterDocumentEvidence(
        Request $request,
        EmailMessage $message,
        DetectorType $type,
        array $evidence,
    ): void {
        $decision = AiDecision::query()
            ->where('request_id', $request->id)
            ->where('email_message_id', $message->id)
            ->where('detector_type', $type->value)
            ->where('status', AiDecisionStatus::Suggested->value)
            ->orderByDesc('id')
            ->first();
        if (! $decision) {
            return;
        }

        try {
            app(AiDecisionService::class)->applyAfterDocumentEvidence($decision, $evidence);
        } catch (\Throwable $e) {
            Log::warning('ParseOutboundQuoteJob: apply after document evidence failed (non-fatal)', [
                'decision_id' => $decision->id,
                'detector_type' => $type->value,
                'evidence' => $evidence,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Boost confidence соответствующего AiDecision и auto-apply, когда
     * quote-парсер успешно сматчил позиции КП с RequestItem'ами заявки.
     *
     * Кейс M-2026-1589: detector нашёл только body-keyword «коммерческое
     * предложение» (без filename match — MIME-decode испорчен), confidence
     * 0.6, ниже auto-apply threshold (0.85), decision застрял в suggested.
     * После Vision-парсинга PDF и матчинга позиции к заявке — это уже
     * точно КП. Бустим до 0.95 → auto-apply триггерится.
     */
    private function boostAiDecisionFromQuoteMatch(
        Request $request,
        EmailMessage $message,
        array $matchStats,
    ): void {
        $detectorType = match ($this->documentType) {
            'outbound_quotation_full', DetectorType::OutboundQuotationFull->value => DetectorType::OutboundQuotationFull,
            'outbound_quotation_partial', DetectorType::OutboundQuotationPartial->value => DetectorType::OutboundQuotationPartial,
            'outbound_invoice', DetectorType::OutboundInvoice->value => DetectorType::OutboundInvoice,
            default => null,
        };
        if ($detectorType === null) {
            return;
        }

        $decision = AiDecision::query()
            ->where('request_id', $request->id)
            ->where('email_message_id', $message->id)
            ->where('detector_type', $detectorType->value)
            ->where('status', AiDecisionStatus::Suggested->value)
            ->orderByDesc('id')
            ->first();
        if (! $decision) {
            return;
        }

        // Счёт: совпадение позиций — не доказательство счёта (реквизиты или
        // спецификация тоже содержат нашу номенклатуру). Статус Invoiced
        // ставится только через applyInvoiceDecisionAfterEvidence, когда
        // из документа создан Invoice. Здесь — не бустим и не применяем.
        if ($detectorType->requiresDocumentEvidence()) {
            Log::info('ParseOutboundQuoteJob: match-boost skipped — type requires document evidence', [
                'decision_id' => $decision->id,
                'detector_type' => $detectorType->value,
            ]);

            return;
        }

        $oldConfidence = (float) $decision->confidence;
        $newConfidence = max($oldConfidence, 0.95);
        $payload = is_array($decision->payload) ? $decision->payload : [];
        $payload['quote_parser_boost'] = [
            'matched_request_count' => $matchStats['matched_request'] ?? 0,
            'matched_catalog_count' => $matchStats['matched_catalog'] ?? 0,
            'old_confidence' => $oldConfidence,
            'new_confidence' => $newConfidence,
            'boosted_at' => now()->toIso8601String(),
        ];
        $decision->update([
            'confidence' => $newConfidence,
            'payload' => $payload,
        ]);

        Log::info('ParseOutboundQuoteJob: boosted AiDecision confidence', [
            'decision_id' => $decision->id,
            'detector_type' => $detectorType->value,
            'old_confidence' => $oldConfidence,
            'new_confidence' => $newConfidence,
            'matched_request_count' => $matchStats['matched_request'] ?? 0,
        ]);

        // Триггер auto-apply если разрешено настройками.
        $autoEnabled = (bool) app_setting('detector.auto_mode.' . $detectorType->value, false);
        $threshold = (float) app_setting('detector.confidence_threshold', 0.85);
        if ($autoEnabled && $newConfidence >= $threshold) {
            try {
                app(AiDecisionService::class)->apply($decision->refresh(), null, ['auto' => true]);
            } catch (\Throwable $e) {
                Log::warning('ParseOutboundQuoteJob: auto-apply after boost failed (non-fatal)', [
                    'decision_id' => $decision->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
