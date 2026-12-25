<?php

namespace App\Services\CalendarGift;

use App\Models\CalendarGiftRecipient;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Календари, которые едут с заказами (заказчик, 25.12.2026): что передать на склад и список отправленных, который склад
 * отдаёт каждый день («по каким счетам, сколько») — сотрудник вставляет его в раздел, записи закрываются. Заказы, которые
 * отправляет офис (ship_from), складу не передаём; их список вносится так же, но тратит офисный запас.
 */
class CalendarWarehouse
{
    public const OUTSIDE = 'outside';

    public const SKIP = 'skip';

    public function __construct(
        private readonly CalendarInvoiceMatcher $matcher,
        private readonly CalendarGiftService $gifts,
    ) {}

    /** Счёт есть, поедет со склада, туда ещё не передали. @return Collection<int, CalendarGiftRecipient> */
    public function toTell(): Collection
    {
        return CalendarGiftRecipient::query()->current()->waiting()->where('delivery', CalendarGiftRecipient::DELIVERY_WITH_ORDER)
            ->whereNotNull('invoice_number')->whereNull('warehouse_told_at')->whereNull('ship_from')->orderBy('invoice_number')->orderBy('id')->get();
    }

    /**
     * Текст для склада: строка на счёт.
     *
     * @param  Collection<int, CalendarGiftRecipient>  $recipients
     */
    public static function text(Collection $recipients): string
    {
        return $recipients->groupBy('invoice_number')->map(fn (Collection $g, $number) => 'Счёт № '.$number.' — '.$g->sum('quantity').' шт. — '
            .$g->map(fn ($r) => trim($r->company_name.', '.$r->contact_name, ', '))->unique()->implode('; '))->implode("\n");
    }

    /** @param  list<int>  $ids */
    public function markTold(array $ids, User $by): int
    {
        $ids = $this->toTell()->whereIn('id', array_map('intval', $ids))->pluck('id');
        if ($ids->isNotEmpty()) {
            CalendarGiftRecipient::query()->whereIn('id', $ids)->update(['warehouse_told_at' => now(), 'updated_at' => now()]);
            Log::info('CalendarGift: told the warehouse', ['ids' => $ids->all(), 'user_id' => $by->id]);
        }

        return $ids->count();
    }

    /** Ошиблись счётом или заказ отложили — запись снова ждёт передачи. */
    public function untell(CalendarGiftRecipient $r): void
    {
        if ($r->status === CalendarGiftRecipient::STATUS_NEW) {
            $r->forceFill(['warehouse_told_at' => null])->save();
        }
    }

    /**
     * Список склада: «13825 — 2 шт», «счёт №13825 от 24.12.2026 2», «13825, 13826». Количество не указано — один. Один
     * счёт в нескольких строках складывается.
     *
     * @return array<string, int> номер счёта => сколько
     */
    public static function parse(string $text): array
    {
        $out = [];
        foreach (preg_split('/[\r\n;]+/u', $text) ?: [] as $line) {
            $line = (string) preg_replace('/(?<!\d)\d{1,2}\.\d{1,2}\.\d{2,4}(?!\d)/u', ' ', $line);
            // Число, перед которым нет буквы («М12345», «Лифт-24» — не счёт и не количество).
            preg_match_all('/(?<![\p{L}\d])(?<!\p{L}-)(\d+)(?!\d)\s*(шт)?/u', $line, $m, PREG_SET_ORDER);
            $last = null;
            $counted = [];
            foreach ($m as $token) {
                $isQuantity = ! empty($token[2]) || strlen($token[1]) < 3;
                if (! $isQuantity) {
                    $last = ltrim($token[1], '0') ?: $token[1];
                    $out[$last] = ($out[$last] ?? 0) + 1;
                } elseif ($last !== null && ! isset($counted[$last]) && (int) $token[1] > 0) {
                    $out[$last] += (int) $token[1] - 1;
                    $counted[$last] = true;
                }
            }
        }

        return $out;
    }

    /**
     * Что будет, если внести список: чья запись закроется. Записей по счёту нет — предлагаем записавшихся, чей это счёт
     * (e-mail, телефон, контрагент), иначе выдача пишется без списка на клиента счёта.
     *
     * @return list<array{number: string, quantity: int, client: ?string, lines: list<array{r: CalendarGiftRecipient, quantity: int}>, left: int, options: Collection<int, CalendarGiftRecipient>, default: string, issued: bool}>
     */
    public function preview(string $text): array
    {
        $list = self::parse($text);
        if ($list === []) {
            return [];
        }
        $numbers = array_map('strval', array_keys($list));
        $invoices = $this->matcher->byNumbers($numbers);
        $all = CalendarGiftRecipient::query()->current()->where('delivery', CalendarGiftRecipient::DELIVERY_WITH_ORDER)
            ->where('status', '!=', CalendarGiftRecipient::STATUS_CANCELLED)->with('chat')->orderBy('id')->get();
        $byInvoice = $all->whereNotNull('invoice_number')->groupBy('invoice_number');

        $candidates = [];
        $free = $all->filter(fn ($r) => ! $r->isIssued() && $r->invoice_number === null)->values();
        foreach ($this->matcher->suggest($free) as $id => $found) {
            foreach ($found as $f) {
                $candidates[(string) $f['invoice']->invoice_number][$f['sure'] ? 'sure' : 'similar'][] = $id;
            }
        }

        $rows = [];
        foreach ($list as $number => $quantity) {
            $number = (string) $number;
            $mine = $byInvoice->get($number, collect());
            $waiting = $mine->reject(fn ($r) => $r->isIssued())->values();
            $issued = $waiting->isEmpty() && $mine->isNotEmpty();
            $lines = self::allot($waiting, $quantity);
            $sure = $candidates[$number]['sure'] ?? [];
            $options = $free->whereIn('id', array_merge($sure, $candidates[$number]['similar'] ?? []))->values();
            $rows[] = [
                'number' => $number,
                'quantity' => $quantity,
                'client' => CalendarInvoiceMatcher::client($invoices->get($number)),
                'lines' => $lines,
                'left' => $waiting->count() - count($lines),
                'options' => $waiting->isEmpty() && ! $issued ? $options : collect(),
                'default' => match (true) {
                    $issued, ! $invoices->has($number) => self::SKIP,
                    $sure !== [] => (string) $sure[0],
                    default => self::OUTSIDE,
                },
                'issued' => $issued,
            ];
        }

        return $rows;
    }

    /**
     * Внести список: записи по счёту закрываются по порядку, лишнее — к последней. По счёту без записи — как
     * выбрал сотрудник ($choices): запись клиента, «без списка» или пропустить.
     *
     * @param  array<string, string>  $choices  номер => id записи | outside | skip
     * @param  string  $from  откуда отправили: CalendarGiftRecipient::FROM_WAREHOUSE или FROM_OFFICE_ORDER
     * @return array{issued: int, outside: int, skipped: list<string>} issued и outside — штук
     */
    public function apply(string $text, array $choices, User $by, string $from = CalendarGiftRecipient::FROM_WAREHOUSE): array
    {
        $result = ['issued' => 0, 'outside' => 0, 'skipped' => []];
        foreach ($this->preview($text) as $row) {
            $number = $row['number'];
            if ($row['lines'] !== []) {
                foreach ($row['lines'] as $line) {
                    $result['issued'] += $this->gifts->issue($line['r'], $by, $line['quantity'], $from) !== null ? $line['quantity'] : 0;
                }

                continue;
            }
            $choice = $row['issued'] ? self::SKIP : (string) ($choices[$number] ?? $row['default']);
            if ($choice === self::OUTSIDE) {
                $r = $this->outside($number, $row, $by, $from);
                $this->gifts->issue($r, $by, $row['quantity'], $from);
                $result['outside'] += $row['quantity'];
            } elseif (($r = $row['options']->firstWhere('id', (int) $choice)) !== null) {
                $r->forceFill(['invoice_number' => $number])->save();
                $result['issued'] += $this->gifts->issue($r, $by, $row['quantity'], $from) !== null ? $row['quantity'] : 0;
            } else {
                $result['skipped'][] = $number;
            }
        }

        return $result;
    }

    /**
     * Отправленное по счёту — между записями с этим счётом: каждой, сколько в ней указано, остаток — последней; кому не
     * хватило — ждут дальше.
     *
     * @param  Collection<int, CalendarGiftRecipient>  $waiting
     * @return list<array{r: CalendarGiftRecipient, quantity: int}>
     */
    private static function allot(Collection $waiting, int $quantity): array
    {
        $lines = [];
        foreach ($waiting as $r) {
            if ($quantity <= 0) {
                break;
            }
            $q = min(max(1, (int) $r->quantity), $quantity);
            $lines[] = ['r' => $r, 'quantity' => $q];
            $quantity -= $q;
        }
        if ($lines !== [] && $quantity > 0) {
            $lines[count($lines) - 1]['quantity'] += $quantity;
        }

        return $lines;
    }

    /** @param  array<string, mixed>  $row */
    private function outside(string $number, array $row, User $by, string $from): CalendarGiftRecipient
    {
        $request = $this->matcher->byNumbers([$number])->get($number)?->request;

        return $this->gifts->giveWithoutList([
            'company_name' => $row['client'] ?? 'Счёт № '.$number,
            'contact_name' => $request?->client_name ?: ($row['client'] ?? 'Счёт № '.$number),
            'phone' => $request?->client_email,
            'organization_id' => $request?->organization_id,
            'quantity' => $row['quantity'],
            'invoice_number' => $number,
            'source' => $from === CalendarGiftRecipient::FROM_WAREHOUSE ? CalendarGiftRecipient::SOURCE_WAREHOUSE : CalendarGiftRecipient::SOURCE_MANAGER,
        ], $by);
    }
}
