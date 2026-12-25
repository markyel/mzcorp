<?php

namespace App\Livewire\CalendarGift;

use App\Models\CalendarGiftRecipient;
use App\Services\CalendarGift\CalendarGiftService;
use App\Services\CalendarGift\CalendarHandout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/** «Календари» → «Самовывоз»: сообщить о готовности, видеть, кто когда приедет; день можно вписать по звонку. */
class Pickup extends Component
{
    use ForCalendarStaff;

    public ?string $note = null;

    public function notify(CalendarHandout $handout): void
    {
        $this->ensureManages();
        $n = $handout->start(CalendarGiftRecipient::DELIVERY_PICKUP, auth()->user());
        $this->note = $n > 0 ? 'Сообщаем о готовности: '.$n.'. Уйдёт за '.max(1, (int) ceil($n / 60)).' мин, обновите страницу.' : 'Всем уже написали.';
        unset($this->rows, $this->toNotify);
    }

    public function setDay(int $id, string $day, CalendarHandout $handout): void
    {
        $r = CalendarGiftRecipient::query()->current()->waiting()->where('delivery', CalendarGiftRecipient::DELIVERY_PICKUP)->findOrFail($id);
        $date = $day !== '' ? Carbon::createFromFormat('Y-m-d', $day) : null;
        if ($date) {
            $handout->ensureCode($r);
        }
        $r->forceFill(['pickup_date' => $date?->toDateString()])->save();
        $this->note = $r->contact_name.': '.($date ? 'заберёт '.$date->format('d.m').', код '.$r->pickup_code.'.' : 'день снят.');
        $this->dispatch(Tabs::CHANGED);
        unset($this->rows);
    }

    public function issue(int $id, CalendarGiftService $gifts): void
    {
        $r = CalendarGiftRecipient::query()->current()->findOrFail($id);
        $told = $gifts->issue($r, auth()->user(), (int) $r->quantity);
        $this->note = $told === null ? $r->contact_name.': уже выдан или отменён.' : $r->contact_name.': календарь выдан'.self::toldSuffix($r, $told);
        $this->dispatch(Tabs::CHANGED);
        unset($this->rows);
    }

    /** Ждут выдачи: приехавшие, сегодняшние, не приехавшие в свой день, будущие, потом без дня. @return Collection<int, CalendarGiftRecipient> */
    #[Computed]
    public function rows(): Collection
    {
        return CalendarGiftRecipient::query()->current()->waiting()->where('delivery', CalendarGiftRecipient::DELIVERY_PICKUP)
            ->with('chat:id')->orderBy('id')->get()
            ->sortBy(fn ($r) => ($r->isHere() ? '0' : ($r->pickup_date?->isToday() ? '1' : '2')).($r->pickup_date?->format('Y-m-d') ?? '9').($r->notice_failed_at ? '0' : '1').sprintf('%09d', $r->id))->values();
    }

    #[Computed]
    public function toNotify(): int
    {
        return app(CalendarHandout::class)->toNotify(CalendarGiftRecipient::DELIVERY_PICKUP)->count();
    }

    public function render()
    {
        return view('livewire.calendar-gift.pickup', ['started' => app(CalendarHandout::class)->started(CalendarGiftRecipient::DELIVERY_PICKUP)]);
    }
}
