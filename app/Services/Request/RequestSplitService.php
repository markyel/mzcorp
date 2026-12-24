<?php

namespace App\Services\Request;

use App\Enums\RequestActivityType;
use App\Enums\RequestStatus;
use App\Enums\Role as RoleEnum;
use App\Jobs\Bot\AddMessengerItemsJob;
use App\Models\ClarificationBatch;
use App\Models\EmailMessage;
use App\Models\MessengerMessage;
use App\Models\Quotation;
use App\Models\Request;
use App\Models\RequestItem;
use App\Models\RequestStateChange;
use App\Models\User;
use App\Services\Bot\MessengerItemService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Ручное разъединение заявки (Split / un-merge) — обратная операция к
 * RequestMergeService.
 *
 * Когда linker ошибочно склеил два разных потока переписки одного клиента в
 * одну заявку (исторический баг до scope-гарда по личному ящику, фикс
 * efd5206), admin/РОП/директор выделяет в карточке письма ЧУЖОГО потока + их
 * позиции и выносит в НОВУЮ заявку.
 *
 *   - Выбранные email_messages → новая заявка (related_request_id).
 *   - Выбранные RequestItem'ы → новая заявка (request_id) — переносятся (move),
 *     а не клонируются: они физически уходят из исходной.
 *   - КП (Quotation) и уточнения (ClarificationBatch), отправленные одним из
 *     выносимых писем (sent_email_message_id / sent_message_id ∈ выбранным),
 *     тоже переезжают.
 *   - Новая заявка назначается: по умолчанию тому же менеджеру, что у исходной
 *     (same), либо auto (round-robin + sticky, в т.ч. Level 0 «личный ящик →
 *     его владелец»), либо конкретному менеджеру.
 *   - Аудит в обеих: state_changes `split_into` (исходная) / `split_from` (новая).
 *
 * Сообщения мессенджера (24.12.2026, MZ2026-06574) выносятся так же, хоть вместе с письмами, хоть одни: новая заявка
 * остаётся в том же чате клиента. Позиций из них ещё нет — их разбирает AddMessengerItemsJob.
 *
 * Провенанс позиция → письмо берётся из request_items.source_email_message_id
 * (заполняется парсером + бэкфилл-командой). UI предвыбирает позиции по нему,
 * но фактический набор itemIds приходит из диалога (гибрид — админ может
 * скорректировать).
 */
class RequestSplitService
{
    public function __construct(
        private readonly InternalCodeGenerator $codeGenerator,
        private readonly AssignmentService $assignment,
        private readonly ReassignService $reassign,
        private readonly AttentionService $attention,
        private readonly RequestActivityService $activity,
    ) {
    }

    /**
     * @param  array<int>  $emailIds  письма исходной заявки, выносимые в новую
     * @param  array<int>  $itemIds   позиции исходной заявки, выносимые в новую
     * @param  'same'|'auto'|'manager'  $assignMode
     * @param  array<int>  $messageIds  сообщения мессенджера, выносимые в новую
     * @return array{new_request_id:int,new_internal_code:string,emails_moved:int,messages_moved:int,parsing:bool,items_moved:int,quotes_moved:int,batches_moved:int,assigned_to:?string}
     */
    public function split(
        Request $source,
        array $emailIds,
        array $itemIds,
        string $assignMode,
        ?int $assignToUserId,
        User $by,
        array $messageIds = [],
    ): array {
        $messageIds = array_values(array_unique(array_map('intval', $messageIds)));
        $emailIds = array_values(array_unique(array_map('intval', $emailIds)));
        $itemIds = array_values(array_unique(array_map('intval', $itemIds)));

        $this->validate($source, $emailIds, $itemIds, $by, $messageIds);

        $stats = ['emails_moved' => 0, 'items_moved' => 0, 'quotes_moved' => 0, 'batches_moved' => 0, 'messages_moved' => 0];
        $toParse = [];

        $newRequest = DB::transaction(function () use ($source, $emailIds, $itemIds, $messageIds, $by, &$stats, &$toParse) {
            // Seed новой заявки — самое раннее из выносимых писем.
            $seed = EmailMessage::query()
                ->whereIn('id', $emailIds)
                ->orderBy('sent_at')
                ->orderBy('id')
                ->first();

            $new = Request::create([
                'internal_code' => $this->codeGenerator->next(),
                'email_message_id' => $seed?->id,
                'status' => RequestStatus::New,
                'client_email' => $source->client_email,
                'client_name' => $source->client_name,
                // Тот же клиент — наследуем точную привязку к организации.
                'organization_id' => $source->organization_id,
                'subject' => $seed?->subject ?: $source->subject,
            ]);
            if ($messageIds !== []) {
                $this->joinChat($source, $new, $emailIds === []);
            }

            // 1. Письма → новая заявка.
            $emailsMoved = EmailMessage::query()
                ->where('related_request_id', $source->id)
                ->whereIn('id', $emailIds)
                ->update(['related_request_id' => $new->id]);

            // 2. Позиции → новая заявка (move). Перенумеровываем position с 1.
            $items = RequestItem::query()
                ->where('request_id', $source->id)
                ->whereIn('id', $itemIds)
                ->orderBy('position')
                ->get();
            $pos = 0;
            foreach ($items as $item) {
                $item->request_id = $new->id;
                $item->position = ++$pos;
                $item->save();
            }
            $itemsMoved = $items->count();

            // 3. КП, отправленные одним из выносимых писем.
            $quotesMoved = Quotation::query()
                ->where('request_id', $source->id)
                ->whereIn('sent_email_message_id', $emailIds)
                ->update(['request_id' => $new->id]);

            // 4. Уточнения (батчи), отправленные одним из выносимых писем.
            $batchesMoved = ClarificationBatch::query()
                ->where('request_id', $source->id)
                ->whereIn('sent_message_id', $emailIds)
                ->update(['request_id' => $new->id]);

            $stats = [
                'emails_moved' => (int) $emailsMoved,
                'items_moved' => (int) $itemsMoved,
                'quotes_moved' => (int) $quotesMoved,
                'batches_moved' => (int) $batchesMoved,
                'messages_moved' => count($messageIds),
            ];
            $toParse = $this->moveMessages($source, $new, $messageIds, $items->modelKeys());

            // 5. Аудит в обеих заявках.
            RequestStateChange::create([
                'request_id' => $source->id,
                'from_status' => $source->status->value,
                'to_status' => $source->status->value,
                'by_user_id' => $by->id,
                'event' => 'split_into',
                'comment' => sprintf('Часть переписки вынесена в %s', $new->internal_code),
                'payload' => array_merge($stats, [
                    'split_into_id' => $new->id,
                    'split_into_internal_code' => $new->internal_code,
                ]),
            ]);

            RequestStateChange::create([
                'request_id' => $new->id,
                'from_status' => null,
                'to_status' => RequestStatus::New->value,
                'by_user_id' => $by->id,
                'event' => 'split_from',
                'comment' => sprintf('Выделена из %s', $source->internal_code),
                'payload' => array_merge($stats, [
                    'split_from_id' => $source->id,
                    'split_from_internal_code' => $source->internal_code,
                ]),
            ]);

            // 6. Пересчёт исходной — позиции/письма ушли.
            $this->attention->recompute($source);
            $this->activity->touch($source, RequestActivityType::StatusChange);

            return $new;
        });

        // Позиции выбраны вручную — разбирать нечего.
        if ($toParse !== [] && $stats['items_moved'] === 0) {
            AddMessengerItemsJob::dispatch((int) $newRequest->id, $toParse, $emailIds === []);
        } else {
            $toParse = [];
        }

        // 7. Назначение новой заявки (вне транзакции split — assignment-сервисы
        //    сами оборачивают свою запись в транзакцию и шлют async-jobs).
        $assignedTo = $this->assignNewRequest($source, $newRequest, $assignMode, $assignToUserId, $by);

        Log::info('RequestSplitService: split done', [
            'source_id' => $source->id,
            'new_request_id' => $newRequest->id,
            'by_user_id' => $by->id,
            'emails' => $emailIds,
            'items' => $itemIds,
            'messages' => $messageIds,
            'assign_mode' => $assignMode,
            'assigned_to' => $assignedTo,
        ]);

        return [
            'new_request_id' => $newRequest->id,
            'new_internal_code' => $newRequest->internal_code,
            'emails_moved' => $stats['emails_moved'],
            'items_moved' => $stats['items_moved'],
            'quotes_moved' => $stats['quotes_moved'],
            'batches_moved' => $stats['batches_moved'],
            'messages_moved' => $stats['messages_moved'],
            'parsing' => $toParse !== [],
            'assigned_to' => $assignedTo,
        ];
    }

    /** Новая заявка — в том же чате клиента; из одних сообщений — заявка мессенджера, с контактами исходной. */
    private function joinChat(Request $source, Request $new, bool $onlyMessages): void
    {
        $chat = $source->messengerChat;
        $new->forceFill(['messenger_chat_id' => $source->messenger_chat_id, 'client_phone' => $source->client_phone, 'client_company' => $source->client_company]);
        if ($onlyMessages && $chat !== null) {
            $company = trim((string) ($source->organization?->name ?: $source->client_company));
            $new->forceFill(['source' => $chat->channel->value, 'subject' => 'Заявка из '.$chat->channel->label().($company !== '' ? ' — '.$company : '')]);
        }
        $new->save();
        // Дальше клиент пишет уже о новой заявке — бот предложит её первой.
        if ($chat !== null) {
            $chat->stateSet('active_request_id', $new->id);
            $chat->save();
        }
    }

    /**
     * @param  array<int>  $messageIds
     * @param  array<int>  $movedItemIds
     * @return array<int> сообщения клиента, которые ещё не позиции
     */
    private function moveMessages(Request $source, Request $new, array $messageIds, array $movedItemIds): array
    {
        $toParse = [];
        foreach (MessengerMessage::query()->where('request_id', $source->id)->whereIn('id', $messageIds)->orderBy('id')->get() as $m) {
            $meta = (array) $m->meta;
            // Созданные из сообщения позиции, которые остались в исходной, — уже не его.
            $kept = array_values(array_intersect(MessengerItemService::itemIds($m), $movedItemIds));
            unset($meta['item_ids']);
            $m->forceFill(['request_id' => $new->id, 'meta' => ($kept !== [] ? ['item_ids' => $kept] : []) + $meta ?: null])->save();
            if ($kept === [] && $m->isClientReply()) {
                $toParse[] = (int) $m->id;
            }
        }

        return $toParse;
    }

    private function assignNewRequest(Request $source, Request $new, string $assignMode, ?int $assignToUserId, User $by): ?string
    {
        // same: выделенная заявка остаётся у менеджера исходной — он уже ведёт
        // переписку с клиентом. Нет менеджера или он в архиве → auto.
        if ($assignMode === 'same' && $source->assigned_user_id !== null) {
            $manager = User::query()
                ->role(RoleEnum::requestHandlerRoles())
                ->active()
                ->whereKey($source->assigned_user_id)
                ->first();
            if ($manager !== null) {
                $this->reassign->reassign(
                    request: $new,
                    newAssignee: $manager,
                    reason: 'split: тот же менеджер, что у ' . $source->internal_code,
                    by: $by,
                );

                return $manager->name;
            }
        }

        if ($assignMode === 'manager' && $assignToUserId !== null) {
            $manager = User::query()
                ->role(RoleEnum::requestHandlerRoles())
                ->active()
                ->whereKey($assignToUserId)
                ->first();
            if ($manager === null) {
                throw new \DomainException('Менеджер не найден или в архиве.');
            }
            $this->reassign->reassign(
                request: $new,
                newAssignee: $manager,
                reason: 'split: вынесено в отдельную заявку',
                by: $by,
            );

            return $manager->name;
        }

        // auto: sticky (в т.ч. Level 0 «личный ящик → владелец») + round-robin.
        $manager = $this->assignment->autoAssign($new, $by->id);

        return $manager?->name;
    }

    /**
     * @param  array<int>  $emailIds
     * @param  array<int>  $itemIds
     * @param  array<int>  $messageIds
     */
    public function validate(Request $source, array $emailIds, array $itemIds, User $by, array $messageIds = []): void
    {
        // Привилегированные (админ/директор/РОП) — любую заявку; менеджер —
        // только свою (доступную) заявку. Зеркалит SplitDialog::ensureAuthorized.
        $privileged = $by->hasAnyRole([
            RoleEnum::Admin->value,
            RoleEnum::Director->value,
            RoleEnum::HeadOfSales->value,
        ]);
        $managerOwn = $by->hasRole(RoleEnum::Manager->value) && $source->isAccessibleBy($by);
        if (! $privileged && ! $managerOwn) {
            throw new \DomainException('Разъединение доступно администратору, директору, РОПу — или менеджеру по своей заявке.');
        }

        if ($source->status->isTerminal()) {
            throw new \DomainException(sprintf(
                'Заявка %s в терминальном статусе (%s) — разъединение недоступно.',
                $source->internal_code,
                $source->status->label(),
            ));
        }

        $messages = $messageIds === [] ? collect() : MessengerMessage::query()->where('request_id', $source->id)->whereIn('id', $messageIds)->get();
        if ($messages->count() !== count($messageIds) || $messages->contains('kind', 'request')) {
            throw new \DomainException('Некоторые сообщения нельзя вынести: они не из этой заявки или это сама заявка клиента.');
        }
        if (empty($emailIds) && ! $messages->contains(fn (MessengerMessage $m) => $m->isClientReply())) {
            throw new \DomainException('Выберите письмо или сообщение клиента для выноса.');
        }

        // Все выбранные письма принадлежат исходной заявке.
        $ownEmailIds = EmailMessage::query()
            ->where('related_request_id', $source->id)
            ->pluck('id')
            ->all();
        $foreign = array_diff($emailIds, $ownEmailIds);
        if ($foreign !== []) {
            throw new \DomainException('Некоторые письма не принадлежат этой заявке.');
        }

        // Нельзя выносить seed-письмо исходной заявки (её точку отсчёта).
        if ($source->email_message_id !== null && in_array((int) $source->email_message_id, $emailIds, true)) {
            throw new \DomainException('Нельзя вынести исходное (seed) письмо заявки — оно её точка отсчёта.');
        }

        // В исходной должно остаться хотя бы одно письмо.
        if ($emailIds !== [] && count($ownEmailIds) <= count($emailIds)) {
            throw new \DomainException('Нельзя вынести все письма — в исходной заявке должно остаться хотя бы одно.');
        }

        // Все выбранные позиции принадлежат исходной заявке.
        if ($itemIds !== []) {
            $ownItemIds = RequestItem::query()
                ->where('request_id', $source->id)
                ->pluck('id')
                ->all();
            if (array_diff($itemIds, $ownItemIds) !== []) {
                throw new \DomainException('Некоторые позиции не принадлежат этой заявке.');
            }
        }
    }
}
