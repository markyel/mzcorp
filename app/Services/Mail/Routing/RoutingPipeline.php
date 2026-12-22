<?php

namespace App\Services\Mail\Routing;

use App\Services\Mail\Routing\Handlers\BlocklistHandler;
use App\Services\Mail\Routing\Handlers\CategorizeHandler;
use App\Services\Mail\Routing\Handlers\CitedQuoteLinkHandler;
use App\Services\Mail\Routing\Handlers\ClosedWonThreadHandler;
use App\Services\Mail\Routing\Handlers\CreateRequestHandler;
use App\Services\Mail\Routing\Handlers\CrossMailboxCopyHandler;
use App\Services\Mail\Routing\Handlers\DuplicateLetterHandler;
use App\Services\Mail\Routing\Handlers\ForwardedToManagerHandler;
use App\Services\Mail\Routing\Handlers\LinkedThreadHandler;
use App\Services\Mail\Routing\Handlers\LinkToRequestHandler;
use App\Services\Mail\Routing\Handlers\PartialRemainderThreadHandler;
use App\Services\Mail\Routing\Handlers\PostSaleOrderHandler;
use App\Services\Mail\Routing\Handlers\PressReplyHandler;
use App\Services\Mail\Routing\Handlers\LoopForwardHandler;
use App\Services\Mail\Routing\Handlers\MarketingMailboxHandler;
use App\Services\Mail\Routing\Handlers\NotInboundHandler;
use App\Services\Mail\Routing\Handlers\OutboundHandler;
use App\Services\Mail\Routing\Handlers\ProcurementMailboxHandler;
use App\Services\Mail\Routing\Handlers\QuotePartsMirrorHandler;
use App\Services\Mail\Routing\Handlers\RfqInboxHandler;
use App\Services\Mail\Routing\Handlers\SupplierReplyHandler;
use App\Services\Mail\Routing\Handlers\SystemNotificationHandler;
use Illuminate\Contracts\Container\Container;

/**
 * Упорядоченная цепочка обработчиков входящего письма. ПОРЯДОК — это контракт:
 * каждый шаг ниже опирается на то, что предыдущие уже отсеяли своё
 * (напр. стоп-лист стоит до LLM-категоризации, чтобы не тратить токены;
 * копия из другого ящика — до линкера, чтобы наследовать решение оригинала).
 *
 * Перенос из MailRouter::route() завершён 2026-09-09: цепочка покрывает весь
 * путь письма; последний шаг (CreateRequestHandler) всегда принимает решение.
 */
final class RoutingPipeline
{
    /** @var list<class-string<InboundRoutingHandler>> */
    public const HANDLERS = [
        SystemNotificationHandler::class,
        // Копии ответов поставщиков из QuoteParts (режим дублирования): не заявки.
        QuotePartsMirrorHandler::class,
        RfqInboxHandler::class,
        OutboundHandler::class,
        NotInboundHandler::class,
        LoopForwardHandler::class,
        ProcurementMailboxHandler::class,
        BlocklistHandler::class,
        // Пересылка из общего ящика в личный менеджера — назначение человеком; цепочку не останавливает.
        ForwardedToManagerHandler::class,
        CrossMailboxCopyHandler::class,
        SupplierReplyHandler::class,
        // Ответ редакции на наш пресс-релиз — по треду рассылки, не заявка.
        PressReplyHandler::class,
        // Ящик маркетинга (marketing@): остальная входящая — тоже не заявки.
        MarketingMailboxHandler::class,
        CategorizeHandler::class,
        LinkToRequestHandler::class,
        // Тред закрытой после оплаты частичного КП заявки: письмо про остаток — в заявку-остаток (дальше как ответ в открытую).
        PartialRemainderThreadHandler::class,
        ClosedWonThreadHandler::class,
        PostSaleOrderHandler::class,
        LinkedThreadHandler::class,
        // Клиент прислал то же письмо ещё раз (двойная отправка, напоминание) — в его открытую заявку (MZ2026-06560).
        DuplicateLetterHandler::class,
        // Перед созданием заявки: если клиент прислал обратно наше КП, у нас
        // есть точный адрес — заявка, по которой этот документ выдан. Работа
        // продолжается в ней, а не начинается заново (M-2026-15434/15464).
        CitedQuoteLinkHandler::class,
        CreateRequestHandler::class,
    ];

    /** @var list<InboundRoutingHandler>|null */
    private ?array $resolved = null;

    public function __construct(private readonly Container $container)
    {
    }

    /**
     * Прогнать письмо по цепочке. Возвращает решение первого шага, который
     * закончил обработку, либо null — письмо идёт дальше (в остаток route()).
     */
    public function run(RoutingContext $ctx): ?RoutingDecision
    {
        foreach ($this->handlers() as $handler) {
            $decision = $handler->handle($ctx);
            if ($decision !== null) {
                return $decision;
            }
        }

        return null;
    }

    /** @return list<InboundRoutingHandler> */
    private function handlers(): array
    {
        if ($this->resolved === null) {
            $this->resolved = array_map(fn (string $class) => $this->container->make($class), self::HANDLERS);
        }

        return $this->resolved;
    }
}
