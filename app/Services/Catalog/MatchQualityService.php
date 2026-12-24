<?php

namespace App\Services\Catalog;

use App\Models\CatalogItem;
use App\Models\CatalogMatchQualityWeek;
use App\Models\RequestSignal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Насколько верно система сама подбирает карточки: первая карточка, поставленная автоматически до КП, против карточки
 * в КП менеджера. По неделям прихода позиции и по тому, что прислал клиент, — видно, помогла ли правка подбора.
 *
 * Та же мера, что в разборе 24.12.2026 (2 702 позиции: верно 72 %, другая 6 %, не подобрала 23 %). КП — не идеальная
 * истина: менеджер мог предложить аналог, а мог и оставить карточку, которую поставила система.
 */
class MatchQualityService
{
    /** Виды запроса: что клиент прислал про деталь. */
    public const KINDS = [
        'sku' => 'M-артикул',
        'article' => 'Другой артикул',
        'name_numbers' => 'Название с числами',
        'name' => 'Только название',
    ];

    /** Журнал сигналов заявки (первая карточка от системы) полон с этого дня. */
    public const SINCE = '2026-12-10';

    /** КП приходит позже письма, поэтому последние недели пересчитываются. */
    public const RECOUNT_WEEKS = 5;

    /** Позиции не из письма клиента: карточка у них не от подбора. */
    private const NOT_FROM_CLIENT = ['own_quote_seed', 'cited_quote', 'outbound_invoice', 'successor_from_parent', 'inherited_from_parent', 'manual'];

    /** @return int сколько недель пересчитано */
    public function recount(int $weeks = self::RECOUNT_WEEKS): int
    {
        $week = CarbonImmutable::now()->startOfWeek()->subWeeks(max(1, $weeks) - 1);
        $done = 0;
        for (; $week->lte(CarbonImmutable::now()); $week = $week->addWeek()) {
            if ($week->addWeek()->lte(CarbonImmutable::parse(self::SINCE))) {
                continue;
            }
            foreach ($this->count($week->max(self::SINCE), $week->addWeek()) as $kind => $n) {
                CatalogMatchQualityWeek::query()->updateOrCreate(['week_start' => $week->toDateString(), 'kind' => $kind], $n);
            }
            $done++;
        }

        return $done;
    }

    /**
     * Позиции, пришедшие в [from, to), по которым в КП есть карточка.
     *
     * @return array<string, array{matched: int, other: int, missed: int, suggested: int, suggested_right: int}> вид
     *         запроса => счёт; suggested — подбор не поставил сам, а предложил карточку на подтверждение
     */
    public function count(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = array_map(fn () => ['matched' => 0, 'other' => 0, 'missed' => 0, 'suggested' => 0, 'suggested_right' => 0], self::KINDS);
        $quoted = DB::table('request_items as i')
            ->join('outbound_quote_items as o', 'o.matched_request_item_id', '=', 'i.id')
            ->whereNotNull('o.matched_catalog_item_id')
            ->where('i.created_at', '>=', $from)->where('i.created_at', '<', $to)
            ->where(fn ($q) => $q->whereNull('i.data_source')->orWhereNotIn('i.data_source', self::NOT_FROM_CLIENT))
            ->get(['i.id', 'i.parsed_name', 'i.parsed_article', 'o.matched_catalog_item_id as card', 'o.created_at as quoted_at'])
            ->groupBy('id');
        if ($quoted->isEmpty()) {
            return $out;
        }

        $auto = $this->firstAutoCards($quoted, [RequestSignal::ITEM_ADDED, RequestSignal::ITEM_MATCHED]);
        $offered = $this->firstAutoCards($quoted, [RequestSignal::ITEM_SUGGESTED], byAnyone: true);
        $final = $this->replacements($quoted->flatten(1)->pluck('card')->merge($auto)->merge($offered)->unique());
        foreach ($quoted as $id => $lines) {
            $quotedIt = fn (int $card) => $lines->contains(fn ($l) => ($final[$l->card] ?? $l->card) === ($final[$card] ?? $card));
            $kind = self::kind((string) $lines[0]->parsed_name, (string) $lines[0]->parsed_article);
            $result = match (true) {
                isset($auto[$id]) => $quotedIt($auto[$id]) ? 'matched' : 'other',
                isset($offered[$id]) => 'suggested',
                default => 'missed',
            };
            $out[$kind][$result]++;
            if ($result === 'suggested' && $quotedIt($offered[$id])) {
                $out[$kind]['suggested_right']++;
            }
        }

        return $out;
    }

    /** Что клиент прислал про деталь. */
    public static function kind(string $name, string $article): string
    {
        return match (true) {
            preg_match('/(?<![\p{L}\p{N}])[MМ]\s?\d{5}(?!\d)/u', $article.' '.$name) === 1 => 'sku',
            trim($article) !== '' && ! LocalSupplierCodePattern::isAllLocal($article) => 'article',
            preg_match('/\d/', $name) === 1 => 'name_numbers',
            default => 'name',
        };
    }

    /**
     * Для страницы: итог за последние недели и доля верных по каждой неделе.
     *
     * @return array{kinds: array<string, array{label: string, quoted: int, matched: int, other: int, missed: int, suggested: int, suggested_right: int, weeks: array<string, ?int>}>, weeks: list<string>, summed: int, counted_at: ?\Illuminate\Support\Carbon}
     */
    public function table(int $weeks = 8, int $summed = 4): array
    {
        $rows = CatalogMatchQualityWeek::query()->where('week_start', '>=', CarbonImmutable::now()->startOfWeek()->subWeeks($weeks - 1)->toDateString())->orderBy('week_start')->get();
        $all = $rows->map(fn (CatalogMatchQualityWeek $r) => $r->week_start->toDateString())->unique()->values()->all();
        $last = array_slice($all, -$summed);
        $line = fn (string $label, Collection $mine) => [
            'label' => $label,
            'quoted' => ($sum = $mine->filter(fn ($r) => in_array($r->week_start->toDateString(), $last, true)))->sum(fn ($r) => $r->quoted()),
            'matched' => $sum->sum('matched'),
            'other' => $sum->sum('other'),
            'missed' => $sum->sum('missed'),
            'suggested' => $sum->sum('suggested'),
            'suggested_right' => $sum->sum('suggested_right'),
            'weeks' => array_combine($all, array_map(function (string $w) use ($mine) {
                $at = $mine->filter(fn ($r) => $r->week_start->toDateString() === $w);
                $n = $at->sum(fn ($r) => $r->quoted());

                return $n > 0 ? (int) round(100 * $at->sum('matched') / $n) : null;
            }, $all)),
        ];
        $kinds = [];
        foreach (self::KINDS as $kind => $label) {
            $kinds[$kind] = $line($label, $rows->where('kind', $kind));
        }
        $kinds['total'] = $line('Всего', $rows);

        return ['kinds' => $kinds, 'weeks' => $all, 'summed' => count($last), 'counted_at' => $rows->max('updated_at')];
    }

    /**
     * Первая карточка, которую поставила (или предложила) система до первого КП с этой позицией.
     *
     * @param  Collection<int, Collection<int, object>>  $quoted
     * @param  list<string>  $kinds  виды сигналов
     * @param  bool  $byAnyone  и там, где подбор запустил менеджер
     * @return array<int, int> request_item_id => catalog_item_id
     */
    private function firstAutoCards(Collection $quoted, array $kinds, bool $byAnyone = false): array
    {
        $first = $quoted->map(fn (Collection $lines) => (string) $lines->min('quoted_at'));
        $auto = [];
        foreach ($first->keys()->chunk(1000) as $ids) {
            $signals = RequestSignal::query()->whereIn('request_item_id', $ids)
                ->when(! $byAnyone, fn ($q) => $q->whereNull('user_id'))->whereIn('kind', $kinds)
                ->orderBy('at')->orderBy('id')->get(['id', 'request_item_id', 'at', 'payload']);
            foreach ($signals as $s) {
                $card = (int) ($s->payload['catalog_item_id'] ?? 0);
                if ($card > 0 && $s->at->format('Y-m-d H:i:s') < $first[$s->request_item_id]) {
                    $auto[(int) $s->request_item_id] ??= $card;
                }
            }
        }

        return $auto;
    }

    /** @return array<int, int> снятая карточка «ЗАМЕНЕНО НА …» => её замена */
    private function replacements(Collection $ids): array
    {
        return CatalogItem::query()->whereIn('id', $ids)->where('name', 'like', '%ЗАМЕНЕН%')->get()
            ->mapWithKeys(fn (CatalogItem $c) => [(int) $c->id => (int) CatalogResolutionService::followReplacement($c)->id])->all();
    }
}
