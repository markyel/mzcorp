<?php

namespace App\Livewire\CalendarGift;

use App\Models\CalendarGiftRecipient;
use App\Services\CalendarGift\CalendarStock;
use Livewire\Attributes\On;
use Livewire\Component;

/** Шапка раздела «Календари»: вкладки, счётчики, остаток в офисе и нехватка на назначенные дни; после выдачи или записи обновляются без перезагрузки страницы. */
class Tabs extends Component
{
    use ForCalendarStaff;

    public const TABS = ['issue' => 'Выдача', 'pickup' => 'Самовывоз', 'orders' => 'С заказом', 'stock' => 'Остатки', 'surveys' => 'Анкеты', 'videos' => 'Ролики', 'all' => 'Все'];

    /** Вкладки только для MANAGE_ROLES. */
    public const MANAGE_TABS = ['surveys', 'videos'];

    public const CHANGED = 'calendar-gift-changed';

    public string $tab = 'issue';

    #[On(self::CHANGED)]
    public function refreshCounts(): void {}

    public function render(CalendarStock $stock)
    {
        $balance = $stock->balance();
        $waiting = CalendarGiftRecipient::query()->current()->waiting()->selectRaw('delivery, count(*) as n')->groupBy('delivery')->pluck('n', 'delivery');

        return view('livewire.calendar-gift.tabs', [
            'tabs' => $this->manages() ? self::TABS : array_diff_key(self::TABS, array_flip(self::MANAGE_TABS)),
            'counts' => ['pickup' => $waiting[CalendarGiftRecipient::DELIVERY_PICKUP] ?? 0, 'orders' => $waiting[CalendarGiftRecipient::DELIVERY_WITH_ORDER] ?? 0],
            'waiting' => $waiting->sum(),
            'balance' => $balance,
            'plan' => $balance['kept'] ? $stock->plan($balance['office']) : null,
        ]);
    }
}
