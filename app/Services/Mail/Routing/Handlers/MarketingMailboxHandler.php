<?php

namespace App\Services\Mail\Routing\Handlers;

use App\Enums\EmailCategory;
use App\Services\Mail\Routing\InboundRoutingHandler;
use App\Services\Mail\Routing\RoutingContext;
use App\Services\Mail\Routing\RoutingDecision;
use Illuminate\Support\Facades\Log;

/**
 * Ящик маркетинга (marketing@): с него уходят пресс-релизы, во входящие
 * падают ответы редакций, рекламные предложения, рассылки. Клиентских заявок
 * из него не создаём. Ответы на рассылку к этому месту уже привязал
 * PressReplyHandler; остальное — ранний выход до категоризации и создания
 * заявки. Письмо остаётся во входящих ящика, заявку из него при нужде
 * создают руками. См. Mailbox::isMarketingMailbox.
 */
final class MarketingMailboxHandler implements InboundRoutingHandler
{
    public function handle(RoutingContext $ctx): ?RoutingDecision
    {
        $message = $ctx->message;
        $mailbox = $message->mailbox;
        if ($mailbox === null || ! $mailbox->isMarketingMailbox()) {
            return null;
        }

        $message->forceFill([
            'category' => EmailCategory::Irrelevant->value,
            'categorized_at' => now(),
        ])->save();

        Log::info('MailRouter: marketing mailbox — no request', [
            'email_message_id' => $message->id,
            'mailbox_id' => $mailbox->id,
            'from_email' => $message->from_email,
        ]);

        return new RoutingDecision('marketing_mailbox');
    }
}
