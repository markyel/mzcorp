<?php

namespace App\Jobs\Bot;

use App\Models\MessengerMessage;
use App\Models\Request;
use App\Services\Bot\MessengerItemService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Сообщения клиента из мессенджера → позиции заявки (MessengerItemService). */
class AddMessengerItemsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 600;

    /** @param  list<int>  $messageIds */
    public function __construct(public readonly int $requestId, public readonly array $messageIds, public readonly bool $keepText = false) {}

    public function handle(MessengerItemService $service): void
    {
        $request = Request::find($this->requestId);
        if ($request !== null) {
            $service->add($request, MessengerMessage::query()->whereIn('id', $this->messageIds)->orderBy('id')->get(), $this->keepText);
        }
    }
}
