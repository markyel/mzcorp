<?php

namespace App\Services\Request\Dialog;

use App\Models\Request;
use App\Models\RequestDialog;
use App\Models\RequestPicture;
use App\Models\RequestShadowCheck;
use App\Services\Calendar\RussianWorkingDayService;
use App\Services\Request\Picture\RequestPictureBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Сверка с реальностью тени и боевой картины (решение владельца продукта 09.12.2026: тень переключаем в бой, когда она
 * угадывает «чей ход» не хуже боевой и не ниже 90%).
 *
 * Утром рабочего дня — снимок по каждой открытой заявке тени: чей ход на линии с клиентом (мы должны клиенту / клиент
 * нам / никто) и ждём ли поставщика — по тени и по боевой картине. Через services.request_dialog.check_days рабочих
 * дней — реальность: кто первым сдвинулся на линии с клиентом (наше письмо, сообщение, КП, счёт — «мы»; письмо,
 * сообщение, оплата клиента — «клиент»; никто — «тишина») и ответил ли поставщик (письмо, цена QuoteParts).
 * Автописьма и уведомления бота о статусе — не ход. Точность — по случаям, где кто-то сдвинулся.
 */
class ShadowRealityCheck
{
    public const TURNS = ['мы', 'клиент', 'никто'];

    public function __construct(
        private readonly RequestPictureBuilder $builder,
        private readonly RussianWorkingDayService $calendar,
    ) {}

    /** Чей ход по тени: «кто кому должен» тени (DialogState::owed). @return array{turn: string, supplier: bool} */
    public static function shadowTurn(array $owed): array
    {
        $is = fn (string $who, ?string $to = null) => array_filter($owed, fn ($o) => ($o['who'] ?? '') === $who && ($to === null || ($o['to'] ?? '') === $to)) !== [];

        return ['turn' => $is('мы', 'клиент') ? 'мы' : ($is('клиент') ? 'клиент' : 'никто'), 'supplier' => $is('поставщик')];
    }

    /** Чей ход по боевой картине (picture.owed: client / we / supplier). @return array{turn: string, supplier: bool} */
    public static function liveTurn(array $owed): array
    {
        $is = fn (string $who, ?string $to = null) => array_filter($owed, fn ($o) => ($o['who'] ?? '') === $who && ($to === null || ($o['to'] ?? '') === $to)) !== [];

        return ['turn' => $is('we', 'client') ? 'мы' : ($is('client') ? 'клиент' : 'никто'), 'supplier' => $is('supplier')];
    }

    /**
     * Реальность по событиям окна (по времени): первый ход на линии с клиентом; ответил ли поставщик.
     *
     * @param  list<array{at: string, actor: string, what: string}>  $events
     * @return array{turn: string, supplier: bool, first: ?array}
     */
    public static function realTurn(array $events): array
    {
        usort($events, fn ($a, $b) => strcmp($a['at'], $b['at']));
        $first = null;
        foreach ($events as $e) {
            if (in_array($e['actor'], ['мы', 'клиент'], true)) {
                $first = $e;
                break;
            }
        }

        return ['turn' => $first['actor'] ?? 'тишина', 'supplier' => array_filter($events, fn ($e) => $e['actor'] === 'поставщик') !== [], 'first' => $first];
    }

    /** Утренний снимок по открытым заявкам тени. @return int сколько снято */
    public function snapshot(?Carbon $at = null): int
    {
        $at = ($at ?? now())->copy()->startOfMinute();
        $n = 0;
        $dialogs = RequestDialog::query()->whereNotNull('state')->where('letters_done', '>', 0)->pluck('state', 'request_id');
        $pictures = RequestPicture::query()->whereIn('request_id', $dialogs->keys())->pluck('picture', 'request_id');
        $open = Request::query()->whereIn('id', $dialogs->keys())->whereNull('closed_at')->whereNull('merged_into_id')
            ->whereNotIn('status', ['closed_won', 'closed_lost'])->pluck('id');
        foreach ($open as $rid) {
            if (! isset($pictures[$rid])) {
                continue;
            }
            $shadowOwed = DialogState::fromArray((array) $dialogs[$rid])->owed();
            $liveOwed = array_values((array) (((array) $pictures[$rid])['owed'] ?? []));
            $s = self::shadowTurn($shadowOwed);
            $l = self::liveTurn($liveOwed);
            RequestShadowCheck::query()->firstOrCreate(['request_id' => $rid, 'taken_at' => $at], [
                'shadow_turn' => $s['turn'], 'live_turn' => $l['turn'], 'shadow_supplier' => $s['supplier'], 'live_supplier' => $l['supplier'],
                'shadow_owed' => array_map(fn ($o) => $o['who'].'→'.$o['to'].': '.$o['what'], $shadowOwed),
                'live_owed' => array_map(fn ($o) => ($o['who'] ?? '').'→'.($o['to'] ?? '').': '.($o['what'] ?? ''), $liveOwed),
            ]);
            $n++;
        }

        return $n;
    }

    /**
     * Подвести реальность. Первый ход на линии с клиентом засчитывается, как только случился (ждать окно незачем);
     * «тишина» и ответ поставщика — когда окно закрылось (поздний ответ поставщика не теряется). Подведено целиком —
     * resolved_at.
     *
     * @return int сколько снимков получили итог
     */
    public function resolve(): int
    {
        $days = max(1, (int) config('services.request_dialog.check_days', 3));
        $n = 0;
        foreach (RequestShadowCheck::query()->whereNull('resolved_at')->orderBy('id')->get() as $c) {
            $until = Carbon::parse($this->calendar->addBusinessDays($c->taken_at, $days));
            $closed = $until->isPast();
            $r = Request::query()->find($c->request_id);
            $real = self::realTurn($r ? $this->events($r, $c->taken_at, $closed ? $until : now()) : []);
            $fill = [];
            if ($c->real_turn === null && ($real['turn'] !== 'тишина' || $closed)) {
                $fill += ['real_turn' => $real['turn'], 'real_event' => $real['first']];
            }
            if ($closed) {
                $fill += ['real_supplier' => $real['supplier'], 'resolved_at' => now()];
            }
            if ($fill !== []) {
                $c->forceFill($fill)->save();
                $n++;
            }
        }

        return $n;
    }

    /** Ходы сторон по заявке за окно: письма и сообщения бота (без автописем и уведомлений), оплаты, цены QuoteParts. @return list<array> */
    public function events(Request $r, Carbon $from, Carbon $until): array
    {
        $in = fn (?string $at) => $at !== null && ($t = Carbon::parse($at))->gt($from) && $t->lte($until);
        $out = [];
        foreach ((array) ($this->builder->build($r)['letters'] ?? []) as $l) {
            $actor = match ($l['who'] ?? '') {
                'client', 'other' => 'клиент',
                'we_client' => str_ends_with((string) ($l['snippet'] ?? ''), '[notify]') ? null : 'мы',
                'supplier' => 'поставщик',
                default => null,
            };
            if ($actor !== null && ($l['request'] ?? null) === null && $in($l['at'] ?? null)) {
                $out[] = ['at' => (string) $l['at'], 'actor' => $actor, 'what' => ($l['channel'] ?? 'письмо').': '.mb_substr((string) ($l['snippet'] ?? ''), 0, 120)];
            }
        }
        foreach (DB::table('invoices')->where('request_id', $r->id)->whereNotNull('paid_at')->get(['invoice_number', 'paid_at']) as $i) {
            if ($in((string) $i->paid_at)) {
                $out[] = ['at' => RequestPictureBuilder::at($i->paid_at), 'actor' => 'клиент', 'what' => 'оплата счёта №'.$i->invoice_number];
            }
        }
        foreach (DB::table('quoteparts_offers')->where('request_id', $r->id)->get(['supplier_name', 'created_at']) as $o) {
            if ($in((string) $o->created_at)) {
                $out[] = ['at' => RequestPictureBuilder::at($o->created_at), 'actor' => 'поставщик', 'what' => 'цена QuoteParts от '.$o->supplier_name];
            }
        }

        return $out;
    }

    /**
     * Итог за период: точность «чей ход» тени и боевой по случаям, где кто-то сдвинулся; тишина; поставщик.
     *
     * @return array{checks: int, moved: int, silent: int, shadow: float, live: float, shadow_supplier: float, live_supplier: float, threshold: float}
     */
    public function summary(int $days): array
    {
        $rows = RequestShadowCheck::query()->whereNotNull('real_turn')->where('taken_at', '>=', now()->subDays($days))->get();
        $moved = $rows->where('real_turn', '!=', 'тишина');
        $sup = RequestShadowCheck::query()->whereNotNull('real_supplier')->where('taken_at', '>=', now()->subDays($days))->get();
        $pct = fn ($hit, $all) => $all > 0 ? round(100 * $hit / $all, 1) : 0.0;

        return [
            'checks' => $rows->count(), 'moved' => $moved->count(), 'silent' => $rows->count() - $moved->count(),
            'shadow' => $pct($moved->filter(fn ($c) => $c->shadow_turn === $c->real_turn)->count(), $moved->count()),
            'live' => $pct($moved->filter(fn ($c) => $c->live_turn === $c->real_turn)->count(), $moved->count()),
            'shadow_supplier' => $pct($sup->filter(fn ($c) => $c->shadow_supplier === $c->real_supplier)->count(), $sup->count()),
            'live_supplier' => $pct($sup->filter(fn ($c) => $c->live_supplier === $c->real_supplier)->count(), $sup->count()),
            'threshold' => (float) config('services.request_dialog.switch_threshold', 90),
        ];
    }
}
