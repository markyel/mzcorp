<?php

namespace App\Livewire\CalendarGift;

use App\Models\CalendarGiftRecipient;
use Livewire\Attributes\On;
use Livewire\Component;

/** Шапка раздела «Календари»: вкладки и счётчики; после выдачи или записи обновляются без перезагрузки страницы. */
class Tabs extends Component
{
    use ForCalendarStaff;

    public const TABS = ['issue' => 'Выдача', 'pickup' => 'Самовывоз', 'orders' => 'С заказом', 'all' => 'Все'];

    public const CHANGED = 'calendar-gift-changed';

    public string $tab = 'issue';

    #[On(self::CHANGED)]
    public function refreshCounts(): void {}

    public function render()
    {
        $waiting = CalendarGiftRecipient::query()->current()->waiting()->selectRaw('delivery, count(*) as n')->groupBy('delivery')->pluck('n', 'delivery');

        return view('livewire.calendar-gift.tabs', [
            'counts' => ['pickup' => $waiting[CalendarGiftRecipient::DELIVERY_PICKUP] ?? 0, 'orders' => $waiting[CalendarGiftRecipient::DELIVERY_WITH_ORDER] ?? 0],
            'waiting' => $waiting->sum(),
            'given' => (int) CalendarGiftRecipient::query()->current()->where('status', CalendarGiftRecipient::STATUS_SENT)->sum('quantity'),
        ]);
    }
}
