<?php

namespace App\Services\Request;

use App\Enums\EmailCategory;
use App\Enums\RequestStatus;
use App\Exceptions\Mail\TransientImapException;
use App\Jobs\Mail\RouteMailToManagerJob;
use App\Models\EmailMessage;
use App\Models\Request;
use App\Models\RequestItem;
use App\Services\Mail\MailFolderRouter;
use App\Services\RequestItemParsingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Идемпотентная фиксация распарсенных items в Request (Phase 1.8b).
 *
 * Триггер для создания Request — items.count > 0 (content-driven detection),
 * вместо старого ai_classification=request (см. IncomingMailProcessor).
 *
 * Поведение:
 *  - items пустые → null, ничего не пишем.
 *  - EmailMessage уже привязан к Request → берём существующий, добавляем
 *    только новые items (filterNewItems сравнивает по article+name).
 *  - EmailMessage без Request → создаём новый Request + назначаем менеджера
 *    + ставим IMAP-метку (повторяет логику IncomingMailProcessor::processIfRequest).
 *
 * Source-tag для items: 'inbound_message' — общий ярлык, дальше можно делить
 * на email_attachment / email_image / email_body, если понадобится.
 */
class RequestItemPersister
{
    public function __construct(
        private readonly InternalCodeGenerator $codeGenerator,
        private readonly AssignmentService $assignment,
        private readonly MailFolderRouter $folders,
        private readonly RequestItemParsingService $parser,
    ) {
    }

    /**
     * @param  array<array{name: string, brand: ?string, article: ?string, qty: float, unit: string, note: ?string}>  $items
     * @param  list<array{id: string, source_email_message_id: ?int, target_position: int, additional_article: ?string, additional_brand: ?string, reasoning: string, created_at: string}> $clarifications
     *        — LLM-предположения «это уточнение существующей позиции», складываются в Request->pending_clarifications.
     *        Применяет оператор вручную через UI карточки (applyClarification).
     * @return array{request: ?Request, new: int, dup: int, just_created: bool, clarifications: int}
     */
    public function persist(EmailMessage $message, array $items, array $clarifications = []): array
    {
        if (empty($items) && empty($clarifications)) {
            return ['request' => null, 'new' => 0, 'dup' => 0, 'just_created' => false, 'clarifications' => 0];
        }

        // Phase 1.8c: триггер для создания Request — только client_request.
        // Если письмо категоризовано как thread_reply / irrelevant — обычно
        // НЕ создаём новую Request (мог увидеть «items» в supplier offer
        // или newsletter).
        //
        // Phase 1.9: ИСКЛЮЧЕНИЕ — если письмо уже привязано к существующей
        // Request через `InboundReplyLinker` (related_request_id !== null),
        // это reply клиента к открытой заявке. В таком reply могут быть
        // ДОПОЛНИТЕЛЬНЫЕ позиции («забыл указать ещё M-1234 - 3 шт»).
        // Тогда category-гейт пропускаем и добавляем items к существующей
        // Request (filterNewItems в любом случае дедупит уже сохранённые).
        if ($message->category !== null
            && $message->category !== EmailCategory::ClientRequest->value
            && ! $message->related_request_id) {
            Log::info('RequestItemPersister: skipped by category', [
                'email_message_id' => $message->id,
                'category' => $message->category,
                'confidence' => $message->category_confidence,
            ]);

            return ['request' => null, 'new' => 0, 'dup' => 0, 'just_created' => false, 'clarifications' => 0];
        }

        $existing = $message->related_request_id
            ? Request::find($message->related_request_id)
            : null;
        $justCreated = false;

        if (! $existing) {
            $existing = DB::transaction(function () use ($message, &$justCreated) {
                // Гонка создания с IncomingMailProcessor (кейс M-2026-14649/14650):
                // блокируем строку письма и перепроверяем привязку под блокировкой.
                $locked = EmailMessage::query()->whereKey($message->id)->lockForUpdate()->first();
                if ($locked && $locked->related_request_id) {
                    $message->related_request_id = $locked->related_request_id;

                    return Request::find($locked->related_request_id);
                }

                $justCreated = true;
                // Второй, расходящийся путь создания заявки (без организации,
                // без клиента из веб-формы, без события RequestCreated). По
                // разбору 2026-09-09 должен уйти в IncomingMailProcessor; пока —
                // замеряем, ходит ли сюда кто-то вообще (по логу за неделю).
                Log::warning('RequestItemPersister: request created by the secondary path (should go through IncomingMailProcessor)', [
                    'email_message_id' => $message->id,
                    'category' => $message->category,
                    'mailbox_id' => $message->mailbox_id,
                ]);
                $req = Request::create([
                    'internal_code' => $this->codeGenerator->next(),
                    'email_message_id' => $message->id,
                    'status' => RequestStatus::New,
                    'client_email' => $message->from_email ?: '',
                    'client_name' => $message->from_name,
                    'subject' => $message->subject,
                ]);
                $message->forceFill(['related_request_id' => $req->id])->save();

                return $req;
            });
        }

        // Дедуп против уже сохранённых позиций (filterNewItems читает
        // is_active, parsed_article, parsed_name).
        $existingItems = $existing->items()->get();
        $filtered = $this->parser->filterNewItems($items, $existingItems);

        // Phase reply-suggestion: для reply-контекста (не initial email
        // Request'а) считаем confidence и решаем — auto-apply / suggest / skip.
        $isReplyContext = $existing->email_message_id !== $message->id;
        $autoThreshold = (float) config('services.mail.parser.reply_auto_apply_threshold', 0.95);
        $suggestThreshold = (float) config('services.mail.parser.reply_suggest_threshold', 0.70);

        // Наши коды имеющихся позиций (карточка, строки наших КП): «прошу счёт на M04014 — 60 шт» — та же позиция, а не
        // новая (корпус ответов 16–30.11.2026: так появлялась пятая часть лишних позиций).
        $ourSkus = $isReplyContext ? collect(RequestItemParsingService::ourSkusByItem($existingItems->where('is_active', true)))->flatten()->all() : [];
        $maxPosition = (int) ($existingItems->max('position') ?? 0);
        $newCountActive = 0;
        $newCountPending = 0;
        $newCountSkipped = 0;
        $createdItems = [];
        // Позиции ответа, совпавшие артикулом с имеющейся (отсеяны как повтор) — проверка «клиент изменил количество».
        $repeats = $isReplyContext ? array_values(array_filter($items, fn ($i) => ! in_array($i, $filtered['new'], true))) : [];
        // Другие открытые заявки клиента и «пишу по второму запросу» в ответе (MZ2026-04290: «Вкладыш башмака» вёл
        // другой менеджер в MZ2026-04674 — дописался сюда, после оплаты стал заявкой-остатком, дублем).
        $others = $isReplyContext && $filtered['new'] !== [] ? ClientOtherRequests::of($existing) : collect();
        $ownText = $others->isNotEmpty() ? app(\App\Services\Mail\EmailTextCleanerService::class)->clientOwnText($message) : '';
        $refersOther = $others->isNotEmpty() && (ClientOtherRequests::refersToAnother($ownText) || ClientOtherRequests::referenced($ownText, $others) !== null);
        $askedPhoto = null;

        foreach ($filtered['new'] as $item) {
            $suggestionStatus = null;
            $finalConfidence = null;

            if ($isReplyContext && $ourSkus !== [] && array_intersect(RequestItemParsingService::ownSkusIn(str_replace('М', 'M', ($item['article'] ?? '').' '.($item['name'] ?? ''))), $ourSkus) !== []) {
                $newCountSkipped++;
                $repeats[] = $item;
                Log::info('RequestItemPersister: reply item skipped (our code of an existing position)', [
                    'email_message_id' => $message->id,
                    'article' => $item['article'] ?? null,
                ]);

                continue;
            }
            if ($isReplyContext) {
                $vision = (float) ($item['confidence'] ?? 1.0);
                $sim = $this->bestArticleSimilarity(
                    (string) ($item['article'] ?? ''),
                    $existingItems,
                );
                // penalty 0..1: 0 при sim<0.4, 1 при sim≈1.0.
                $penalty = max(0.0, min(1.0, ($sim - 0.4) * 1.7));
                $finalConfidence = $vision * (1.0 - $penalty);
                // Без артикула сходство по артикулу не работает: «Пульт управления лифтом» из ответа про пульт поз. 1
                // добавлялся сразу (MZ2026-03621). Тот же вид товара уже в заявке — только предложением менеджеру.
                if (trim((string) ($item['article'] ?? '')) === '' && ($like = self::sameKindOf((string) ($item['name'] ?? ''), $existingItems)) !== null) {
                    // Мы просили фото, клиент прислал фото, а такая позиция в заявке одна — это её фото, а не новая
                    // позиция (MZ2026-05496: «прошу его фото» → фото поста вызова поз. 1 стало предложением
                    // «Пост вызова лифта (LOP)»). Фото — к позиции, предложения нет.
                    $photoIds = self::photoIdsOf($item);
                    if ($photoIds !== [] && $existingItems->filter(fn ($e) => self::sameKindOf((string) ($item['name'] ?? ''), collect([$e])) !== null)->count() === 1
                        && ($askedPhoto ??= $this->weAskedForPhoto($existing, $message))) {
                        $this->attachPhotos($like, $photoIds);
                        $newCountSkipped++;
                        Log::info('RequestItemPersister: reply photo bound to the asked position', [
                            'email_message_id' => $message->id,
                            'request_item_id' => $like->id,
                            'name' => $item['name'] ?? null,
                        ]);

                        continue;
                    }
                    $finalConfidence = min($finalConfidence, 0.6);
                    $item['suggestion_reason'] ??= 'В заявке уже есть похожая: поз. '.$like->position.' «'.\Illuminate\Support\Str::limit((string) $like->parsed_name, 60, '…', true).'»';
                }
                // Позиция уже ведётся в другой открытой заявке клиента или клиент пишет «по второму запросу» — только
                // предложением менеджеру: скорее всего, это вопрос по той заявке, а не новая позиция этой.
                if ($others->isNotEmpty() && (($hit = ClientOtherRequests::itemIn($item, $others)) !== null || $refersOther)) {
                    $finalConfidence = min($finalConfidence, 0.5);
                    $hit ??= ClientOtherRequests::itemIn($item, $others, byName: true);
                    $ref = $hit['request'] ?? ClientOtherRequests::referenced($ownText, $others);
                    $item['suggestion_reason'] = $ref !== null
                        ? 'Похоже, это позиция из заявки '.$ref->internal_code.($ref->assignedUser ? ' ('.$ref->assignedUser->name.')' : '').' — клиент пишет о ней, а не добавляет сюда'
                        : 'Клиент пишет про другой свой запрос — проверьте, не оттуда ли позиция';
                }

                // Низкая уверенность — не выбрасываем молча, а предлагаем менеджеру: 17 ответов с 09.11 теряли так позиции,
                // 6 из них ушли в КП/счёт без позиции (MZ2026-01177 M04231, MZ2026-01218 M18392).
                if ($sim >= 0.999) {
                    // Тот же артикул уже есть в заявке — повтор (клиент процитировал позицию), не новая.
                    $newCountSkipped++;
                    $repeats[] = $item;
                    Log::info('RequestItemPersister: reply item skipped (same article already in request)', [
                        'email_message_id' => $message->id,
                        'article' => $item['article'] ?? null,
                    ]);

                    continue;
                }
                if ($finalConfidence < $suggestThreshold) {
                    Log::info('RequestItemPersister: reply item low confidence → suggestion', [
                        'email_message_id' => $message->id,
                        'article' => $item['article'] ?? null,
                        'confidence' => $finalConfidence,
                        'similarity_to_existing' => $sim,
                    ]);
                }
                if ($finalConfidence < $autoThreshold) {
                    $suggestionStatus = 'pending';
                    $newCountPending++;
                } else {
                    $newCountActive++;
                }
            } else {
                $newCountActive++;
            }

            $maxPosition++;
            // Трасса дедупа: дубли, схлопнутые dedupeWithinList в эту
            // позицию. Прокидывается через __merged_from (см.
            // RequestItemParsingService::dedupeWithinList). Менеджер видит
            // в UI «эта позиция собрана из строк ...».
            $mergedFrom = $item['__merged_from'] ?? null;
            if (is_array($mergedFrom) && empty($mergedFrom)) {
                $mergedFrom = null;
            }

            // Если dedupeWithinList склеил дубли — у победителя в
            // __qty_summed лежит сумма qty (собственный + qty съеденных).
            // Берём её приоритетно. Оригинал собственного qty победителя
            // фиксируем в merged_from[].qty_original_winner, чтобы UI мог
            // показать «было X + Y → стало Z».
            $qtyOriginalWinner = $item['qty'] ?? 1;
            $qtyToStore = $item['__qty_summed'] ?? $qtyOriginalWinner;
            if ($mergedFrom !== null) {
                foreach ($mergedFrom as &$mfEntry) {
                    if (! isset($mfEntry['qty_original_winner'])) {
                        $mfEntry['qty_original_winner'] = (string) $qtyOriginalWinner;
                    }
                }
                unset($mfEntry);
            }

            // Колонки varchar: модель бывает многословна (MZ2026-00706 — 20+ вариантов артикула
            // через запятую, 300+ символов) → insert падал и заявка оставалась без позиций.
            // Артикул режем по целым артикулам, полный список — в примечание.
            [$article, $articleOverflow] = $this->fitArticle($item['article'] ?? null);
            $note = $item['note'] ?? null;
            if ($articleOverflow !== null) {
                $note = trim(($note ? $note."\n" : '').'Артикулы (все): '.$articleOverflow);
            }

            $createdItem = RequestItem::create([
                'request_id' => $existing->id,
                'position' => $maxPosition,
                'parsed_name' => $this->fit($item['name'], 255),
                'parsed_brand' => $this->fit($this->sanitizeParsedBrand($item['brand'] ?? null), 255),
                'parsed_article' => $article,
                'parsed_qty' => $qtyToStore,
                'parsed_unit' => $this->fit($item['unit'] ?? 'шт.', 32),
                // Мерные позиции: вторая размерность (длина/масса/объём
                // на 1 единицу qty) — структурированно от ParseItemsPrompt v6.
                'parsed_length' => $item['length'] ?? null,
                'parsed_length_unit' => $this->fit($item['length_unit'] ?? null, 16),
                'category' => $this->fit($item['category'] ?? null, 64),
                'supplier_note' => $note,
                'data_source' => 'inbound_message',
                'image_attachment_id' => $item['email_attachment_id'] ?? null,
                'status' => 'parsed',
                // Pending suggestion → не активна, ждёт apply/reject менеджера.
                'is_active' => $suggestionStatus !== 'pending',
                'suggestion_status' => $suggestionStatus,
                'suggestion_confidence' => $finalConfidence,
                'suggestion_reason' => $suggestionStatus === 'pending' ? mb_substr((string) ($item['suggestion_reason'] ?? 'Не уверен, что это новая позиция'), 0, 300) : null,
                'suggestion_source_email_id' => $suggestionStatus !== null ? $message->id : null,
                // Провенанс позиция → письмо-источник: всегда реальное письмо,
                // из которого парсер извлёк позицию (в отличие от
                // suggestion_source_email_id, который только для pending). Драйвит
                // ручное разъединение заявки (RequestSplitService).
                'source_email_message_id' => $message->id,
                'parsing_merged_from' => $mergedFrom,
            ]);

            // Агрегируем сводку дедупа в requests.parsing_meta.dedup_dropped
            // для баннера на вкладке «Позиции» и backfill-репортинга.
            if ($mergedFrom !== null) {
                $this->appendParsingMetaDedup($existing, $createdItem->position, $mergedFrom);
            }
            $createdItems[] = [$createdItem, (array) ($item['email_attachment_ids'] ?? [])];
        }

        // Фото позиции: все, что разбор отнёс к ней (ракурсы, замеры, шильдик); не отнёс, а позиция в письме
        // одна — все фото письма.
        // Позиции, которые различаются только стороной/положением (гребёнка левая / правая / центральная):
        // по фото их не различить (MZ2026-03383: все 6 фото ушли к центральной) — только главное фото.
        $variantCounts = array_count_values(array_map(fn ($c) => self::withoutSide((string) $c[0]->parsed_name), $createdItems));
        foreach ($createdItems as [$createdItem, $photoIds]) {
            if (($variantCounts[self::withoutSide((string) $createdItem->parsed_name)] ?? 0) > 1) {
                continue;
            }
            if (count($photoIds) >= 2) {
                $this->bindPhotos($createdItem, $photoIds);
            } elseif (! $isReplyContext && count($createdItems) === 1) {
                $this->bindPhotos($createdItem, \App\Models\EmailAttachment::query()->where('email_message_id', $message->id)
                    ->bindablePhotos()->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all());
            }
        }

        // Audit для reply-парсинга: state_change с подсчётами, чтобы менеджер
        // видел в Activity «парсер из reply добавил/предложил/отклонил позиции».
        if ($isReplyContext && ($newCountActive + $newCountPending + $newCountSkipped) > 0) {
            try {
                \App\Models\RequestStateChange::create([
                    'request_id' => $existing->id,
                    'from_status' => $existing->status->value,
                    'to_status' => $existing->status->value,
                    'by_user_id' => null,
                    'event' => 'items_parsed_from_reply',
                    'comment' => sprintf(
                        'Парсер из ответа клиента: +%d, предложений %d, пропущено %d',
                        $newCountActive,
                        $newCountPending,
                        $newCountSkipped,
                    ),
                    'payload' => [
                        'email_message_id' => $message->id,
                        'items_added_active' => $newCountActive,
                        'items_added_pending' => $newCountPending,
                        'items_skipped_low_confidence' => $newCountSkipped,
                    ],
                ]);
            } catch (\Throwable $e) {
                Log::warning('RequestItemPersister: failed to record reply-parse audit', [
                    'request_id' => $existing->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // MOVE в INBOX/MZ/{Lastname} — при первом создании ИЛИ если письмо
        // ещё не маршрутизировано (backfill: Request создан старым AI-classify
        // pipeline до того, как добавили folder routing). Идемпотентность —
        // по проверке наличия «MZ» как имени подпапки в текущем пути.
        // Yandex IMAP использует «|» как разделитель, остальные «/» — учитываем
        // оба, иначе письма уже в MZ|Manager детектились как «нужно
        // route» и вызывали повторный IMAP MOVE.
        $routing = app(\App\Services\Mail\ManagerMailRoutingService::class);
        $needsRouting = $justCreated || ! $routing->isAlreadyRouted($message);

        // Phase 1.8d-pending fix: parser-driven activation. Если items
        // добавлены к существующему Pending-Request у которого письмо уже
        // лежит в /MZ/ (парсинг прошёл не сразу — retry / force-rebake),
        // $needsRouting=false → autoAssign не вызывался и Request оставался
        // Pending навсегда. Запускаем autoAssign явно при появлении новых
        // позиций у Pending-без-менеджера, независимо от папки.
        $needsAssign = ! $existing->assigned_user_id
            && count($filtered['new']) > 0
            && $existing->status === RequestStatus::Pending;

        if ($needsRouting || $needsAssign) {
            $wasUnassigned = ! $existing->assigned_user_id;
            $manager = $existing->assigned_user_id
                ? $existing->assignedUser
                : $this->assignment->autoAssign($existing);
            if ($manager && $needsRouting) {
                // Синхронно, на transient Yandex-flake — async retry с backoff
                // (без этого ~1 письмо из 200 застревало в INBOX, инцидент
                // 2026-05-22 email_message=2919 / M-2026-1487). Единый владелец
                // операции — ManagerMailRoutingService.
                $routing->routeOrRetry($message, $manager, 'persister');
            }
            // Phase 1.10: первый auto-assign записываем как initial-event
            // в request_state_changes (Pending → Assigned).
            if ($manager && $wasUnassigned) {
                try {
                    app(\App\Services\Request\RequestStateService::class)
                        ->recordSystemInitial(
                            $existing->fresh(),
                            $manager,
                            'Авто-распределение после парсинга позиций.',
                        );
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning(
                        'RequestItemPersister: failed to record system_initial state-change',
                        ['request_id' => $existing->id, 'error' => $e->getMessage()],
                    );
                }
            }
        }

        // Phase 2.0 KB: после persist + assign — асинхронный KB-резолв.
        // Дёргаем только если появились новые items (count('new') > 0). Job
        // сам разберётся с per-item статусом (idempotent через переписывание
        // quality_assessment_status). LLM-стоимость ~$0.05-0.10 на Request.
        if (count($filtered['new']) > 0) {
            \App\Jobs\Kb\ResolveKbJob::dispatch($existing->id);
        }

        // Phase 2.1 inheritance: если в source-message linker оставил
        // подозрение про closed_lost кандидата — async LLM-проверка
        // «это продолжение архивной заявки?». При confidence ≥ threshold
        // → RequestInheritanceService::linkChild. Шансов нет если позиций
        // нет (LLM не сможет сравнить), но job сам пропустит такие.
        $sourceMessage = $existing->emailMessage;
        $candidateHint = is_array($sourceMessage?->detected_artifacts ?? null)
            ? ($sourceMessage->detected_artifacts['inheritance_candidate_id'] ?? null)
            : null;
        if ($candidateHint !== null && $existing->inheritance_parent_id === null) {
            \App\Jobs\Request\CheckInheritanceJob::dispatch($existing->id);
        }

        // Phase 2 + 2026-05-19: clarifications от LLM делятся по confidence:
        //   high → применяем АВТОМАТИЧЕСКИ (parsed_article append + brand
        //          fill if empty) — без участия менеджера, тихо в фоне.
        //   low  → складываем в pending_clarifications (jsonb на Request),
        //          менеджер решит через UI (applyClarification / reject).
        // Правило безопасности: пустое / невалидное confidence = low.
        //
        // 2026-05-21: дополнительное правило для reparse исходного письма.
        // Если source_email_message_id совпадает с request.email_message_id,
        // то это НЕ reply от клиента, а просто более качественный разбор
        // того же первичного письма (после обновления промптов или ручного
        // request:reparse). Такие clarifications принудительно auto-apply
        // и перезаписывают brand даже если он не пуст — это улучшение
        // данных, не противоречие от клиента.
        $clarStoredCount = 0;
        $clarAutoApplied = 0;
        // «M00398 — 4 шт» при 2 шт в заявке: повтор артикула отсеян, но количество другое — менеджеру на решение.
        $pendingNow = is_array($existing->pending_clarifications) ? $existing->pending_clarifications : [];
        foreach (ClarificationEntry::qtyChanges($repeats, $existingItems, $message->id) as $qtyEntry) {
            if (! ClarificationEntry::alreadyPending($qtyEntry, $pendingNow)) {
                $clarifications[] = $qtyEntry;
            }
        }
        if (! empty($clarifications)) {
            $existing->load('items');
            $isReparseOfOriginal = $existing->email_message_id === $message->id;
            [$autoList, $pendingList] = $this->splitClarificationsByConfidence(
                $clarifications,
                $isReparseOfOriginal ? $message->id : null,
            );

            foreach ($autoList as $entry) {
                $isReparseEntry = $isReparseOfOriginal
                    && ($entry['source_email_message_id'] ?? null) === $message->id;
                if ($this->applyClarificationToItems($existing, $entry, $isReparseEntry)) {
                    $clarAutoApplied++;
                }
            }

            if (! empty($pendingList)) {
                $existingClar = is_array($existing->pending_clarifications)
                    ? $existing->pending_clarifications
                    : [];
                $merged = array_merge($existingClar, $pendingList);
                $existing->forceFill(['pending_clarifications' => $merged])->save();
                $clarStoredCount = count($pendingList);
            }
        }

        Log::info('RequestItemPersister: items persisted', [
            'email_message_id' => $message->id,
            'request_id' => $existing->id,
            'internal_code' => $existing->internal_code,
            'items_total' => count($items),
            'items_new' => count($filtered['new']),
            'items_dup' => $filtered['duplicates'],
            'clarifications_auto_applied' => $clarAutoApplied,
            'clarifications_pending' => $clarStoredCount,
            'just_created' => $justCreated,
        ]);

        // Пересчёт "возможных дублей" между активными позициями. После
        // dedupeWithinList в парсере остаются позиции, которые автоматически
        // схлопнуть нельзя (разные article'ы, или один с article, другой
        // без), но имеют близкое name — обычно это «PDF дал артикул, текст
        // тела повторил позицию без артикула». Менеджеру удобнее видеть
        // визуальный сигнал «возможно дубль #N» с одного взгляда, чем
        // самому сравнивать названия. Решение про слияние — за ним
        // (через UI «🔗 Это уточнение позиции»).
        try {
            $this->recomputePossibleDuplicates($existing);
        } catch (\Throwable $e) {
            Log::warning('RequestItemPersister: recomputePossibleDuplicates failed (non-fatal)', [
                'request_id' => $existing->id,
                'error' => $e->getMessage(),
            ]);
        }

        return [
            'request' => $existing->fresh(),
            'new' => count($filtered['new']),
            'dup' => $filtered['duplicates'],
            'just_created' => $justCreated,
            'clarifications' => $clarStoredCount,
        ];
    }

    /**
     * Пересчёт возможных дублей между активными позициями текущей Request.
     *
     * Логика: проходим по всем парам (i, j) активных items. Если name'ы
     * близки (lower-trim equal ИЛИ similar_text ≥ 85%), но автоматически
     * НЕ схлопнулись (разные article'ы / один null другой нет / разные
     * brand'ы) — записываем взаимную ссылку в quality_assessment_payload
     * каждой из двух позиций (`possible_duplicate_of` массив с id'шниками
     * и similarity).
     *
     * UI _position-card рендерит chip «⚠ возможно дубль #N» по этому
     * полю. Решение про слияние — менеджер через UI dropdown
     * «🔗 Это уточнение позиции».
     *
     * Идемпотентно: предыдущие записи `possible_duplicate_of` затираются
     * на каждом вызове (после reparse список items может измениться).
     */
    public function recomputePossibleDuplicates(Request $request): void
    {
        $items = $request->items()
            ->where('is_active', true)
            ->get(['id', 'parsed_name', 'parsed_article', 'parsed_brand', 'quality_assessment_payload']);

        if ($items->count() < 2) {
            // Нечего сравнивать — но сбросим у единственного, если там был хвост.
            foreach ($items as $it) {
                $payload = (array) ($it->quality_assessment_payload ?? []);
                if (isset($payload['possible_duplicate_of'])) {
                    unset($payload['possible_duplicate_of']);
                    $it->forceFill(['quality_assessment_payload' => $payload])->save();
                }
            }
            return;
        }

        // Map<item_id, array<int, {item_id, similarity}>>
        $duplicatesPerItem = [];

        $list = $items->values();
        $n = $list->count();
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $a = $list[$i];
                $b = $list[$j];
                $similarity = $this->possibleDuplicateSimilarity($a, $b);
                if ($similarity === null) {
                    continue;
                }
                $duplicatesPerItem[$a->id][] = [
                    'item_id' => $b->id,
                    'similarity' => $similarity,
                ];
                $duplicatesPerItem[$b->id][] = [
                    'item_id' => $a->id,
                    'similarity' => $similarity,
                ];
            }
        }

        foreach ($items as $it) {
            $payload = (array) ($it->quality_assessment_payload ?? []);
            $dups = $duplicatesPerItem[$it->id] ?? null;
            if ($dups === null) {
                if (isset($payload['possible_duplicate_of'])) {
                    unset($payload['possible_duplicate_of']);
                    $it->forceFill(['quality_assessment_payload' => $payload])->save();
                }
                continue;
            }
            $payload['possible_duplicate_of'] = array_values($dups);
            $it->forceFill(['quality_assessment_payload' => $payload])->save();
        }
    }

    /**
     * Похожесть двух items как кандидатов на «возможный дубль».
     *
     * Условия:
     *   - lower-trim name'ы совпадают, ИЛИ similar_text ≥ 85%;
     *   - И НЕ оба имеют одинаковые article (если оба совпадают — это бы
     *     dedupeWithinList схлопнул раньше; раз остались — qty/inv разные,
     *     это multi-invoice case, НЕ возможный дубль);
     *   - И НЕ совпадают brand'ы при разных article'ах (если бренды
     *     разные — это разные товары даже при похожем name).
     *
     * @return float|null similarity 0.0–1.0 или null если не дубль.
     */
    private function possibleDuplicateSimilarity(\App\Models\RequestItem $a, \App\Models\RequestItem $b): ?float
    {
        $aName = mb_strtolower(trim((string) $a->parsed_name));
        $bName = mb_strtolower(trim((string) $b->parsed_name));
        if ($aName === '' || $bName === '') {
            return null;
        }

        $aArt = $this->normalizeArticleKey((string) $a->parsed_article);
        $bArt = $this->normalizeArticleKey((string) $b->parsed_article);

        // Оба с одинаковым article — это multi-invoice / разный qty случай,
        // не «возможный дубль» (намеренно сохранено dedupeWithinList).
        if ($aArt !== '' && $bArt !== '' && $aArt === $bArt) {
            return null;
        }

        // Разные ненулевые brand'ы при разных article'ах — точно разные товары.
        $aBrand = mb_strtolower(trim((string) $a->parsed_brand));
        $bBrand = mb_strtolower(trim((string) $b->parsed_brand));
        if ($aBrand !== '' && $bBrand !== '' && $aBrand !== $bBrand) {
            return null;
        }

        // Имена-«близнецы», различающиеся только числом/символом, — это
        // РАЗНЫЕ товары, а не дубли. Классика для лифтовых кнопок приказа:
        // «Кнопка приказа с символом 1» vs «…с символом 4» дают similar_text
        // ~99%, хотя это кнопки разных этажей. similar_text посимвольный —
        // он «не замечает» именно тот токен, что и различает позиции.
        // Если наборы числовых токенов (со знаком, чтобы -1 ≠ 1) различаются —
        // это не возможный дубль. Тот же принцип, что в isDuplicate
        // (3RT2026 ≠ 3RT2025 даже при 95% похожести имён).
        if ($this->numericTokens($aName) !== $this->numericTokens($bName)) {
            return null;
        }

        // Name match.
        if ($aName === $bName) {
            return 1.0;
        }
        similar_text($aName, $bName, $pct);
        if ($pct >= 85.0) {
            return round($pct / 100.0, 2);
        }
        return null;
    }

    /** Наши house-brand'ы / имена компании — НЕ бренд клиентской позиции. */
    /**
     * Санитизация parsed_brand: если в бренд просочился наш собственный
     * house-brand «Мой ЗиП» — это НЕ OEM-бренд клиентской позиции, обнуляем.
     * Основной источник такого бренда — каталожный матч (см. HouseBrand и
     * CatalogResolutionService::applyCatalogToItem), здесь — страховка на
     * входе парсера. Общий фильтр в {@see \App\Support\HouseBrand}.
     */
    /**
     * Привязать к позиции несколько фото (MZ2026-03414: ролик снят с торца и четырежды со штангенциркулем, а
     * привязалось одно фото — замеры в подсказках не видны). Только фото писем этой заявки; главное — выбранное
     * разбором, иначе первое. Уже привязанные вручную не трогаем.
     *
     * @param  list<int>  $ids
     */
    private function bindPhotos(RequestItem $item, array $ids): void
    {
        try {
            $messageIds = $item->request?->photoSourceMessageIds() ?? [];
            $valid = $messageIds === [] ? [] : \App\Models\EmailAttachment::query()->whereIn('email_message_id', $messageIds)
                ->bindablePhotos()->whereIn('id', $ids)->pluck('id')->map(fn ($v) => (int) $v)->all();
            $ids = array_values(array_filter(array_unique(array_map('intval', $ids)), fn ($id) => in_array($id, $valid, true)));
            if (count($ids) < 2 || $item->photos()->exists()) {
                return;
            }
            $main = in_array((int) $item->image_attachment_id, $ids, true) ? (int) $item->image_attachment_id : $ids[0];
            $sync = [];
            foreach ($ids as $i => $aid) {
                $sync[$aid] = ['is_main' => $aid === $main, 'sort_order' => $i];
            }
            $item->photos()->sync($sync);
            if ((int) $item->image_attachment_id !== $main) {
                $item->update(['image_attachment_id' => $main]);
            }
        } catch (\Throwable $e) {
            Log::warning('RequestItemPersister: binding item photos failed', ['request_item_id' => $item->id, 'error' => $e->getMessage()]);
        }
    }

    /** @return list<int> фото, из которых разбор взял позицию */
    public static function photoIdsOf(array $item): array
    {
        return array_values(array_unique(array_filter(array_map('intval', array_merge([$item['email_attachment_id'] ?? null], (array) ($item['email_attachment_ids'] ?? []))))));
    }

    /** Наш текст просит фото / снимок: «прошу его фото», «пришлите фотографию шильдика», «сфотографируйте». */
    public static function asksForPhoto(string $text): bool
    {
        return preg_match('/(?<!\p{L})(?:фот(?:о|ки|ку|ографи\p{L}*)|сфотограф\p{L}*|сним(?:ок|ки|ка))(?!\p{L})/iu', $text) === 1;
    }

    /** Наше последнее письмо клиенту перед этим ответом просило фото. */
    private function weAskedForPhoto(Request $request, EmailMessage $reply): bool
    {
        try {
            $ours = EmailMessage::query()
                ->where('related_request_id', $request->id)
                ->where('direction', \App\Enums\MailDirection::Outbound->value)
                ->where('is_draft', false)
                ->where('id', '<', $reply->id)
                ->when($reply->sent_at, fn ($q) => $q->where('sent_at', '<=', $reply->sent_at))
                ->orderByDesc('sent_at')
                ->orderByDesc('id')
                ->first();

            return $ours !== null && self::asksForPhoto(app(\App\Services\Mail\EmailTextCleanerService::class)->clientOwnText($ours));
        } catch (\Throwable $e) {
            Log::warning('RequestItemPersister: photo request check failed', ['request_id' => $request->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** Фото ответа — к позиции, если у неё своих ещё нет. */
    private function attachPhotos(RequestItem $item, array $ids): void
    {
        if ($item->image_attachment_id !== null || $item->photos()->exists()) {
            return;
        }
        if (count($ids) >= 2) {
            $this->bindPhotos($item, $ids);

            return;
        }
        try {
            $ok = \App\Models\EmailAttachment::query()->whereIn('email_message_id', $item->request?->photoSourceMessageIds() ?? [])
                ->bindablePhotos()->whereKey($ids[0])->exists();
            if ($ok) {
                $item->update(['image_attachment_id' => $ids[0]]);
            }
        } catch (\Throwable $e) {
            Log::warning('RequestItemPersister: binding reply photo failed', ['request_item_id' => $item->id, 'error' => $e->getMessage()]);
        }
    }

    /** Название без слов стороны и положения: «Гребенка левая» и «Гребенка правая» — одна деталь в вариантах. */
    public static function withoutSide(string $name): string
    {
        $name = mb_strtolower($name);
        $name = (string) preg_replace('/(?<!\p{L})(?:лев|прав|центральн|средн|верхн|нижн|передн|задн|внутренн|наружн)\p{L}*/u', '', $name);

        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }
    private function sanitizeParsedBrand(?string $brand): ?string
    {
        return \App\Support\HouseBrand::filter($brand);
    }

    /** Строка в размер varchar-колонки (null/пусто — как есть). */
    private function fit(?string $value, int $max): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $max);
    }

    /**
     * Артикул в 255 символов по целым артикулам (разделители `,` `;`).
     *
     * @return array{0: ?string, 1: ?string} [что влезло, полный список — если не влез]
     */
    private function fitArticle(?string $article, int $max = 255): array
    {
        $article = $article === null ? null : trim($article);
        if ($article === null || $article === '' || mb_strlen($article) <= $max) {
            return [$article === '' ? null : $article, null];
        }
        $kept = '';
        foreach (preg_split('/\s*[,;]\s*/u', $article, -1, PREG_SPLIT_NO_EMPTY) as $part) {
            $next = $kept === '' ? $part : $kept.', '.$part;
            if (mb_strlen($next) > $max) {
                break;
            }
            $kept = $next;
        }

        return [$kept !== '' ? $kept : mb_substr($article, 0, $max), $article];
    }

    private function normalizeArticleKey(string $article): string
    {
        return preg_replace('/[\s\-_.\/]/u', '', mb_strtoupper(trim($article))) ?? '';
    }

    /**
     * Отсортированный набор числовых токенов имени (со знаком):
     * «…с символом -1» → ['-1'], «Кабель 3x2.5» → ['2', '3', '5'].
     *
     * Служит дискриминатором в possibleDuplicateSimilarity: позиции, чьи
     * наборы номеров различаются, — разные товары, даже если посимвольная
     * похожесть имени высокая. Знак сохраняем (-1 этаж ≠ 1 этаж).
     *
     * @return list<string>
     */
    private function numericTokens(string $name): array
    {
        preg_match_all('/-?\d+/u', $name, $m);
        $tokens = $m[0] ?? [];
        sort($tokens, SORT_STRING);

        return $tokens;
    }

    /**
     * Аппендит записи о схлопнутых дублях в requests.parsing_meta.dedup_dropped.
     *
     * Каждая запись содержит позицию-победителя и описание съеденного дубля
     * (source, name, article, qty, reason). UI вкладки «Позиции» рендерит
     * на их основе баннер «N позиций было схлопнуто как дубли — показать».
     *
     * @param  list<array{source: ?string, name: string, article: ?string, qty: string, reason: string, dedup_key: string}>  $mergedFrom
     */
    private function appendParsingMetaDedup(Request $request, int $winnerPosition, array $mergedFrom): void
    {
        try {
            $meta = $request->parsing_meta ?? [];
            $dropped = $meta['dedup_dropped'] ?? [];
            $nowIso = now()->toIso8601String();

            foreach ($mergedFrom as $entry) {
                $dropped[] = [
                    'source' => $entry['source'] ?? null,
                    'name' => $entry['name'] ?? '',
                    'article' => $entry['article'] ?? null,
                    'qty' => $entry['qty'] ?? '',
                    'reason' => $entry['reason'] ?? 'same_normalized_article_inv',
                    'dedup_key' => $entry['dedup_key'] ?? null,
                    'merged_into_position' => $winnerPosition,
                    // qty_summed_into — итоговый qty победителя после слияния
                    // (учитывает все merged_from). qty_original_winner — qty
                    // победителя ДО слияния. Используются UI: «было X+Y → стало Z».
                    'qty_summed_into' => $entry['qty_summed_into'] ?? null,
                    'qty_original_winner' => $entry['qty_original_winner'] ?? null,
                    'at' => $nowIso,
                ];
            }

            $meta['dedup_dropped'] = $dropped;
            $request->parsing_meta = $meta;
            $request->save();
        } catch (\Throwable $e) {
            Log::warning('RequestItemPersister: failed to append parsing_meta dedup', [
                'request_id' => $request->id,
                'winner_position' => $winnerPosition,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Вид товара (первое слово названия, по основе) уже есть среди активных позиций: «Пульт управления» и
     * «Пульт ревизии эскалатора», «Шкив» и «Шкив зубчатый».
     */
    public static function sameKindExists(string $name, \Illuminate\Support\Collection $existingItems): bool
    {
        return self::sameKindOf($name, $existingItems) !== null;
    }

    /** Первая активная позиция того же вида (см. sameKindExists) или null. */
    public static function sameKindOf(string $name, \Illuminate\Support\Collection $existingItems): ?object
    {
        $first = fn (string $s) => (string) (preg_split('/[^\p{L}]+/u', mb_strtolower(trim($s)), -1, PREG_SPLIT_NO_EMPTY)[0] ?? '');
        $kind = $first($name);
        if (mb_strlen($kind) < 4) {
            return null;
        }
        // Одна основа: первые 5 букв совпадают или короткое слово — начало длинного («шкив» / «шкивы»).
        $same = fn (string $a, string $b) => mb_strlen($b) >= 4
            && (mb_substr($a, 0, 5) === mb_substr($b, 0, 5) || str_starts_with($a, $b) || str_starts_with($b, $a));

        return $existingItems->first(fn ($e) => $e->is_active && $same($kind, $first((string) $e->parsed_name)));
    }

    /**
     * Максимальная похожесть нового article на articles существующих
     * активных позиций (Levenshtein normalized 0..1).
     */
    private function bestArticleSimilarity(string $newArticle, \Illuminate\Support\Collection $existingItems): float
    {
        $a = mb_strtolower(trim($newArticle));
        if ($a === '') {
            return 0.0;
        }
        // Наши M-артикулы и коды Liftway (LW-…) либо совпадают, либо нет: «M04231» и «M04213» по расстоянию
        // редактирования «похожи», но это разные товары.
        $codes = fn (string $s) => preg_match_all('/(?<![\p{L}\p{N}])(?:m\d{4,6}|lw-\d+)(?![\p{L}\p{N}])/u', $s, $m) ? array_values(array_unique($m[0])) : [];
        $mine = $codes($a);
        if ($mine !== []) {
            foreach ($existingItems as $ex) {
                if ($ex->is_active && array_intersect($mine, $codes(mb_strtolower((string) $ex->parsed_article))) !== []) {
                    return 1.0;
                }
            }

            return 0.0;
        }

        $best = 0.0;
        foreach ($existingItems as $ex) {
            if (! $ex->is_active) {
                continue;
            }
            $b = mb_strtolower(trim((string) $ex->parsed_article));
            if ($b === '') {
                continue;
            }
            $len = max(mb_strlen($a), mb_strlen($b));
            if ($len === 0) {
                continue;
            }
            // levenshtein — ASCII-only; для не-ASCII (кириллица в article)
            // graceful fallback на substring-match через similar_text.
            if (preg_match('/^[\x20-\x7E]+$/', $a . $b)) {
                $dist = levenshtein($a, $b);
                $sim = 1.0 - ($dist / $len);
            } else {
                similar_text($a, $b, $pct);
                $sim = $pct / 100.0;
            }
            if ($sim > $best) {
                $best = $sim;
            }
        }

        return $best;
    }

    /**
     * Split clarifications array by `confidence` field into two lists:
     * [highConfidenceList, lowConfidenceList]. Невалидное / отсутствующее
     * поле трактуется как 'low' (безопаснее).
     *
     * @param  list<array<string, mixed>>  $clarifications
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function splitClarificationsByConfidence(
        array $clarifications,
        ?int $reparseSourceMessageId = null,
    ): array {
        $high = [];
        $low = [];
        foreach ($clarifications as $c) {
            $isReparseOfOriginal = $reparseSourceMessageId !== null
                && ($c['source_email_message_id'] ?? null) === $reparseSourceMessageId;
            if ($isReparseOfOriginal || ($c['confidence'] ?? null) === 'high') {
                // Reparse того же исходного письма всегда auto-apply
                // (это серверный upgrade данных, не уточнение от клиента).
                $high[] = $c;
            } else {
                $low[] = $c;
            }
        }

        return [$high, $low];
    }

    /**
     * Тихое авто-применение high-confidence clarification к существующему
     * item: дописать additional_article в parsed_article (через запятую,
     * с проверкой дубля) + (опц.) заполнить parsed_brand если он пуст.
     *
     * Логика повторяет Detail::mutateClarification(apply: true), но без
     * UI / auth / redirect — это серверный фоновый процесс при парсинге
     * reply'я.
     *
     * @return bool true если item реально изменился (что-то добавили).
     */
    private function applyClarificationToItems(Request $request, array $entry, bool $isReparseOfOriginal = false): bool
    {
        $targetPos = (int) ($entry['target_position'] ?? 0);
        if ($targetPos <= 0) {
            return false;
        }
        $item = $request->items->firstWhere('position', $targetPos);
        if ($item === null) {
            Log::warning('RequestItemPersister: auto-clarification skipped — target position missing', [
                'request_id' => $request->id,
                'target_position' => $targetPos,
            ]);

            return false;
        }

        $addArt = $entry['additional_article'] ?? null;
        $addBrand = $entry['additional_brand'] ?? null;
        $refinedName = $entry['refined_name'] ?? null;
        $dirty = false;

        if (is_string($addArt) && $addArt !== '') {
            $existingArt = (string) ($item->parsed_article ?? '');
            if (! $this->articleAlreadyPresent($existingArt, $addArt)) {
                $item->parsed_article = $existingArt === ''
                    ? $addArt
                    : $existingArt . ', ' . $addArt;
                $dirty = true;
            }
        }
        $addBrand = $this->sanitizeParsedBrand(is_string($addBrand) ? $addBrand : null) ?? '';
        if ($addBrand !== '') {
            // Reply от клиента: brand заполняем только если он был пуст
            //   (не затираем то, что менеджер мог уже подтвердить).
            // Reparse того же исходного письма: перезаписываем brand если
            //   значение отличается — это улучшение от лучшей LLM, не
            //   противоречие, менеджеру оверрайдить нечего.
            $shouldWrite = empty($item->parsed_brand)
                || ($isReparseOfOriginal && trim((string) $item->parsed_brand) !== trim($addBrand));
            if ($shouldWrite) {
                $item->parsed_brand = $addBrand;
                $dirty = true;
            }
        }
        // 2026-05-21: refined_name — обновлённое имя позиции, в которое
        // LLM объединила существующее имя и уточнение из reply
        // («масленка, направляющая 16 мм» + «масленка на противовесе» →
        // «Масленка для башмака противовеса, направляющая 16 мм»).
        if (is_string($refinedName) && trim($refinedName) !== '') {
            $current = trim((string) ($item->parsed_name ?? ''));
            $refined = trim($refinedName);
            if (mb_strtolower($refined) !== mb_strtolower($current)) {
                $item->parsed_name = $refined;
                $dirty = true;
            }
        }
        if ($dirty) {
            $item->save();
            Log::info('RequestItemPersister: clarification auto-applied', [
                'request_id' => $request->id,
                'item_id' => $item->id,
                'target_position' => $targetPos,
                'added_article' => $addArt,
                'added_brand' => $addBrand,
                'refined_name' => $refinedName,
                'is_reparse_of_original' => $isReparseOfOriginal,
                'source_email_message_id' => $entry['source_email_message_id'] ?? null,
                'reasoning' => $entry['reasoning'] ?? null,
            ]);
            if (is_string($addArt) && $addArt !== '') {
                self::rematchCatalog($item);
            }
        }

        return $dirty;
    }

    /**
     * Уточнение дописало артикул — подбор каталога заново (CatalogResolutionService::rematchAfterArticleAdded).
     * Сбой подбора не мешает уточнению.
     */
    public static function rematchCatalog(RequestItem $item): void
    {
        try {
            app(\App\Services\Catalog\CatalogResolutionService::class)->rematchAfterArticleAdded($item->fresh() ?? $item);
        } catch (\Throwable $e) {
            Log::warning('RequestItemPersister: catalog rematch after clarification failed (non-fatal)', [
                'item_id' => $item->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Дублирует логику Detail::articleAlreadyPresent один-в-один: норм =
     * UPPERCASE + удалить пробелы/-/_/./slash, сравнение поэлементное
     * через запятую. Нужно чтобы auto- и manual-применение не расходились.
     */
    private function articleAlreadyPresent(string $existing, string $candidate): bool
    {
        $norm = fn (string $s) => preg_replace('/[\s\-_.\/]/', '', mb_strtoupper(trim($s)));
        $candidateNorm = $norm($candidate);
        if ($candidateNorm === '') {
            return true;
        }
        foreach (preg_split('/\s*,\s*/', $existing) as $part) {
            if ($norm((string) $part) === $candidateNorm) {
                return true;
            }
        }

        return false;
    }
}
