<?php

namespace App\Livewire\CalendarGift;

use App\Enums\MessengerChannel;
use App\Jobs\CalendarGift\RecheckCalendarGiftSubscriptionsJob;
use App\Models\CalendarGiftRecipient;
use App\Services\Bot\BotSettings;
use App\Services\CalendarGift\CalendarGiftFlow;
use App\Services\CalendarGift\CalendarGiftService;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Календари» → «Все»: кто записался через бота и кому отдали без списка, ссылки для рассылки, повторная проверка
 * подписок (и каждый день сама: отписался — заявка отменена, бот написал), статус (выдан — получателю сообщение в бот),
 * выгрузка в Excel. Менеджер список видит, меняют его секретарь и руководство.
 */
class Recipients extends Component
{
    use ForCalendarStaff;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'st', except: 'active')]
    public string $statusFilter = 'active';

    public ?string $note = null;

    public function setStatus(int $id, string $status, CalendarGiftService $gifts): void
    {
        $this->ensureManages();
        $r = CalendarGiftRecipient::query()->where('campaign', $this->campaign())->findOrFail($id);
        $told = $gifts->setStatus($r, $status, auth()->user());
        $this->note = $status === CalendarGiftRecipient::STATUS_SENT
            ? $r->contact_name.': календарь выдан'.(match (true) { $r->chat === null => '.', $told => ', сообщили в бот.', default => ', но написать в бот не удалось.' })
            : $r->contact_name.': '.$r->statusLabel().'.';
        $this->dispatch(Tabs::CHANGED);
        unset($this->recipients, $this->counts);
    }

    public function recheck(): void
    {
        $this->ensureManages();
        RecheckCalendarGiftSubscriptionsJob::dispatch($this->campaign());
        $this->note = 'Проверяем подписки: отписавшимся заявка отменится, бот им напишет. Обновите страницу через пару минут.';
    }

    public function campaign(): string
    {
        return app(CalendarGiftFlow::class)->campaign();
    }

    /** @return Collection<int, CalendarGiftRecipient> */
    #[Computed]
    public function recipients(): Collection
    {
        $term = trim($this->search);

        return CalendarGiftRecipient::query()->where('campaign', $this->campaign())
            ->when($this->statusFilter === 'active', fn ($q) => $q->where('status', '!=', CalendarGiftRecipient::STATUS_CANCELLED))
            ->when(array_key_exists($this->statusFilter, CalendarGiftRecipient::STATUSES), fn ($q) => $q->where('status', $this->statusFilter))
            ->when($this->statusFilter === 'manager', fn ($q) => $q->whereNotIn('source', CalendarGiftRecipient::SELF_SOURCES)->where('status', '!=', CalendarGiftRecipient::STATUS_CANCELLED))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('contact_name', 'ilike', '%'.$term.'%')
                ->orWhere('company_name', 'ilike', '%'.$term.'%')->orWhere('phone', 'ilike', '%'.$term.'%')->orWhere('address', 'ilike', '%'.$term.'%')
                ->orWhere('invoice_number', $term)->orWhere('pickup_code', $term)))
            ->with('organization:id,name', 'issuedBy:id,name', 'createdBy:id,name', 'chat:id')->orderByDesc('id')->get();
    }

    /** @return array{total:int, sent:int, unsubscribed:int, cancelled:int, pickup:int, with_order:int, outside:int} */
    #[Computed]
    public function counts(): array
    {
        $all = CalendarGiftRecipient::query()->where('campaign', $this->campaign())->get(['status', 'subscribed', 'delivery', 'source', 'quantity']);
        $active = $all->where('status', '!=', CalendarGiftRecipient::STATUS_CANCELLED)->whereIn('source', CalendarGiftRecipient::SELF_SOURCES);

        return [
            'total' => $active->count(),
            'sent' => $active->where('status', CalendarGiftRecipient::STATUS_SENT)->count(),
            'unsubscribed' => $active->where('source', CalendarGiftRecipient::SOURCE_BOT)->where('subscribed', false)->count(),
            'outside' => (int) $all->whereNotIn('source', CalendarGiftRecipient::SELF_SOURCES)->where('status', CalendarGiftRecipient::STATUS_SENT)->sum('quantity'),
            'cancelled' => $all->where('status', CalendarGiftRecipient::STATUS_CANCELLED)->count(),
            'pickup' => $active->where('delivery', CalendarGiftRecipient::DELIVERY_PICKUP)->count(),
            'with_order' => $active->where('delivery', CalendarGiftRecipient::DELIVERY_WITH_ORDER)->count(),
        ];
    }

    /** Ссылки на бота с меткой календаря — для письма клиентам и поста в канале. @return array<string, ?string> */
    #[Computed]
    public function links(): array
    {
        $settings = app(BotSettings::class);

        return collect(MessengerChannel::cases())->mapWithKeys(fn (MessengerChannel $c) => [
            $c->label() => ($url = $settings->publicUrl($c)) !== null ? $url.'?start=calendar' : null,
        ])->all();
    }

    /**
     * Лист в офис для записи на месте: ссылки с меткой офиса и готовые QR-коды к ним. Код — картинка под конкретную
     * ссылку (имя файла — от неё): сменили бота — кода нет, и чужой не покажем.
     *
     * @return list<array{label: string, url: string, qr: ?string}>
     */
    public static function officeLinks(): array
    {
        $settings = app(BotSettings::class);

        return collect(MessengerChannel::cases())->map(function (MessengerChannel $c) use ($settings) {
            if (($url = $settings->publicUrl($c)) === null) {
                return null;
            }
            $url .= '?start='.CalendarGiftFlow::OFFICE_PAYLOAD;
            $qr = 'images/calendar-gift/qr-'.substr(sha1($url), 0, 12).'.svg';

            return ['label' => $c->label(), 'url' => $url, 'qr' => is_file(public_path($qr)) ? asset($qr) : null];
        })->filter()->values()->all();
    }

    public function render()
    {
        return view('livewire.calendar-gift.recipients', ['open' => app(CalendarGiftFlow::class)->isOpen(), 'until' => config('services.calendar_gift.until')]);
    }
}
