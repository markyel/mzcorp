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

    /** Клиент торопит нас — значит, наш долг был: «есть информация?», «напоминаю», «когда будет КП?». */
    public const CLIENT_PING = '/(?:есть\s+(?:ли\s+)?(?:какая-?\s*(?:то|нибудь)\s+)?(?:информац|новост|подвижк|перспектив)|какие\s+новости|напомина|повторно\s+(?:обращ|направля|прошу)|когда\s+(?:будет|ждать|ожидать|сможете)|жд[её]м\s+(?:ваш\p{L}*\s+)?(?:кп|предложени|сч[её]т)|жд[её]м\s+(?:ваш\p{L}*\s+)?ответ\p{L}*\s+(?:от\s+вас|по\s+(?:кп|запрос|цен))|по\s+(?:нашему|моему|этому)\s+запросу\s*\?)/iu';

    /** Наше «напоминаем о КП, актуально ли» — мы ждём клиента, своего долга этим не снимаем. */
    public const OUR_PING = '/(?:напомина|актуальн\p{L}*\s+(?:ли|ещё|еще)|получили\s+ли|есть\s+ли\s+решение|рассмотрели\s+ли|удалось\s+ли\s+рассмотреть)/iu';

    /**
     * Долги сторон в реальности окна — по каждой стороне отдельно: «должны оба» — нормальное состояние, а не «должны
     * мы» (решение владельца продукта 15.12.2026). Наш долг был, если мы сделали свой шаг клиенту — не ответ на новое
     * письмо клиента этого окна и не напоминание о своём КП, — или клиент нас торопил. Долг клиента был, если клиент
     * сделал свой шаг (ответ на наш давний вопрос, оплата, решение) — не ответ на наше новое письмо окна.
     * «Ответ на новое письмо» — по цепочке почты (answers_new); где её нет (мессенджер, оплата) — был ли раньше в окне
     * ход другой стороны.
     *
     * @param  list<array{at: string, actor: string, what: string, answers_new?: ?bool}>  $events
     * @return array{we: bool, client: bool, we_event: ?array, client_event: ?array, moved: bool}
     */
    public static function sideDebts(array $events): array
    {
        usort($events, fn ($a, $b) => strcmp($a['at'], $b['at']));
        $seen = ['мы' => false, 'клиент' => false];
        $we = null;
        $client = null;
        foreach ($events as $e) {
            $actor = $e['actor'];
            if (! isset($seen[$actor])) {
                continue;
            }
            $other = $actor === 'мы' ? 'клиент' : 'мы';
            $answersNew = $e['answers_new'] ?? $seen[$other];
            $text = (string) ($e['what'] ?? '');
            if ($actor === 'мы' && ! $answersNew && ! preg_match(self::OUR_PING, $text)) {
                $we ??= $e;
            }
            if ($actor === 'клиент') {
                if (preg_match(self::CLIENT_PING, $text)) {
                    $we ??= $e;
                } elseif (! $answersNew) {
                    $client ??= $e;
                }
            }
            $seen[$actor] = true;
        }

        return ['we' => $we !== null, 'client' => $client !== null, 'we_event' => $we, 'client_event' => $client, 'moved' => $seen['мы'] || $seen['клиент']];
    }

    /** Долги сторон по снимку (тень: мы→клиент / клиент→мы; боевая: we→client / client→we). @return array{we: bool, client: bool} */
    public static function predictedDebts(array $owed): array
    {
        $has = fn (array $prefixes) => array_filter($owed, fn ($o) => array_filter($prefixes, fn ($p) => str_starts_with((string) $o, $p)) !== []) !== [];

        return ['we' => $has(['мы→клиент', 'we→client']), 'client' => $has(['клиент→мы', 'client→we'])];
    }

    /**
     * Подвести реальность. Первый ход на линии с клиентом засчитывается, как только случился (ждать окно незачем);
     * «тишина» и ответ поставщика — когда окно закрылось (поздний ответ поставщика не теряется). Долги сторон: «был» —
     * как только случился свой шаг стороны, «не было» — когда окно закрылось. Подведено целиком — resolved_at.
     * $rescore — пересчитать долги сторон по снимкам за столько дней (правила реальности сменились).
     *
     * @return int сколько снимков получили итог
     */
    public function resolve(?int $rescore = null): int
    {
        $days = max(1, (int) config('services.request_dialog.check_days', 3));
        $n = 0;
        $q = $rescore !== null
            ? RequestShadowCheck::query()->where('taken_at', '>=', now()->subDays($rescore))
            : RequestShadowCheck::query()->whereNull('resolved_at');
        foreach ($q->orderBy('id')->get() as $c) {
            $until = Carbon::parse($this->calendar->addBusinessDays($c->taken_at, $days));
            $closed = $until->isPast();
            $r = Request::query()->find($c->request_id);
            $events = $r ? $this->events($r, $c->taken_at, $closed ? $until : now()) : [];
            $real = self::realTurn($events);
            $sides = self::sideDebts($events);
            $fill = [];
            if ($rescore === null && $c->real_turn === null && ($real['turn'] !== 'тишина' || $closed)) {
                $fill += ['real_turn' => $real['turn'], 'real_event' => $real['first']];
            }
            foreach (['we' => 'real_we', 'client' => 'real_client'] as $side => $col) {
                if ($sides[$side] || $closed) {
                    $fill += [$col => $sides[$side], $col.'_event' => $sides[$side.'_event']];
                } elseif ($rescore !== null) {
                    $fill += [$col => null, $col.'_event' => null];
                }
            }
            if ($closed && $rescore === null) {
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
        $letters = (array) ($this->builder->build($r)['letters'] ?? []);
        $actorOf = fn (array $l) => match ($l['who'] ?? '') {
            'client', 'other' => 'клиент',
            'we_client' => str_ends_with((string) ($l['snippet'] ?? ''), '[notify]') ? null : 'мы',
            'supplier' => 'поставщик',
            default => null,
        };
        // Цепочка почты: на чьё письмо и когда отвечает письмо окна (In-Reply-To → Message-ID писем заявки).
        $byId = [];
        foreach ($letters as $l) {
            if (is_int($l['id'] ?? null)) {
                $byId[$l['id']] = $l;
            }
        }
        $mails = $byId === [] ? collect() : \App\Models\EmailMessage::withHistory()->withoutRawSource()
            ->where(fn ($q) => $q->where('related_request_id', $r->id)->orWhereIn('id', array_keys($byId)))
            ->get(['id', 'message_id', 'in_reply_to', 'direction', 'sent_at']);
        $byMessageId = [];
        foreach ($mails as $m) {
            if ($m->message_id) {
                $l = $byId[$m->id] ?? null;
                $byMessageId[trim((string) $m->message_id, '<> ')] ??= [
                    'at' => $l['at'] ?? RequestPictureBuilder::at($m->sent_at),
                    'actor' => $l !== null ? $actorOf($l) : (($m->direction?->value ?? $m->direction) === 'outbound' ? 'мы' : 'клиент'),
                ];
            }
        }
        $replyTo = $mails->pluck('in_reply_to', 'id');
        $out = [];
        foreach ($letters as $l) {
            $actor = $actorOf($l);
            if ($actor !== null && ($l['request'] ?? null) === null && $in($l['at'] ?? null)) {
                $answersNew = null;
                $parent = is_int($l['id'] ?? null) && $replyTo->get($l['id']) ? ($byMessageId[trim((string) $replyTo->get($l['id']), '<> ')] ?? null) : null;
                if ($parent !== null) {
                    $answersNew = $parent['actor'] !== $actor && in_array($parent['actor'], ['мы', 'клиент'], true) && $in($parent['at']);
                }
                $out[] = ['at' => (string) $l['at'], 'actor' => $actor, 'what' => ($l['channel'] ?? 'письмо').': '.mb_substr((string) ($l['snippet'] ?? ''), 0, 120),
                    'answers_new' => $answersNew];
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
     * @return array{checks: int, moved: int, silent: int, shadow: float, live: float, shadow_supplier: float, live_supplier: float, threshold: float, sides: array}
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
            'sides' => $this->sidesSummary($days),
        ];
    }

    /**
     * Долги сторон за период — по подведённым снимкам, где на линии с клиентом кто-то сдвинулся: «сказано» — сколько
     * раз тень / боевая видели долг стороны, «верно» — из них долг был; «увидено» — из бывших долгов сколько видели.
     *
     * @return array<string, array<string, array{said: int, right: int, real: int, seen: int}>> [тень|боевая][мы|клиент]
     */
    public function sidesSummary(int $days): array
    {
        $rows = RequestShadowCheck::query()->whereNotNull('real_we')->whereNotNull('real_client')->where('taken_at', '>=', now()->subDays($days))
            ->whereNotNull('real_turn')->where('real_turn', '!=', 'тишина')->get();
        $out = [];
        foreach (['тень' => 'shadow_owed', 'боевая' => 'live_owed'] as $who => $col) {
            foreach (['мы' => ['we', 'real_we'], 'клиент' => ['client', 'real_client']] as $side => [$key, $real]) {
                $x = ['said' => 0, 'right' => 0, 'real' => 0, 'seen' => 0];
                foreach ($rows as $c) {
                    $said = self::predictedDebts((array) $c->{$col})[$key];
                    $x['said'] += (int) $said;
                    $x['right'] += (int) ($said && $c->{$real});
                    $x['real'] += (int) $c->{$real};
                    $x['seen'] += (int) ($said && $c->{$real});
                }
                $out[$who][$side] = $x;
            }
        }

        return $out;
    }
}
