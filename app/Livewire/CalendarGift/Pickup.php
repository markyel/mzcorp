<?php

namespace App\Livewire\CalendarGift;

use App\Models\CalendarGiftRecipient;
use App\Services\CalendarGift\CalendarGiftService;
use App\Services\CalendarGift\CalendarHandout;
use App\Services\CalendarGift\CalendarStock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * «Календари» → «Самовывоз»: сообщить о готовности — всем или одному, отправить код, видеть, кто когда приедет; день
 * можно вписать по звонку. Рассылка всем — у секретаря и руководства, одному пишет любой, кто выдаёт.
 */
class Pickup extends Component
{
    use ForCalendarStaff;

    /** Второе такое же сообщение подряд (двое нажали, устаревшая страница) не отправляем. */
    private const REPEAT_MINUTES = 2;

    public ?string $note = null;

    public function notify(CalendarHandout $handout): void
    {
        $this->ensureManages();
        $n = $handout->start(CalendarGiftRecipient::DELIVERY_PICKUP, auth()->user());
        $this->note = $n > 0 ? 'Сообщаем о готовности: '.$n.'. Уйдёт за '.max(1, (int) ceil($n / 60)).' мин, обновите страницу.' : 'Всем уже написали.';
        unset($this->rows, $this->toNotify);
    }

    public function notifyOne(int $id, CalendarHandout $handout): void
    {
        $this->sendTo($id, 'notified_at', 'сообщение о готовности', fn (CalendarGiftRecipient $r) => $handout->notify($r));
    }

    public function sendCode(int $id, CalendarHandout $handout): void
    {
        $this->sendTo($id, 'code_sent_at', 'код', fn (CalendarGiftRecipient $r) => $handout->sendCode($r));
    }

    /** Мессенджера нет (записался по анкете) — сотрудник позвонил или написал на почту сам. */
    public function toldPersonally(int $id, CalendarHandout $handout): void
    {
        $r = CalendarGiftRecipient::query()->current()->waiting()->where('delivery', CalendarGiftRecipient::DELIVERY_PICKUP)->whereNull('messenger_chat_id')->findOrFail($id);
        $handout->ensureCode($r);
        $r->forceFill(['notified_at' => now()])->save();
        Log::info('CalendarGift: told personally', ['recipient_id' => $r->id, 'user_id' => auth()->id()]);
        $this->note = $r->contact_name.': отметили, что сообщили. Код '.$r->pickup_code.'.';
        unset($this->rows);
    }

    /** @param  \Closure(CalendarGiftRecipient): bool  $send */
    private function sendTo(int $id, string $sentAt, string $what, \Closure $send): void
    {
        $r = CalendarGiftRecipient::query()->current()->where('delivery', CalendarGiftRecipient::DELIVERY_PICKUP)->with('chat')->findOrFail($id);
        unset($this->rows, $this->toNotify);
        if ($r->status !== CalendarGiftRecipient::STATUS_NEW) {
            $this->note = $r->contact_name.': уже выдан или отменён, не пишем.';

            return;
        }
        if ($r->{$sentAt}?->gt(now()->subMinutes(self::REPEAT_MINUTES))) {
            $this->note = $r->contact_name.': '.$what.' уже отправили в '.$r->{$sentAt}->format('H:i').'.';

            return;
        }
        $ok = $send($r);
        Log::info('CalendarGift: personal message', ['recipient_id' => $r->id, 'what' => $sentAt, 'ok' => $ok, 'user_id' => auth()->id()]);
        $code = $r->pickup_code !== null ? ' Код '.$r->pickup_code.'.' : '';
        $this->note = $ok ? $r->contact_name.': отправили '.$what.'.'.$code : $r->contact_name.': '.$what.' не дошло, позвоните '.$r->phone.'.'.$code;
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

    public function render(CalendarStock $stock)
    {
        $balance = $stock->balance();

        return view('livewire.calendar-gift.pickup', [
            'started' => app(CalendarHandout::class)->started(CalendarGiftRecipient::DELIVERY_PICKUP),
            // Сколько в офисе — рядом с рассылкой всем; остатки не ведутся — null.
            'office' => $balance['kept'] ? $balance['office'] : null,
        ]);
    }
}
