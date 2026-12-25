<?php

namespace App\Services\CalendarGift;

use App\Models\CalendarGiftRecipient;
use App\Models\CalendarGiftStockMove;
use App\Models\User;
use App\Services\Calendar\RussianWorkingDayService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Остатки календарей (заказчик, 25.12.2026): тираж лежит на складе, в офис его привозят партиями. Остаток не хранится, а
 * считается: движения (CalendarGiftStockMove) минус выданное. Отдали в руки или с заказом, который отправлял офис, — из
 * офисных; с заказом со склада — из складских. Вернули статус «записан» — календарь сам вернулся в остаток.
 */
class CalendarStock
{
    /** Сколько ближайших рабочих дней показывать в плане, даже если на них никого нет. */
    private const PLAN_DAYS = 5;

    public function __construct(private readonly RussianWorkingDayService $workdays) {}

    /**
     * kept — тираж записан, остатки ведутся; без него цифры ничего не значат.
     *
     * @return array{kept: bool, received: int, issued: int, lost: int, office: int, warehouse: int, total: int}
     */
    public function balance(): array
    {
        $moves = CalendarGiftStockMove::query()->current()->whereNull('cancelled_at')->selectRaw('kind, sum(quantity) as n')->groupBy('kind')->pluck('n', 'kind')->map(fn ($n) => (int) $n);
        $issued = CalendarGiftRecipient::query()->current()->where('status', CalendarGiftRecipient::STATUS_SENT)
            ->selectRaw('issued_from, sum(quantity) as n')->groupBy('issued_from')->pluck('n', 'issued_from')->map(fn ($n) => (int) $n);
        $byWarehouse = $issued[CalendarGiftRecipient::FROM_WAREHOUSE] ?? 0;
        $byOffice = $issued->sum() - $byWarehouse;
        $warehouse = -$byWarehouse;
        $office = -$byOffice;
        foreach ($moves as $kind => $n) {
            [$w, $o] = CalendarGiftStockMove::EFFECT[$kind] ?? [0, 0];
            $warehouse += $w * $n;
            $office += $o * $n;
        }

        return [
            'kept' => ($moves[CalendarGiftStockMove::RECEIVED] ?? 0) > 0,
            'received' => $moves[CalendarGiftStockMove::RECEIVED] ?? 0,
            'issued' => $issued->sum(),
            'lost' => ($moves[CalendarGiftStockMove::LOST_OFFICE] ?? 0) + ($moves[CalendarGiftStockMove::LOST_WAREHOUSE] ?? 0),
            'office' => $office,
            'warehouse' => $warehouse,
            'total' => $office + $warehouse,
        ];
    }

    /**
     * Записать движение. Взять больше, чем есть, нельзя: значит, ошибка в числе или не внесён приход.
     *
     * @return string|null почему не записали
     */
    public function record(string $kind, int $quantity, CarbonImmutable|Carbon $on, ?string $note, ?User $by): ?string
    {
        [$w, $o] = CalendarGiftStockMove::EFFECT[$kind];
        $now = $this->balance();
        if ($w < 0 && $quantity > $now['warehouse']) {
            return 'На складе только '.max(0, $now['warehouse']).' шт.';
        }
        if ($o < 0 && $quantity > $now['office']) {
            return 'В офисе только '.max(0, $now['office']).' шт.';
        }
        $move = CalendarGiftStockMove::query()->create([
            'campaign' => (string) config('services.calendar_gift.campaign'), 'kind' => $kind, 'quantity' => $quantity,
            'moved_on' => $on->toDateString(), 'note' => trim((string) $note) ?: null, 'user_id' => $by?->id,
        ]);
        Log::info('CalendarGift: stock move', ['move_id' => $move->id, 'kind' => $kind, 'quantity' => $quantity, 'user_id' => $by?->id]);

        return null;
    }

    /** Ошиблись — запись остаётся в журнале зачёркнутой и в остатке не считается. */
    public function cancel(CalendarGiftStockMove $move, User $by): void
    {
        if ($move->cancelled_at === null) {
            $move->forceFill(['cancelled_at' => now(), 'cancelled_by_user_id' => $by->id])->save();
            Log::info('CalendarGift: stock move cancelled', ['move_id' => $move->id, 'user_id' => $by->id]);
        }
    }

    /**
     * Хватит ли офисного остатка на тех, кто назначил день: по дням нарастающим итогом. Без дня — отдельно: могут прийти
     * когда угодно, как и уехать заказы из офиса. short — сколько не хватит на назначенные дни, shortFrom — с какого дня.
     *
     * @return array{days: list<array{day: CarbonImmutable, people: int, quantity: int, left: int}>, short: int, shortFrom: ?CarbonImmutable, late: int, noDay: int, notTold: int, pickup: int, officeOrders: int, orders: int}
     */
    public function plan(int $office): array
    {
        $today = CarbonImmutable::today(config('app.timezone'));
        $waiting = CalendarGiftRecipient::query()->current()->waiting()->get(['id', 'delivery', 'ship_from', 'quantity', 'pickup_date', 'notified_at', 'code_sent_at']);
        [$orders, $pickup] = $waiting->partition(fn ($r) => $r->delivery === CalendarGiftRecipient::DELIVERY_WITH_ORDER);
        [$officeOrders, $orders] = $orders->partition(fn ($r) => $r->shipsFromOffice());
        [$dated, $undated] = $pickup->partition(fn ($r) => $r->hasDayAhead());
        $byDay = $dated->groupBy(fn ($r) => $r->pickup_date->toDateString());

        $days = $byDay->keys()->all();
        for ($i = 0, $n = 0; $n < self::PLAN_DAYS && $i < 40; $i++) {
            if ($this->workdays->isBusinessDay($day = $today->addDays($i))) {
                $days[] = $day->toDateString();
                $n++;
            }
        }
        $days = array_values(array_unique($days));
        sort($days);

        $rows = [];
        $left = $office;
        $shortFrom = null;
        foreach ($days as $date) {
            $people = $byDay->get($date, collect());
            $left -= $quantity = (int) $people->sum('quantity');
            $day = CarbonImmutable::parse($date, config('app.timezone'));
            if ($left < 0 && $quantity > 0) {
                $shortFrom ??= $day;
            }
            $rows[] = ['day' => $day, 'people' => $people->count(), 'quantity' => $quantity, 'left' => $left];
        }
        $late = $undated->filter(fn ($r) => $r->pickup_date !== null);
        $told = $undated->filter(fn ($r) => $r->pickup_date === null && ($r->notified_at !== null || $r->code_sent_at !== null));

        return [
            'days' => $rows,
            'short' => $shortFrom !== null ? -$left : 0,
            'shortFrom' => $shortFrom,
            'late' => (int) $late->sum('quantity'),
            'noDay' => (int) $told->sum('quantity'),
            'notTold' => (int) $undated->sum('quantity') - (int) $late->sum('quantity') - (int) $told->sum('quantity'),
            'pickup' => (int) $pickup->sum('quantity'),
            'officeOrders' => (int) $officeOrders->sum('quantity'),
            'orders' => (int) $orders->sum('quantity'),
        ];
    }
}
