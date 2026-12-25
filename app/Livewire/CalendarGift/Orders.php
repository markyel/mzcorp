<?php

namespace App\Livewire\CalendarGift;

use App\Models\CalendarGiftRecipient;
use App\Services\CalendarGift\CalendarGiftService;
use App\Services\CalendarGift\CalendarHandout;
use App\Services\CalendarGift\CalendarInvoiceMatcher;
use App\Services\CalendarGift\CalendarWarehouse;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * «Календари» → «С заказом»: номер счёта, с которым поедет календарь (спрашивает бот, подсказывают счета клиента), список
 * для склада и обратно — что отправили за день. Часть заказов уезжает из офиса: их складу не передаём.
 */
class Orders extends Component
{
    use ForCalendarStaff;

    public ?string $note = null;

    /** Список отправленных за день: со склада или из офиса (sentFrom). */
    public string $sentList = '';

    public string $sentFrom = CalendarGiftRecipient::FROM_WAREHOUSE;

    public bool $previewing = false;

    /** Чью запись закрыть по счёту без записи: 'n'.номер => id | outside | skip. @var array<string, string> */
    public array $choices = [];

    public function notify(CalendarHandout $handout): void
    {
        $this->ensureManages();
        $n = $handout->start(CalendarGiftRecipient::DELIVERY_WITH_ORDER, auth()->user());
        $this->note = $n > 0 ? 'Спрашиваем номер счёта: '.$n.'. Уйдёт за '.max(1, (int) ceil($n / 60)).' мин, обновите страницу.' : 'Всех уже спросили.';
        $this->forgetRows();
    }

    public function setInvoice(int $id, string $number, CalendarGiftService $gifts): void
    {
        $r = CalendarGiftRecipient::query()->current()->findOrFail($id);
        $this->note = $gifts->setInvoice($r, $number)
            ? $r->contact_name.': '.($r->invoice_number ? 'счёт № '.$r->invoice_number.'.' : 'счёт убран.')
            : $r->contact_name.': уже передан на склад или закрыт.';
        $this->forgetRows();
    }

    /** Откуда уедет заказ с календарём. */
    public function shipFrom(int $id, bool $office, CalendarGiftService $gifts): void
    {
        $r = CalendarGiftRecipient::query()->current()->findOrFail($id);
        $this->note = $gifts->setShipFrom($r, $office)
            ? $r->contact_name.': заказ уедет '.($office ? 'из офиса, календарь возьмём из офисных.' : 'со склада.')
            : $r->contact_name.': уже передан на склад или закрыт.';
        $this->forgetRows();
    }

    /** Офис отправил заказ — календарь уехал с ним. */
    public function sentFromOffice(int $id, CalendarGiftService $gifts): void
    {
        $r = CalendarGiftRecipient::query()->current()->findOrFail($id);
        $told = $r->shipsFromOffice() ? $gifts->issue($r, auth()->user(), (int) $r->quantity, CalendarGiftRecipient::FROM_OFFICE_ORDER) : null;
        $this->note = $told === null ? $r->contact_name.': уже отправлен, отменён или едет со склада.'
            : $r->contact_name.': отправлен с заказом из офиса'.self::toldSuffix($r, $told);
        $this->forgetRows();
    }

    /** @param  list<int>  $ids */
    public function markTold(array $ids, CalendarWarehouse $warehouse): void
    {
        $n = $warehouse->markTold($ids, auth()->user());
        $this->note = 'Передано на склад: '.$n.'.';
        $this->forgetRows();
    }

    public function untell(int $id, CalendarWarehouse $warehouse): void
    {
        $r = CalendarGiftRecipient::query()->current()->findOrFail($id);
        $warehouse->untell($r);
        $this->note = $r->contact_name.': снова ждёт передачи на склад.';
        $this->forgetRows();
    }

    public function check(): void
    {
        $this->choices = [];
        foreach ($this->preview as $row) {
            $this->choices['n'.$row['number']] = $row['default'];
        }
        $this->previewing = true;
        $this->note = $this->preview === [] ? 'В списке нет номеров счетов.' : null;
    }

    public function updatedSentList(): void
    {
        $this->previewing = false;
    }

    public function applySent(CalendarWarehouse $warehouse): void
    {
        $choices = collect($this->choices)->mapWithKeys(fn ($v, $k) => [substr((string) $k, 1) => (string) $v])->all();
        $from = $this->sentFrom === CalendarGiftRecipient::FROM_OFFICE_ORDER ? CalendarGiftRecipient::FROM_OFFICE_ORDER : CalendarGiftRecipient::FROM_WAREHOUSE;
        $r = $warehouse->apply($this->sentList, $choices, auth()->user(), $from);
        $this->note = 'Внесли '.($from === CalendarGiftRecipient::FROM_WAREHOUSE ? 'отправленное со склада' : 'отправленное из офиса').': по списку '.$r['issued'].' шт., без списка '.$r['outside'].' шт.'
            .($r['skipped'] ? ' Пропущены счета: '.implode(', ', $r['skipped']).'.' : '');
        $this->reset('sentList', 'sentFrom', 'previewing', 'choices');
        $this->forgetRows();
    }

    /** @return list<array<string, mixed>> */
    #[Computed]
    public function preview(): array
    {
        return app(CalendarWarehouse::class)->preview($this->sentList);
    }

    #[Computed]
    public function rows(): Collection
    {
        return CalendarGiftRecipient::query()->current()->waiting()->where('delivery', CalendarGiftRecipient::DELIVERY_WITH_ORDER)
            ->with('chat')->orderBy('id')->get();
    }

    /** Счета клиента для записей без номера. @return array<int, list<array{invoice: \App\Models\Invoice, sure: bool}>> */
    #[Computed]
    public function suggestions(): array
    {
        return app(CalendarInvoiceMatcher::class)->suggest($this->rows->whereNull('invoice_number')->values());
    }

    /** Счета с номером из записи: чей он и оплачен ли. */
    #[Computed]
    public function invoices(): Collection
    {
        return app(CalendarInvoiceMatcher::class)->byNumbers($this->rows->pluck('invoice_number'));
    }

    #[Computed]
    public function toNotify(): int
    {
        return app(CalendarHandout::class)->toNotify(CalendarGiftRecipient::DELIVERY_WITH_ORDER)->count();
    }

    private function forgetRows(): void
    {
        $this->dispatch(Tabs::CHANGED);
        unset($this->rows, $this->suggestions, $this->invoices, $this->toNotify, $this->preview);
    }

    public function render()
    {
        return view('livewire.calendar-gift.orders', ['started' => app(CalendarHandout::class)->started(CalendarGiftRecipient::DELIVERY_WITH_ORDER)]);
    }
}
