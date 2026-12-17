<?php

namespace App\Console\Commands;

use App\Services\Bot\BotConversationService;
use Illuminate\Console\Command;

/** Клиент не ответил боту «новая заявка или к этой?» — присланное уходит менеджеру прежней заявки. Раз в 5 минут. */
class BotForwardUnansweredCommand extends Command
{
    protected $signature = 'bot:forward-unanswered';

    protected $description = 'Pass client messages to the manager when the "new request or this one" question got no answer';

    public function handle(BotConversationService $bot): int
    {
        $n = $bot->forwardUnanswered();
        if ($n > 0) {
            $this->info("Передали менеджерам: {$n}.");
        }

        return self::SUCCESS;
    }
}
