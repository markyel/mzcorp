<?php

namespace App\Livewire\CalendarGift;

use App\Services\CalendarGift\CalendarVideoCounter;
use Livewire\Component;

/** «Календари» → «Ролики»: сколько людей открыли, посмотрели и досмотрели ролик каждого листа. */
class Videos extends Component
{
    use ForCalendarStaff;

    public function mount(): void
    {
        $this->ensureManages();
    }

    public function render(CalendarVideoCounter $counter)
    {
        return view('livewire.calendar-gift.videos', ['rows' => $counter->summary()]);
    }
}
