<?php

namespace App\Livewire\CalendarGift;

use App\Models\CalendarGiftRecipient;

/**
 * Доступ к разделу «Календари»: выдают менеджеры, секретарь и руководство, ведут раздачу (рассылки, статусы) — секретарь
 * и руководство. Проверяется на каждом запросе компонента, а не только на маршруте страницы.
 */
trait ForCalendarStaff
{
    public function bootForCalendarStaff(): void
    {
        abort_unless(auth()->user()?->hasAnyRole(CalendarGiftRecipient::ISSUE_ROLES) ?? false, 403);
    }

    public function manages(): bool
    {
        return auth()->user()?->hasAnyRole(CalendarGiftRecipient::MANAGE_ROLES) ?? false;
    }

    private function ensureManages(): void
    {
        abort_unless($this->manages(), 403);
    }

    /** «, сообщили в бот» — только тем, у кого он есть. */
    private static function toldSuffix(CalendarGiftRecipient $r, bool $told): string
    {
        return match (true) {
            $r->messenger_chat_id === null => '.',
            $told => ', сообщили в бот.',
            default => ', но написать в бот не удалось.',
        };
    }
}
