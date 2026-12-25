<?php

namespace App\Livewire\CalendarGift;

use App\Models\CalendarGiftStockMove;
use App\Services\CalendarGift\CalendarStock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;

/** «Календари» → «Остатки»: сколько осталось всего, в офисе и на складе, хватит ли на назначенные дни, журнал движения. */
class Stock extends Component
{
    use ForCalendarStaff;

    public string $kind = CalendarGiftStockMove::TO_OFFICE;

    public int|string $quantity = '';

    public string $movedOn = '';

    public string $comment = '';

    public ?string $note = null;

    public function mount(): void
    {
        $this->movedOn = now()->toDateString();
    }

    public function record(CalendarStock $stock): void
    {
        $this->ensureManages();
        $data = $this->validate([
            'kind' => ['required', Rule::in(array_keys(CalendarGiftStockMove::KINDS))],
            'quantity' => 'required|integer|min:1|max:100000',
            'movedOn' => 'required|date_format:Y-m-d|before_or_equal:today',
            'comment' => 'nullable|string|max:255',
        ], ['quantity.*' => 'Укажите, сколько штук.', 'movedOn.*' => 'День — сегодня или раньше.']);
        $error = $stock->record($data['kind'], (int) $data['quantity'], Carbon::parse($data['movedOn']), $data['comment'], auth()->user());
        if ($error !== null) {
            $this->addError('quantity', $error);

            return;
        }
        $this->note = CalendarGiftStockMove::KINDS[$data['kind']].': '.(int) $data['quantity'].' шт. — записали.';
        $this->reset('kind', 'quantity', 'comment');
        $this->changed();
    }

    public function cancelMove(int $id, CalendarStock $stock): void
    {
        $this->ensureManages();
        $move = CalendarGiftStockMove::query()->current()->findOrFail($id);
        $stock->cancel($move, auth()->user());
        $this->note = $move->label().', '.$move->quantity.' шт.: запись отменена.';
        $this->changed();
    }

    /** @return Collection<int, CalendarGiftStockMove> */
    #[Computed]
    public function moves(): Collection
    {
        return CalendarGiftStockMove::query()->current()->with('user:id,name')->orderByDesc('moved_on')->orderByDesc('id')->get();
    }

    private function changed(): void
    {
        $this->dispatch(Tabs::CHANGED);
        unset($this->moves);
    }

    public function render(CalendarStock $stock)
    {
        $balance = $stock->balance();

        return view('livewire.calendar-gift.stock', ['balance' => $balance, 'plan' => $stock->plan($balance['office'])]);
    }
}
