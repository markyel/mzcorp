<?php

namespace App\Services\Mail\Routing\Handlers;

use App\Enums\RequestStatus;
use App\Jobs\Mail\DeliverToManagerInboxJob;
use App\Models\RequestDelegation;
use App\Services\Mail\DuplicateLetterDetector;
use App\Services\Mail\Routing\InboundRoutingHandler;
use App\Services\Mail\Routing\RoutingContext;
use App\Services\Mail\Routing\RoutingDecision;
use App\Services\Request\AttentionService;
use Illuminate\Support\Facades\Log;

/**
 * Клиент прислал то же письмо ещё раз — оно идёт в уже заведённую заявку, а не
 * создаёт вторую (MZ2026-06560/06562, 22.12.2026: Битрикс24 клиента отправил
 * запрос дважды за 20 секунд). Что считается повтором — DuplicateLetterDetector.
 *
 * Не через LinkedThreadHandler: повтор несёт текст новой заявки, классификатор
 * интента отщепил бы его в отдельную заявку, а разбор позиций добавил бы их
 * второй раз. Здесь только привязка, доставка менеджеру и — если клиент
 * повторил запрос не сразу, а спустя время, — отметка «ответ клиента»: он ждёт.
 *
 * Стоит после LinkedThreadHandler (ответы в тред уже разобраны) и до создания
 * заявки.
 */
final class DuplicateLetterHandler implements InboundRoutingHandler
{
    /** Повтор позже этого — клиент напоминает о себе, заявку отмечаем. Раньше — двойное нажатие. */
    private const REMINDER_AFTER_MINUTES = 30;

    public function __construct(
        private readonly DuplicateLetterDetector $detector,
        private readonly AttentionService $attention,
    ) {}

    public function handle(RoutingContext $ctx): ?RoutingDecision
    {
        $message = $ctx->message;
        if ($ctx->linkedRequest !== null || $message->related_request_id !== null || $ctx->postSaleUnlinked) {
            return null;
        }

        try {
            $found = $this->detector->original($message);
        } catch (\Throwable $e) {
            Log::warning('DuplicateLetterHandler: поиск повтора не удался', [
                'email_message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
        if ($found === null) {
            return null;
        }

        $request = $found['request'];
        $earlier = $found['message'];
        $message->forceFill(['related_request_id' => $request->id])->save();

        $minutes = (int) abs(($message->sent_at ?? now())->diffInMinutes($earlier->sent_at ?? now()));

        Log::info('DuplicateLetterHandler: повтор письма клиента привязан к его заявке', [
            'email_message_id' => $message->id,
            'original_email_message_id' => $earlier->id,
            'request_id' => $request->id,
            'minutes_after' => $minutes,
        ]);

        $mailTarget = RequestDelegation::mailTargetUserId($request);
        if ($mailTarget) {
            try {
                DeliverToManagerInboxJob::chainWithRouting($message->id, $mailTarget);
            } catch (\Throwable $e) {
                Log::warning('DuplicateLetterHandler: доставка менеджеру не запущена (non-fatal)', [
                    'email_message_id' => $message->id,
                    'request_id' => $request->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($minutes >= self::REMINDER_AFTER_MINUTES && $request->status !== RequestStatus::Pending) {
            try {
                $this->attention->onClientReplied($request);
            } catch (\Throwable $e) {
                Log::warning('DuplicateLetterHandler: отметка «ответ клиента» не поставлена (non-fatal)', [
                    'email_message_id' => $message->id,
                    'request_id' => $request->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return new RoutingDecision('duplicate_letter', $request->id, [
            'original_email_message_id' => $earlier->id,
            'minutes_after' => $minutes,
        ], runRules: true);
    }
}
