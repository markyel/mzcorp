<?php

namespace App\Jobs\Mail;

use App\Models\EmailMessage;
use App\Services\Request\RequestItemPersister;
use App\Services\RequestItemParsingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Phase 1.8d: автоматический content-driven парсинг позиций.
 *
 * Раньше `RequestItemParsingService` запускался только через CLI
 * (`requests:parse-items`) — каждая новая входящая заявка приходила в пул
 * с `Позиции 0`, и оператору приходилось вручную дёргать команду.
 *
 * Этот job триггерится из `IncomingMailProcessor::processIfRequest`
 * сразу после создания Request: парсит тело письма + вложения
 * (PDF / XLSX / DOCX / Vision OCR на изображениях), складывает позиции
 * через `RequestItemPersister` (он идемпотентен — повторные запуски
 * не дублируют).
 *
 * Стоимость: каждый прогон тратит OpenAI-токены (gpt-4.1 + gpt-4o Vision).
 * Идёт асинхронно через очередь, чтобы IMAP sync не блокировался на
 * 5–30 секунд парсинга на письмо.
 *
 * ShouldBeUnique: за окно 5 минут не больше одного job-а на email_message_id —
 * страховка от двойного dispatch'а из разных мест pipeline.
 */
class ParseRequestItemsJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;
    // Длинное ТЗ разбирается частями (RequestItemParsingService::parseFileTextInChunks):
    // 190 строк xlsx + тот же перечень в docx — ~14 вызовов модели, несколько минут.
    // Очередь database должна держать задачу дольше (DB_QUEUE_RETRY_AFTER > timeout),
    // иначе через retry_after её возьмёт второй воркер.
    public int $timeout = 900;

    /**
     * @param int  $emailMessageId
     * @param bool $force  Снять гейт «у Request уже есть items» (обычный
     *                    повторный dispatch — no-op). Используется при
     *                    ручном перепарсинге.
     * @param bool $reset Перед persist ОЧИСТИТЬ все RequestItem-ы прицепленные
     *                    к связанной Request. Только с force=true. Нужен
     *                    когда старые items были «слеплены» прежним парсером
     *                    и новые версии не дедупятся по строке артикула.
     *                    KB-резолвы (quality_assessment_*) живут на item,
     *                    после удаления ResolveKbJob их пересчитает с нуля.
     */
    public function __construct(
        public readonly int $emailMessageId,
        public readonly bool $force = false,
        public readonly bool $reset = false,
        // Намерение ответа клиента от InboundIntentClassifier (LinkedThreadHandler): «additional_items» — клиент
        // ДОБАВЛЯЕТ позиции, их нельзя вливать в имеющиеся как уточнения («Еще добавьте 4 шт GAA50AHF1», MZ2026-02051).
        public readonly ?string $replyIntent = null,
    ) {
    }

    public function uniqueId(): string
    {
        // force/reset — часть ключа: принудительный перепарсинг (relink-крон,
        // ручной reparse) не должен молча отбрасываться очередью, если в
        // последние 5 минут уже был обычный прогон по этому письму.
        return sprintf('parse-items:%d:%d%d', $this->emailMessageId, (int) $this->force, (int) $this->reset);
    }

    public function uniqueFor(): int
    {
        return 5 * 60;
    }

    public function handle(
        RequestItemParsingService $parser,
        RequestItemPersister $persister,
        \App\Services\Mail\FreeTextReplyEnricher $freeTextEnricher,
    ): void {
        $message = EmailMessage::find($this->emailMessageId);
        if (! $message) {
            Log::info('ParseRequestItemsJob: message missing — skip', [
                'email_message_id' => $this->emailMessageId,
            ]);

            return;
        }

        // Метим связанную Request как «парсер закончил» — независимо от исхода.
        // UI карточки по этому полю снимает индикатор «парсится…» и
        // прекращает wire:poll. Вызов идёт в finally-стиле через try/finally
        // ниже, обёрнутый ниже основной логики.
        $markFinished = function () use ($message): void {
            if (! $message->related_request_id) {
                return;
            }
            $req = \App\Models\Request::find($message->related_request_id);
            if (! $req) {
                return;
            }
            $meta = is_array($req->parsing_meta) ? $req->parsing_meta : [];
            $meta['parser_finished_at'] = now()->toIso8601String();
            $req->forceFill(['parsing_meta' => $meta])->save();
        };

        try {
            $this->doParse($message, $parser, $persister, $freeTextEnricher);
        } finally {
            // Снимаем индикатор «парсится…» с карточки в любом случае:
            // успех, empty, парсер упал — отметка «job отработал» нужна
            // одинаково. Свой fail-soft try внутри — чтобы исключение в
            // markFinished не подменило исходное исключение из doParse.
            try {
                $markFinished();
            } catch (\Throwable $e) {
                Log::warning('ParseRequestItemsJob: markFinished failed', [
                    'email_message_id' => $this->emailMessageId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Тело job'а, вынесенное чтобы handle() мог обернуть его в try/finally
     * и одинаково для всех исходов проставить parsing_meta.parser_finished_at.
     */
    private function doParse(
        EmailMessage $message,
        RequestItemParsingService $parser,
        RequestItemPersister $persister,
        \App\Services\Mail\FreeTextReplyEnricher $freeTextEnricher,
    ): void {
        // Идемпотентность: если у привязанного Request уже есть items
        // и не задан force — пропускаем (повторный dispatch не вредит).
        if (! $this->force && $message->related_request_id) {
            $alreadyHasItems = \App\Models\RequestItem::query()
                ->where('request_id', $message->related_request_id)
                ->exists();
            if ($alreadyHasItems) {
                return;
            }
        }

        // reset=true → чистый перепарсинг: грохнуть старые items, чтобы
        // persister добавил новые без дедуп-конфликтов со «склеенными»
        // артикулами из прежних версий парсера. Только если есть к чему
        // привязываться (related_request_id).
        if ($this->reset && $this->force && $message->related_request_id) {
            $deleted = \App\Models\RequestItem::query()
                ->where('request_id', $message->related_request_id)
                ->delete();
            Log::info('ParseRequestItemsJob: reset — wiped existing items', [
                'email_message_id' => $message->id,
                'request_id' => $message->related_request_id,
                'deleted' => $deleted,
            ]);
        }

        try {
            $items = $parser->parseItemsFromInboundMessage($message);
        } catch (\Throwable $e) {
            Log::error('ParseRequestItemsJob: parser failed', [
                'email_message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);

            return; // не валим pipeline — Request уже создан, оператор увидит «Позиции 0»
        }

        if (empty($items)) {
            Log::info('ParseRequestItemsJob: empty items', [
                'email_message_id' => $message->id,
                'request_id' => $message->related_request_id,
            ]);

            // Inheritance fallback (2026-05-26): linker нашёл terminal parent
            // (typically Liftway-style partner reminder: subject «Re: …
            // — #LZ-REQ-NNNN», parent closed_lost), parser вернул []
            // (промпт Пример 8: «reply-напоминание → пусто»). Без этого
            // child Request висит pending без позиций.
            //
            // Если в detected_artifacts.inheritance_candidate_id есть parent
            // и child пустой — клонируем активные items + связываем как
            // inheritance child + dispatch assignment + folder routing.
            if ($message->related_request_id && ! $this->reset) {
                $adopted = $this->tryAdoptFromInheritanceCandidate($message);
                if ($adopted) {
                    return; // успешно унаследовали — free-text enrichment пропускаем
                }
            }

            // Шумовой thread-reply на ЗАКРЫТЫЙ тред: пустой ответ («так
            // выгрузили доки?», «спасибо», вопрос по статусу), чей родитель
            // по In-Reply-To/References — уже терминальная (закрытая) заявка.
            // route() его не залинковал (родитель closed и/или в чужом scope,
            // либо только дубль-копия нашего же письма), и без этого гарда
            // assignIfStuckPending плодит пустую заявку-шум. Кейс M-2026-4688 /
            // 4546: вопрос про выгрузку документов в треде закрытой (won)
            // M-2026-3965. Авто-реанимация выключена → гасим пустышку.
            //
            // Узко и безопасно: только thread_reply + items=0 + родитель
            // ТЕРМИНАЛЬНЫЙ. adopt-from-parent сюда не попадает (вернулся выше
            // с уже клонированными items); открытые треды не трогаем (их
            // родитель не terminal — reply к ним должен линковаться, не гаснуть).
            if ($message->related_request_id && ! $this->reset
                && $message->category === \App\Enums\EmailCategory::ThreadReply->value
            ) {
                $headerParent = app(\App\Services\Mail\InboundReplyLinker::class)
                    ->findHeaderParentRequest($message);
                $child = \App\Models\Request::find($message->related_request_id);
                if ($headerParent
                    && $headerParent->id !== (int) $message->related_request_id
                    && $headerParent->status->isTerminal()
                    && $child && ! $child->status->isTerminal()
                    && $child->items()->count() === 0
                ) {
                    app(\App\Services\Request\RequestStateService::class)->systemCloseLost(
                        $child,
                        \App\Enums\ClosedLostReason::ParserNoContent,
                        sprintf(
                            'Пустой ответ в треде уже закрытой заявки %s — продолжение переписки, не новая заявка.',
                            $headerParent->internal_code,
                        ),
                    );
                    Log::info('ParseRequestItemsJob: suppressed empty thread-reply to closed thread', [
                        'email_message_id' => $message->id,
                        'request_id' => $child->id,
                        'header_parent_request_id' => $headerParent->id,
                        'header_parent_status' => $headerParent->status->value,
                    ]);

                    return;
                }
            }

            // Платёжка вместо заявки: во вложении платёжное поручение /
            // квитанция (парсер зафиксировал это в detected_artifacts.
            // payment_document), позиций нет. Это подтверждение оплаты по уже
            // выставленному счёту, а не новый запрос. Гасим фантом ДО
            // assignIfStuckPending — иначе autoAssign назначит менеджера и
            // отправит клиенту «заявка принята» (кейс M-2026-14395).
            // Нашли счёт по номеру из платёжки — письмо переезжает на его
            // заявку с алертом 🛒; не нашли — просто постпродажа.
            if ($message->related_request_id && ! $this->reset) {
                try {
                    if (app(\App\Services\Mail\PaymentDocumentDetector::class)->handleEmptyRequest($message)) {
                        return;
                    }
                } catch (\Throwable $e) {
                    Log::warning('ParseRequestItemsJob: PaymentDocumentDetector failed', [
                        'email_message_id' => $message->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Empty-items fallback (2026-05-26): inheritance candidate
            // отсутствует, парсер вернул []. Для personal mailbox — Level 0
            // sticky direct_mailbox автоматически назначит owner ящика
            // (типичный кейс: давний клиент пишет менеджеру лично «Илья,
            // обнови КП №NNN», парсеру нечего извлечь). Без этого Request
            // висит pending без assignee и не виден менеджеру в пуле
            // (Pending скрыт от menager UI). Для shared mailbox autoAssign
            // отработает sticky-по-client_email или round-robin. Поза
            // позиций — менеджер добавит руками после открытия.
            if ($message->related_request_id && ! $this->reset) {
                $this->assignIfStuckPending($message);
            }

            // Path C (2026-05-21): для reply-сообщения без структурированных
            // позиций пробуем извлечь контекстные уточнения к существующим
            // позициям («масленка на противовесе», «по плате — модель ABC»).
            // Гейт: только если это reply к существующей заявке, не reset,
            // и нет активного ClarificationBatch (тот случай покрывает
            // ClarificationAnswerMatcher через MatchClarificationAnswersJob).
            if ($message->related_request_id && ! $this->reset) {
                $hasRecentSentBatch = \App\Models\ClarificationBatch::query()
                    ->where('request_id', $message->related_request_id)
                    ->where('status', \App\Models\ClarificationBatch::STATUS_SENT)
                    ->whereNotNull('sent_at')
                    ->where('sent_at', '<', $message->sent_at ?? now())
                    ->exists();
                if (! $hasRecentSentBatch) {
                    $request = \App\Models\Request::find($message->related_request_id);
                    if ($request !== null) {
                        try {
                            $result = $freeTextEnricher->enrich($message, $request);
                            Log::info('ParseRequestItemsJob: free-text enrichment ran', [
                                'email_message_id' => $message->id,
                                'request_id' => $message->related_request_id,
                                'suggestions' => $result['suggestions'],
                                'auto_applied' => $result['auto_applied'],
                            ]);
                        } catch (\Throwable $e) {
                            Log::warning('ParseRequestItemsJob: FreeTextReplyEnricher failed', [
                                'email_message_id' => $message->id,
                                'request_id' => $message->related_request_id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                }
            }

            return;
        }

        try {
            // Снапшот: было ли у Request items до этого прогона.
            $hadItemsBefore = $message->related_request_id
                ? \App\Models\RequestItem::query()
                    ->where('request_id', $message->related_request_id)
                    ->exists()
                : false;

            // Phase 2: thread-aware split на reply'е.
            // Если письмо прицеплено к Request, у которой уже есть items
            // (т.е. это reply, а не trigger), запускаем второй LLM-проход:
            // отделяем «truly new» позиции от «clarifications» (уточнений
            // артикулов существующих позиций). Clarifications складываются
            // в Request->pending_clarifications, новые items идут в persist
            // как обычно. Reset-режим отключает split — там старые items
            // только что стёрты, контекста нет.
            //
            // Foundation §6.2 gate: если у Request есть отправленный
            // ClarificationBatch (sent), и inbound пришёл ПОСЛЕ batch.sent_at —
            // это гарантированно ответ на наш уточняющий вопрос (Phase 6.2),
            // НЕ «уточнение позиции от клиента». Запуск Phase 2.5
            // decideClarifications даёт ложноположительные срабатывания
            // («КМЗ» в ответе «уточните марку лифта» → LLM решает добавить
            // КМЗ как brand для двигателя). Skip.
            $clarifications = [];
            $hasRecentSentBatch = false;
            if ($message->related_request_id) {
                $hasRecentSentBatch = \App\Models\ClarificationBatch::query()
                    ->where('request_id', $message->related_request_id)
                    ->where('status', \App\Models\ClarificationBatch::STATUS_SENT)
                    ->whereNotNull('sent_at')
                    ->where('sent_at', '<', $message->sent_at ?? now())
                    ->exists();
            }
            if ($hasRecentSentBatch) {
                Log::info('ParseRequestItemsJob: skip decideClarifications — reply to active clarification batch', [
                    'email_message_id' => $message->id,
                    'request_id' => $message->related_request_id,
                ]);
            }

            if ($this->replyIntent === 'additional_items') {
                Log::info('ParseRequestItemsJob: skip decideClarifications — client adds items', ['email_message_id' => $message->id]);
            }

            if ($hadItemsBefore && ! $this->reset && $message->related_request_id && ! $hasRecentSentBatch && $this->replyIntent !== 'additional_items') {
                $existing = \App\Models\RequestItem::query()
                    ->where('request_id', $message->related_request_id)
                    ->orderBy('position')
                    ->get();

                $replySnippet = (string) ($message->body_plain ?? $message->body_html ?? '');
                // Картина заявки кратко: на какой наш вопрос отвечает клиент, этапы позиций. Без неё ответ «нет
                // пульта, поэтому и заказываем» стал новой позицией (MZ2026-03621, 30.11.2026).
                $context = null;
                try {
                    $linked = \App\Models\Request::query()->find($message->related_request_id);
                    $context = $linked ? app(\App\Services\Request\Picture\RequestPictureBrief::class)->forLetter($linked, $message, $this->replyIntent) : null;
                } catch (\Throwable $e) {
                    Log::warning('ParseRequestItemsJob: request brief failed (parsing without it)', ['email_message_id' => $message->id, 'error' => $e->getMessage()]);
                }
                $split = $parser->decideClarifications(
                    newItems: $items,
                    existingItems: $existing,
                    sourceEmailMessageId: $message->id,
                    replyContextSnippet: $replySnippet,
                    requestContext: $context,
                );

                // Неуверенные новые и «не позиция» — предложением менеджеру: persister делает позицию pending ниже порога
                // авто-применения. Почему спрашиваем — короткой фразой для менеджера (suggestion_reason; не supplier_note —
                // оно уходит поставщику в запросе цены).
                foreach ($split['new_low_indexes'] ?? [] as $i) {
                    $items[$i]['confidence'] = min((float) ($items[$i]['confidence'] ?? 1.0), 0.6);
                    $items[$i]['suggestion_reason'] = $split['reasons'][$i] ?? 'Клиент прямо не просит этот товар — добавить?';
                }
                foreach ($split['similar_to'] ?? [] as $i => $pos) {
                    $name = (string) ($existing->firstWhere('position', $pos)?->parsed_name ?? '');
                    $items[$i]['suggestion_reason'] = 'Похоже на поз. '.$pos.($name !== '' ? ' «'.\Illuminate\Support\Str::limit($name, 60, '…', true).'»' : '').', но артикул или количество другие';
                }
                foreach ($split['related_to'] ?? [] as $i => $pos) {
                    $name = (string) ($existing->firstWhere('position', $pos)?->parsed_name ?? '');
                    $items[$i]['suggestion_reason'] = 'Возможно, это к поз. '.$pos.($name !== '' ? ' «'.\Illuminate\Support\Str::limit($name, 60, '…', true).'»' : '').' — проверьте, нужен ли отдельно';
                }
                foreach ($split['not_items'] ?? [] as $ni) {
                    $items[$ni['index']]['suggestion_reason'] = 'Похоже, это не новый товар'.(($split['reasons'][$ni['index']] ?? '') !== '' ? ': '.$split['reasons'][$ni['index']] : '');
                }
                if (! empty($split['clarifications'])) {
                    $clarifications = $split['clarifications'];
                    // Оставляем в $items только те, что LLM не пометил как
                    // clarification. Индексы перенумеровываем, чтобы persister
                    // получил чистый list.
                    $items = array_values(array_intersect_key(
                        $items,
                        array_flip($split['new_indexes']),
                    ));
                }
            }

            $result = $persister->persist($message, $items, $clarifications);

            // «Обновите КП» с нашим документом: своих позиций в письме нет (наш PDF не разбирается) — заявка
            // оставалась пустой (MZ2026-02897, 01507). Засеваем из нашего КП/счёта по номеру; гарды внутри сидера.
            if ($result['request'] === null && $items === [] && $clarifications === [] && $message->related_request_id) {
                try {
                    $req = \App\Models\Request::query()->find($message->related_request_id);
                    if ($req !== null) {
                        app(\App\Services\Request\OwnQuoteRequestItemSeeder::class)->seedForRequest($req, $message->id);
                    }
                } catch (\Throwable $e) {
                    Log::warning('ParseRequestItemsJob: seed from cited own document failed (non-fatal)', [
                        'email_message_id' => $message->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Extra-info из структурных вложений (xlsx/pdf/docx): серийник
            // лифта, модель, объект, договор, желаемая дата. Складывается
            // в requests.parsing_meta.attachment_extracted[] для блока
            // «Справочно из файлов» на карточке. Fail-soft — любая ошибка
            // не валит persist.
            if ($result['request'] !== null) {
                try {
                    app(\App\Services\Mail\AttachmentMetaExtractionApplier::class)
                        ->applyForMessage($message, $result['request']);
                } catch (\Throwable $e) {
                    Log::warning('ParseRequestItemsJob: attachment meta extraction failed', [
                        'email_message_id' => $message->id,
                        'request_id' => $result['request']->id,
                        'error' => $e->getMessage(),
                    ]);
                }

                // Клиент прислал НАШЕ КП обратно: если у заявки нет каталожных
                // позиций, а наш КП уже распарсен (matched), берём позиции из него
                // (M-коды) и гасим несматченный шум из этого же письма. Гард внутри
                // сидера → обычные заявки не трогаются. Non-fatal. Симметрично хуку
                // в ParseOutboundQuoteJob (покрывает обе гонки КП-vs-позиции).
                try {
                    app(\App\Services\Request\OwnQuoteRequestItemSeeder::class)
                        ->seedForRequest($result['request']->fresh(), $message->id);
                } catch (\Throwable $e) {
                    Log::warning('ParseRequestItemsJob: seed from own КП failed (non-fatal)', [
                        'email_message_id' => $message->id,
                        'request_id' => $result['request']->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Reply-routing fallback: письмо-напоминание клиента («прошу
            // ускорить») может не содержать новых позиций — Persister
            // early-return'ит на пустых items+clarifications, routing не
            // выполняется, письмо остаётся в INBOX вместо папки менеджера.
            // Если письмо привязано к существующей Request (InboundReplyLinker)
            // у которой назначен менеджер — двигаем в его папку.
            try {
                $message->refresh();
                $routing = app(\App\Services\Mail\ManagerMailRoutingService::class);
                $needsManualRoute = $message->related_request_id && ! $routing->isAlreadyRouted($message);
                if ($needsManualRoute) {
                    $related = \App\Models\Request::query()
                        ->whereKey($message->related_request_id)
                        ->with('assignedUser')
                        ->first();
                    if ($related && $related->assigned_user_id && $related->assignedUser) {
                        $routing->routeOrRetry($message, $related->assignedUser, 'reply-fallback');
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('ParseRequestItemsJob: reply-routing fallback failed', [
                    'email_message_id' => $message->id,
                    'related_request_id' => $message->related_request_id,
                    'error' => $e->getMessage(),
                ]);
            }

            Log::info('ParseRequestItemsJob: items persisted', [
                'email_message_id' => $message->id,
                'request_id' => $result['request']?->id,
                'new' => $result['new'],
                'dup' => $result['dup'],
                'clarifications' => $result['clarifications'] ?? 0,
                'force' => $this->force,
                'had_items_before' => $hadItemsBefore,
            ]);

            // Phase 1.9 safety check: reply прицеплен к существующей Request,
            // у Request УЖЕ были items, парсер нашёл НОВЫЕ позиции и НИ ОДНОГО
            // совпадения с существующими. Это сильный сигнал что AI clarifier
            // (или один из заголовочных уровней linker'а) ошибся, прицепив
            // reply к чужой Request — на самом деле это новая заявка.
            // Не отвязываем автоматически (риск ложной тревоги), но шумно
            // логируем как WARNING — РОП должен проверить вручную.
            if (
                $this->force
                && $hadItemsBefore
                && $result['new'] > 0
                && $result['dup'] === 0
            ) {
                Log::warning('ParseRequestItemsJob: suspicious thread link — all items new, none match existing Request', [
                    'email_message_id' => $message->id,
                    'request_id' => $result['request']?->id,
                    'internal_code' => $result['request']?->internal_code,
                    'new_items' => $result['new'],
                    'hint' => 'Возможно reply ошибочно прицеплен к чужой Request. Проверьте через UI: тред в карточке этой заявки vs subject/body.',
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('ParseRequestItemsJob: persist failed', [
                'email_message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Унаследовать позиции из inheritance candidate (terminal parent),
     * если linker такое зафиксировал в detected_artifacts.
     *
     * Дёргается из doParse() когда парсер вернул [] И related_request_id
     * есть (Request 1839, 1838, ... — Liftway-style reminders).
     *
     * @return bool true — успешно унаследовали (вызвали adoptFromParent
     *              + AssignmentService + MailFolderRouter); false — кандидата
     *              нет / parent невалиден / child уже имеет items / ошибка.
     */
    private function tryAdoptFromInheritanceCandidate(EmailMessage $message): bool
    {
        $artifacts = is_array($message->detected_artifacts) ? $message->detected_artifacts : [];
        $candidateId = (int) ($artifacts['inheritance_candidate_id'] ?? 0);
        if ($candidateId <= 0) {
            return false;
        }

        $child = \App\Models\Request::find($message->related_request_id);
        if (! $child) {
            return false;
        }
        // Идемпотентность: если уже привязан к родителю — пропускаем.
        if ($child->inheritance_parent_id) {
            return false;
        }
        $parent = \App\Models\Request::find($candidateId);
        if (! $parent) {
            return false;
        }

        $inheritance = app(\App\Services\Request\RequestInheritanceService::class);

        // Ответ БЕЗ номенклатуры (мы здесь ровно потому, что парсер вернул 0
        // позиций) в тред заявки, закрытой «по тишине» недавно, — это
        // продолжение СТАРОЙ заявки, а не новая. Реанимируем родителя и
        // сворачиваем свежий дубль, вместо усыновления с клонированием позиций.
        //
        // Почему проверка живёт ЗДЕСЬ, а не только в CheckInheritanceJob: тот
        // диспатчится из RequestItemPersister, а при 0 позиций Persister не
        // вызывается — до его развилки reanimate-vs-inherit такой ответ НИКОГДА
        // не доходит (кейсы M-2026-7976→8874, M-2026-7986→8915: клиент отвечал
        // на наше же напоминание о КП, получал дубль с клонированной позицией,
        // а КП и № 1С оставались на исходной заявке).
        //
        // Постпродажный ответ (реквизиты/УПД/отгрузка) исключаем — для него
        // отдельный маршрут, реанимировать проигранную заявку под него нельзя.
        if ($inheritance->parentQualifiesForReanimate($parent)
            && app(\App\Services\Mail\PostSaleFulfillmentDetector::class)->detectDocsOrFulfillment($message) === null
        ) {
            try {
                $inheritance->reanimateParentAbsorbingChild(
                    $parent,
                    $child,
                    $message,
                    event: 'reanimate_from_reply',
                    comment: sprintf(
                        'Клиент ответил в закрытый тред без новой номенклатуры — реанимация (свёрнут дубль %s).',
                        $child->internal_code,
                    ),
                );

                return true;
            } catch (\Throwable $e) {
                // Реанимация не удалась — откат внутри транзакции, данные целы.
                // Падаем в безопасное усыновление ниже.
                Log::error('ParseRequestItemsJob: reanimate-in-place failed, falling back to adopt', [
                    'email_message_id' => $message->id,
                    'child_request_id' => $child->id,
                    'parent_request_id' => $parent->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        try {
            $inheritance->adoptFromParent($child, $parent, linkedBy: 'system_reminder_fallback');
        } catch (\Throwable $e) {
            Log::warning('ParseRequestItemsJob: adoptFromParent failed', [
                'email_message_id' => $message->id,
                'child_request_id' => $child->id,
                'parent_request_id' => $parent->id,
                'error' => $e->getMessage(),
            ]);
            return false;
        }

        // Assignment + routing: child Request теперь имеет позиции, его
        // нужно назначить (sticky подтянет parent's manager) + положить
        // оригинал письма в личный ящик менеджера.
        try {
            $child = $child->fresh();
            if (! $child->assigned_user_id) {
                $assignment = app(\App\Services\Request\AssignmentService::class);
                $assignment->autoAssign($child);
                $child = $child->fresh();
            } elseif ($child->status === \App\Enums\RequestStatus::Pending) {
                // Уже был назначен раньше (через предыдущий проход
                // парсера / ручной reparse) но статус застрял в Pending,
                // потому что Persister не вызывался (items=0). Теперь
                // позиции унаследовали — двигаем статус вручную.
                // Менеджера не меняем. Через state service: аудит + attention.
                app(\App\Services\Request\RequestStateService::class)
                    ->systemAssign($child, 'Позиции унаследованы от родителя — заявка выходит из Pending.');
                $child = $child->fresh();
            }
            if ($child->assigned_user_id) {
                $manager = \App\Models\User::find($child->assigned_user_id);
                if ($manager) {
                    app(\App\Services\Mail\ManagerMailRoutingService::class)
                        ->routeOrRetry($message, $manager, 'adopt');
                }
            }
        } catch (\Throwable $e) {
            Log::warning('ParseRequestItemsJob: adopt post-assignment failed', [
                'email_message_id' => $message->id,
                'child_request_id' => $child->id,
                'error' => $e->getMessage(),
            ]);
        }

        Log::info('ParseRequestItemsJob: adopted from inheritance candidate', [
            'email_message_id' => $message->id,
            'child_request_id' => $child->id,
            'parent_request_id' => $parent->id,
            'parent_status' => is_object($parent->status) ? $parent->status->value : $parent->status,
        ]);

        return true;
    }

    /**
     * Запасной assignment для empty-items pending заявок (без inheritance).
     *
     * Дёргается из doParse() когда парсер вернул [] И tryAdoptFromInheritanceCandidate
     * не сработал (нет inheritance_candidate_id). Без этого Request остаётся
     * status=pending, assigned_user_id=NULL — менеджеру не видна.
     *
     * Логика:
     *   - Если уже assigned — просто двинуть status pending → assigned.
     *   - Если нет assignee — вызвать AssignmentService::autoAssign. Level 0
     *     sticky direct_mailbox для personal mailbox; sticky/round-robin
     *     для shared.
     *   - После назначения — IMAP folder routing (письмо в личный ящик),
     *     если ящик-источник shared.
     *
     * Кейс M-2026-1880: Виктория Романова (romanova@liftremont.ru, давний
     * клиент Курзаева) пишет напрямую в личный ящик: subject=«775», body=
     * «Илья, обнови КП №352836». Парсеру нечего извлечь. Без autoAssign
     * заявка висит pending без assignee, Курзаев в своём пуле её не видит.
     */
    private function assignIfStuckPending(EmailMessage $message): void
    {
        $request = \App\Models\Request::find($message->related_request_id);
        if (! $request || $request->status !== \App\Enums\RequestStatus::Pending) {
            return;
        }

        try {
            if (! $request->assigned_user_id) {
                $assignment = app(\App\Services\Request\AssignmentService::class);
                $manager = $assignment->autoAssign($request);
                if ($manager) {
                    Log::info('ParseRequestItemsJob: empty-items pending → autoAssign', [
                        'email_message_id' => $message->id,
                        'request_id' => $request->id,
                        'manager_id' => $manager->id,
                    ]);
                    // Routing — owner получит письмо в личный ящик.
                    app(\App\Services\Mail\ManagerMailRoutingService::class)
                        ->routeOrRetry($message, $manager, 'empty-items');
                }
            } else {
                // Уже назначен — двинуть pending → assigned (через state
                // service: аудит system_assign + attention «свежее назначение»).
                app(\App\Services\Request\RequestStateService::class)
                    ->systemAssign($request, 'Парсер не нашёл позиций, менеджер уже назначен — заявка выходит из Pending.');
                Log::info('ParseRequestItemsJob: empty-items pending → assigned (manager pre-set)', [
                    'email_message_id' => $message->id,
                    'request_id' => $request->id,
                    'manager_id' => $request->assigned_user_id,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('ParseRequestItemsJob: assignIfStuckPending failed', [
                'email_message_id' => $message->id,
                'request_id' => $request->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
