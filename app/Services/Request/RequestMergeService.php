<?php

namespace App\Services\Request;

use App\Enums\ClosedLostReason;
use App\Enums\RequestActivityType;
use App\Enums\RequestStatus;
use App\Enums\Role as RoleEnum;
use App\Models\ClarificationBatch;
use App\Models\EmailMessage;
use App\Models\Invoice;
use App\Models\OutboundQuote;
use App\Models\Quotation;
use App\Models\Request;
use App\Models\RequestItem;
use App\Models\RequestStateChange;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Слияние заявок-дубликатов (Phase merge).
 *
 * Когда менеджер обнаруживает, что у одного клиента две заявки про одно
 * и то же (например, рассылка партнёра на 2+ наших адресов создала
 * параллельные Request — кейс LZ-REQ-1208), он сливает loser в winner.
 *
 *   - Все email_messages → winner (треды объединяются).
 *   - RequestItem'ы → winner с дедупликацией по (parsed_article + parsed_name)
 *     normalized: повторы пропускаются, уникальные копируются.
 *   - ClarificationBatch'и → winner (переписка по уточнениям сохраняется).
 *   - Loser закрывается closed_lost с reason=duplicate, comment=«Слита с M-NNNN»,
 *     поле merged_into_id указывает на winner, merged_at = now.
 *   - state_changes в обеих заявках для audit (`merge_from` / `merged_into`).
 *
 * Правила слияния:
 *   - winner живой: не Paused/ClosedWon/ClosedLost/Pending/Paid;
 *   - loser: closed_lost МОЖНО (типовой дубль уже закрыт), нельзя
 *     Paused/ClosedWon/Pending/Paid;
 *   - client_email совпадают (case-insensitive) — ЛИБО режим
 *     $allowCrossClient («другой e-mail отправителя»: тот же клиент пишет
 *     с другого ящика), который доступен ТОЛЬКО РОП/директору/админу;
 *   - $by — owner/acting winner-а ИЛИ privileged;
 *   - $by — owner/acting loser-а ИЛИ privileged.
 *
 * Не перемещаются: subject, client_email, assigned_user_id (winner сохраняет
 * свой). История state_changes loser-а остаётся в loser-е (как audit).
 */
class RequestMergeService
{
    public function __construct(
        private readonly AttentionService $attention,
        private readonly RequestActivityService $activity,
    ) {
    }

    /**
     * Winner должен быть живым: сливать В закрытую/оплаченную/замороженную
     * заявку нечего.
     */
    private const WINNER_SILENT_STATUSES = [
        RequestStatus::Paused,
        RequestStatus::ClosedWon,
        RequestStatus::ClosedLost,
        RequestStatus::Pending,
        RequestStatus::Paid,
    ];

    /**
     * Loser: `closed_lost` РАЗРЕШЁН — типовой дубль часто уже закрыт
     * (авто-закрытие или менеджер закрыл руками), и его как раз надо свернуть
     * в основную заявку (кейс M-2026-8787 → M-2026-8762). `closed_won` и
     * `paid` остаются под запретом: там состоявшаяся сделка и деньги — прятать
     * её внутрь другой заявки нельзя.
     */
    private const LOSER_SILENT_STATUSES = [
        RequestStatus::Paused,
        RequestStatus::ClosedWon,
        RequestStatus::Pending,
        RequestStatus::Paid,
    ];

    /**
     * Provee a slied loser у winner. Возвращает stats.
     *
     * @return array{items_added: int, items_skipped: int, emails_moved: int, batches_moved: int}
     */
    public function merge(Request $winner, Request $loser, User $by, bool $allowCrossClient = false): array
    {
        $this->validate($winner, $loser, $by, $allowCrossClient);
        // До транзакции (вызов модели): какие позиции loser — та же позиция winner.
        $sameAs = $this->sameAsWinner($winner, $loser);

        return DB::transaction(function () use ($winner, $loser, $by, $sameAs) {
            // 1. Перенос email_messages.
            $emailsMoved = EmailMessage::query()
                ->where('related_request_id', $loser->id)
                ->update(['related_request_id' => $winner->id]);

            // 2. Перенос items с дедупликацией.
            [$itemsAdded, $itemsSkipped] = $this->mergeItems($winner, $loser, $sameAs);

            // 3. Перенос ClarificationBatch'ей.
            $batchesMoved = ClarificationBatch::query()
                ->where('request_id', $loser->id)
                ->update(['request_id' => $winner->id]);

            // 3b. Перенос распознанных КП/счетов на winner. Без этого КП/счёт,
            // распознанный ДО слияния, оставался на loser → пропадал из карточки
            // winner (КП/Счёт-вкладки фильтруют по request_id). Кейс: КП 361648
            // на M-2026-8953 → слита в M-2026-8947, КП «пропал».
            $outboundQuotesMoved = OutboundQuote::query()
                ->where('request_id', $loser->id)
                ->update(['request_id' => $winner->id]);
            $quotationsMoved = Quotation::query()
                ->where('request_id', $loser->id)
                ->update(['request_id' => $winner->id]);
            $invoicesMoved = Invoice::query()
                ->where('request_id', $loser->id)
                ->update(['request_id' => $winner->id]);

            // 4. Audit в обоих.
            $stats = [
                'items_added' => $itemsAdded,
                'items_skipped' => $itemsSkipped,
                'emails_moved' => $emailsMoved,
                'batches_moved' => $batchesMoved,
                'outbound_quotes_moved' => $outboundQuotesMoved,
                'quotations_moved' => $quotationsMoved,
                'invoices_moved' => $invoicesMoved,
            ];

            RequestStateChange::create([
                'request_id' => $winner->id,
                'from_status' => $winner->status->value,
                'to_status' => $winner->status->value,
                'by_user_id' => $by->id,
                'event' => 'merge_from',
                'comment' => sprintf('Объединена заявка %s', $loser->internal_code),
                'payload' => array_merge($stats, [
                    'merged_from_id' => $loser->id,
                    'merged_from_internal_code' => $loser->internal_code,
                ]),
            ]);

            RequestStateChange::create([
                'request_id' => $loser->id,
                'from_status' => $loser->status->value,
                'to_status' => RequestStatus::ClosedLost->value,
                'by_user_id' => $by->id,
                'event' => 'merged_into',
                'comment' => sprintf('Объединена с %s', $winner->internal_code),
                'payload' => array_merge($stats, [
                    'merged_into_id' => $winner->id,
                    'merged_into_internal_code' => $winner->internal_code,
                    'closed_lost_reason' => ClosedLostReason::Duplicate->value,
                ]),
            ]);

            // 5. Loser: closed_lost + merged_into_id.
            $loser->status = RequestStatus::ClosedLost;
            $loser->closed_at = now();
            $loser->closed_lost_reason = ClosedLostReason::Duplicate->value;
            $loser->closed_lost_comment = sprintf('Объединена с %s', $winner->internal_code);
            $loser->merged_into_id = $winner->id;
            $loser->merged_at = now();
            $loser->save();
            $this->attention->clear($loser);

            // 6. Winner — поднимаем activity timestamp, тип StatusChange
            // (новости в заявке, но reason attention не меняется).
            $this->activity->touch($winner, RequestActivityType::StatusChange);
            // Похожие позиции после слияния — пометка «возможно дубль» (как после разбора письма).
            try {
                app(RequestItemPersister::class)->recomputePossibleDuplicates($winner);
            } catch (\Throwable $e) {
                Log::warning('RequestMergeService: duplicate check failed (non-fatal)', ['winner_id' => $winner->id, 'error' => $e->getMessage()]);
            }

            Log::info('RequestMergeService: merged', [
                'winner_id' => $winner->id,
                'loser_id' => $loser->id,
                'by_user_id' => $by->id,
                'stats' => $stats,
            ]);

            return $stats;
        });
    }

    /**
     * Превью слияния — что будет перенесено. Не меняет БД.
     *
     * @return array{items_to_add: int, items_to_skip: int, emails_to_move: int, batches_to_move: int, conflicts: array<int, string>, cross_client: bool}
     */
    public function preview(Request $winner, Request $loser, bool $allowCrossClient = false): array
    {
        $loserItems = RequestItem::query()
            ->where('request_id', $loser->id)
            ->where('is_active', true)
            ->get(['id', 'parsed_article', 'parsed_name']);

        $winnerKeys = $this->buildItemKeySet($winner);
        $toAdd = 0;
        $toSkip = 0;
        foreach ($loserItems as $it) {
            $key = $this->itemKey($it->parsed_article, $it->parsed_name);
            if ($key === '' || ! isset($winnerKeys[$key])) {
                $toAdd++;
            } else {
                $toSkip++;
            }
        }

        $emailsCount = EmailMessage::query()->where('related_request_id', $loser->id)->count();
        $batchesCount = ClarificationBatch::query()->where('request_id', $loser->id)->count();

        return [
            'items_to_add' => $toAdd,
            'items_to_skip' => $toSkip,
            'emails_to_move' => $emailsCount,
            'batches_to_move' => $batchesCount,
            'conflicts' => $this->checkConflicts($winner, $loser, $allowCrossClient),
            'cross_client' => $this->isCrossClient($winner, $loser),
        ];
    }

    /**
     * Заявки разных отправителей — тот же реальный клиент пишет с другого
     * ящика (кейс: счёт запросили с почты А, обновить его просят с почты Б).
     */
    public function isCrossClient(Request $winner, Request $loser): bool
    {
        $w = mb_strtolower(trim((string) $winner->client_email));
        $l = mb_strtolower(trim((string) $loser->client_email));

        return $w !== '' && $l !== '' && $w !== $l;
    }

    /**
     * @param  bool  $allowCrossClient  разрешить разные client_email (режим
     *                                  «другой e-mail отправителя»; доступен
     *                                  только РОП/директору/админу — см. validate)
     * @return array<int, string>  Список нарушенных правил.
     */
    private function checkConflicts(Request $winner, Request $loser, bool $allowCrossClient = false): array
    {
        $errors = [];
        if ($winner->id === $loser->id) {
            $errors[] = 'Нельзя слить заявку саму с собой.';
        }
        // Гард против цикла/цепочки слияний: winner должен быть КОНЕЧНОЙ заявкой
        // (не слитой сам). Если winner уже слит куда-то — слияние loser в него
        // создало бы цикл (A→B при уже существующем B→A, кейс M-2026-10755↔8001:
        // КП зависли на дубле, обе заявки указывали друг на друга) или цепочку.
        // Сливать нужно в конечного победителя.
        if ($winner->merged_into_id !== null) {
            $target = Request::find($winner->merged_into_id);
            $errors[] = sprintf(
                'Заявка %s сама уже слита в %s — сливать в неё нельзя (иначе цикл/цепочка). Сливайте в конечную заявку.',
                $winner->internal_code,
                $target?->internal_code ?? ('#' . $winner->merged_into_id),
            );
        }
        if (in_array($winner->status, self::WINNER_SILENT_STATUSES, true)) {
            $errors[] = sprintf('Заявка %s в статусе «%s» — в неё нельзя сливать.', $winner->internal_code, $winner->status->label());
        }
        if (in_array($loser->status, self::LOSER_SILENT_STATUSES, true)) {
            $errors[] = sprintf('Заявку %s в статусе «%s» нельзя вложить.', $loser->internal_code, $loser->status->label());
        }
        $w = mb_strtolower(trim((string) $winner->client_email));
        $l = mb_strtolower(trim((string) $loser->client_email));
        if ($w === '' || $l === '') {
            $errors[] = 'У одной из заявок не указан e-mail клиента.';
        } elseif ($w !== $l && ! $allowCrossClient) {
            $errors[] = 'Слияние доступно только для заявок одного клиента (client_email должны совпадать).';
        }

        return $errors;
    }

    private function validate(Request $winner, Request $loser, User $by, bool $allowCrossClient = false): void
    {
        $errors = $this->checkConflicts($winner, $loser, $allowCrossClient);
        if ($errors !== []) {
            throw new \DomainException(implode(' ', $errors));
        }

        $privileged = $by->hasAnyRole([
            RoleEnum::HeadOfSales->value,
            RoleEnum::Director->value,
            RoleEnum::Admin->value,
        ]);

        // Кросс-почтовое слияние — риск склеить двух РАЗНЫХ заказчиков, поэтому
        // доступно только РОП/директору/админу (решение заказчика 2026-07-17).
        if ($this->isCrossClient($winner, $loser) && ! $privileged) {
            throw new \DomainException(
                'Слить заявки с разными e-mail клиента может только РОП, директор или администратор.'
            );
        }

        if ($privileged) {
            return;
        }
        if ($by->hasRole(RoleEnum::Secretary->value)) {
            throw new \DomainException('Секретарь только просматривает заявки.');
        }
        if (! $winner->isAccessibleBy($by)) {
            throw new \DomainException(sprintf('Winner %s не доступна вам.', $winner->internal_code));
        }
        if (! $loser->isAccessibleBy($by)) {
            throw new \DomainException(sprintf('Loser %s не доступна вам.', $loser->internal_code));
        }
    }

    /**
     * Копирует уникальные item'ы loser-а в winner. Дедупликация по
     * normalized (article, name).
     *
     * @return array{0: int, 1: int}  [added, skipped]
     */
    private function mergeItems(Request $winner, Request $loser, array $sameAs = []): array
    {
        $winnerItems = RequestItem::query()->where('request_id', $winner->id)->where('is_active', true)->get(['id', 'position', 'parsed_name'])->keyBy('position');
        $pending = [];
        $winnerKeys = $this->buildItemKeySet($winner);
        $maxPosition = (int) (RequestItem::query()
            ->where('request_id', $winner->id)
            ->where('is_active', true)
            ->max('position') ?? 0);

        $loserItems = RequestItem::query()
            ->where('request_id', $loser->id)
            ->where('is_active', true)
            ->orderBy('position')
            ->get();

        $added = 0;
        $skipped = 0;

        foreach ($loserItems as $src) {
            $key = $this->itemKey($src->parsed_article, $src->parsed_name);
            if ($key !== '' && isset($winnerKeys[$key])) {
                $skipped++;
                continue;
            }
            // Та же позиция winner (письмо loser — ответ на наш вопрос: фото, подсветка, другой артикул): не новой
            // строкой, а фото — к ней, данные — уточнением на решение менеджера (MZ2026-03771: «кнопка 10128505» и
            // по фото «кнопка с подсветкой красной WP.108-05R1» стали двумя позициями).
            $same = $sameAs[$src->id] ?? null;
            if ($same !== null && ($same['kind'] ?? 'same') === 'same' && ($target = $winnerItems->get($same['position'])) !== null) {
                $this->copyPhotos((int) $src->id, (int) $target->id);
                if ($same['entry'] !== null) {
                    $pending[] = $same['entry'];
                }
                $src->is_active = false;
                $src->save();
                $skipped++;
                continue;
            }
            // Replicate как новую строку у winner-а. Используем replicate(),
            // потом подменяем request_id и position. RequestItemObserver
            // дёрнет touch на winner — это норм.
            $copy = $src->replicate();
            $copy->request_id = $winner->id;
            $copy->position = ++$maxPosition;
            // Похожа на позицию winner, но артикул или количество другие (MZ2026-03771: WP.108-05R1 с фото и 10128505 из
            // текста) — не второй строкой, а предложением менеджеру, как строка ответа клиента; фото — и к той позиции.
            $similarTo = $same !== null && ($same['kind'] ?? null) === 'similar' ? $winnerItems->get($same['position']) : null;
            if ($similarTo !== null) {
                $copy->is_active = false;
                $copy->suggestion_status = 'pending';
                $copy->suggestion_confidence = 0.6;
                $copy->suggestion_reason = mb_substr('Похоже на поз. '.$same['position'].' «'.\Illuminate\Support\Str::limit((string) $similarTo->parsed_name, 60, '…', true).'», но артикул или количество другие', 0, 300);
                $copy->suggestion_source_email_id = $loser->email_message_id;
                $this->copyPhotos((int) $src->id, (int) $similarTo->id);
            }
            $copy->save();
            // Фото позиции — тоже: replicate() строк request_item_photos не копирует.
            $this->copyPhotos((int) $src->id, (int) $copy->id);

            // Помечаем оригинал у loser как inactive — он остаётся в БД
            // (исторический след), но не показывается в UI loser-а.
            $src->is_active = false;
            $src->save();

            $winnerKeys[$key] = true;
            $added++;
        }
        if ($pending !== []) {
            $winner->refresh();
            $winner->forceFill(['pending_clarifications' => array_merge((array) ($winner->pending_clarifications ?? []), $pending)])->save();
        }

        return [$added, $skipped];
    }

    /** Фото позиции (request_item_photos) — и к другой позиции; уже привязанные не дублируются. */
    private function copyPhotos(int $fromItemId, int $toItemId): void
    {
        $hasMain = DB::table('request_item_photos')->where('request_item_id', $toItemId)->where('is_main', true)->exists();
        foreach (DB::table('request_item_photos')->where('request_item_id', $fromItemId)->orderBy('id')->get(['email_attachment_id', 'is_main', 'sort_order']) as $ph) {
            $inserted = DB::table('request_item_photos')->insertOrIgnore([
                'request_item_id' => $toItemId, 'email_attachment_id' => $ph->email_attachment_id,
                'is_main' => $ph->is_main && ! $hasMain, 'sort_order' => $ph->sort_order, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $hasMain = $hasMain || ($inserted && $ph->is_main);
        }
    }

    /**
     * Позиции loser, которые модель считает той же позицией winner, — как при разборе ответа клиента
     * (RequestItemParsingService::decideClarifications): письмо loser часто ответ на наш вопрос, пришедший без меток
     * («Fwd: (Без темы)» с фото). Сбой модели — объединение как раньше.
     *
     * @return array<int, array{kind: string, position: int, entry: ?array}> id позиции loser => same (та же позиция winner,
     *         уточнение или null — повтор) | similar (похожа, артикул другой — предложением)
     */
    private function sameAsWinner(Request $winner, Request $loser): array
    {
        $winnerItems = RequestItem::query()->where('request_id', $winner->id)->where('is_active', true)->orderBy('position')->get();
        $keys = $winnerItems->map(fn ($it) => $this->itemKey($it->parsed_article, $it->parsed_name))->flip();
        $loserItems = RequestItem::query()->where('request_id', $loser->id)->where('is_active', true)->orderBy('position')->get()
            ->reject(fn ($it) => isset($keys[$this->itemKey($it->parsed_article, $it->parsed_name)]))->values();
        if ($winnerItems->isEmpty() || $loserItems->isEmpty()) {
            return [];
        }
        try {
            $letter = $loser->email_message_id ? EmailMessage::query()->find($loser->email_message_id) : null;
            $context = null;
            if ($letter !== null) {
                try {
                    $context = app(\App\Services\Request\Picture\RequestPictureBrief::class)->forLetter($winner, $letter, null);
                } catch (\Throwable) {
                    $context = null;
                }
            }
            $split = app(\App\Services\RequestItemParsingService::class)->decideClarifications(
                $loserItems->map(fn ($it) => ['name' => (string) $it->parsed_name, 'brand' => $it->parsed_brand, 'article' => $it->parsed_article,
                    'qty' => (float) $it->parsed_qty, 'unit' => (string) ($it->parsed_unit ?: 'шт.')])->all(),
                $winnerItems, $letter?->id, (string) ($letter?->body_plain ?? ''), $context,
            );
        } catch (\Throwable $e) {
            Log::warning('RequestMergeService: same-position check failed — merge as before', ['winner_id' => $winner->id, 'loser_id' => $loser->id, 'error' => $e->getMessage()]);

            return [];
        }
        $entries = collect($split['clarifications'] ?? [])->groupBy('target_position')->map(fn ($g) => $g->values()->all())->all();
        $out = [];
        foreach ((array) ($split['same_as'] ?? []) as $idx => $position) {
            $src = $loserItems[$idx] ?? null;
            if ($src === null) {
                continue;
            }
            // Уточнение — на решение менеджера (pending_clarifications), даже уверенное: позиции слили руками.
            $entry = isset($entries[$position]) ? array_shift($entries[$position]) : null;
            $out[(int) $src->id] = ['kind' => 'same', 'position' => (int) $position, 'entry' => $entry ? array_merge($entry, ['confidence' => 'low']) : null];
        }
        foreach ((array) ($split['similar_to'] ?? []) as $idx => $position) {
            if (($src = $loserItems[$idx] ?? null) !== null && ! isset($out[(int) $src->id])) {
                $out[(int) $src->id] = ['kind' => 'similar', 'position' => (int) $position, 'entry' => null];
            }
        }

        return $out;
    }
    /**
     * @return array<string, true>
     */
    private function buildItemKeySet(Request $request): array
    {
        $items = RequestItem::query()
            ->where('request_id', $request->id)
            ->where('is_active', true)
            ->get(['parsed_article', 'parsed_name']);

        $keys = [];
        foreach ($items as $it) {
            $k = $this->itemKey($it->parsed_article, $it->parsed_name);
            if ($k !== '') {
                $keys[$k] = true;
            }
        }

        return $keys;
    }

    private function itemKey(?string $article, ?string $name): string
    {
        $a = mb_strtolower(trim((string) $article));
        $n = mb_strtolower(trim((string) $name));

        return ($a === '' && $n === '') ? '' : $a . '|' . $n;
    }
}
