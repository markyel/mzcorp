<?php

namespace App\Services\Catalog;

use App\Models\CatalogItem;
use Illuminate\Support\Facades\DB;

/**
 * Указатель «обозначение → карточки» (catalog_item_terms). Клиент и каталог разбираются одним PositionDesignations,
 * поэтому «LC1 D09 10», «LC1-D0910» и «LC1D0910» — один код.
 */
class CatalogTermIndex
{
    /** Код у десятков карточек (марка эскалатора, серия) карточку не определяет. */
    public const MAX_CODE_CARDS = 40;

    /** Слово у тысяч карточек («лифта») ничего не различает и только замедляет поиск. */
    private const MAX_TERM_CARDS = 6000;

    /** Сколько карточек по числу общих обозначений взять на точную оценку. */
    private const POOL = 150;

    /** Насколько противоречие отодвигает карточку: по тому, как часто оно у верных и у чужих (октябрь–ноябрь 2026). */
    private const PENALTY = ['label' => 1.6, 'volts' => 1.5, 'contacts' => 1.1, 'side' => 0.7, 'color' => 0.6, 'power' => 1.2, 'speed' => 1.2, 'direction' => 1.2];

    /**
     * Привести указатель к текущему каталогу. Пишет только отличия, повторный запуск ничего не меняет.
     *
     * @param  list<string>|null  $skus  только эти карточки; null — весь каталог
     * @return array{cards: int, added: int, removed: int}
     */
    public function sync(?array $skus = null): array
    {
        $stats = ['cards' => 0, 'added' => 0, 'removed' => 0];
        CatalogItem::query()->select(['id', 'name', 'brand_article_normalized', 'articles_search', 'is_active'])
            ->when($skus !== null, fn ($q) => $q->whereIn('sku', $skus))
            ->chunkById(1000, function ($cards) use (&$stats) {
                $have = [];
                foreach (DB::table('catalog_item_terms')->whereIn('catalog_item_id', $cards->pluck('id'))->get(['id', 'catalog_item_id', 'term']) as $row) {
                    $have[(int) $row->catalog_item_id][(string) $row->term] = (int) $row->id;
                }
                $add = $drop = [];
                foreach ($cards as $card) {
                    $stats['cards']++;
                    $old = $have[(int) $card->id] ?? [];
                    $new = $card->is_active ? self::termsOf($card) : [];
                    foreach ($new as $term) {
                        if (! isset($old[$term])) {
                            $add[] = ['catalog_item_id' => (int) $card->id, 'term' => $term];
                        }
                    }
                    array_push($drop, ...array_values(array_diff_key($old, array_flip($new))));
                }
                foreach (array_chunk($drop, 1000) as $ids) {
                    $stats['removed'] += DB::table('catalog_item_terms')->whereIn('id', $ids)->delete();
                }
                foreach (array_chunk($add, 2000) as $rows) {
                    $stats['added'] += DB::table('catalog_item_terms')->insertOrIgnore($rows);
                }
            });

        return $stats;
    }

    /**
     * Карточки, у которых код стоит в названии или среди артикулов.
     *
     * @param  list<string>  $codes
     * @return array<string, list<int>> код => id карточек; слишком общие коды пропущены
     */
    public function cards(array $codes): array
    {
        if ($codes === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('catalog_item_terms')->whereIn('term', array_map(fn ($c) => 'c:'.$c, $codes))->get(['term', 'catalog_item_id']) as $row) {
            $out[substr((string) $row->term, 2)][] = (int) $row->catalog_item_id;
        }

        return array_filter($out, fn ($ids) => count($ids) <= self::MAX_CODE_CARDS);
    }

    /**
     * Ближайшие карточки по обозначениям: редкое общее обозначение весит больше частого, противоречие отодвигает.
     *
     * @return list<array{card: CatalogItem, score: float}>
     */
    public function search(PositionDesignations $asked, int $limit): array
    {
        $terms = $asked->terms();
        if ($terms === []) {
            return [];
        }
        $counts = DB::table('catalog_item_terms')->whereIn('term', $terms)->groupBy('term')->selectRaw('term, count(*) as n')
            ->pluck('n', 'term')->filter(fn ($n) => $n <= self::MAX_TERM_CARDS);
        if ($counts->isEmpty()) {
            return [];
        }
        $total = max(1, CatalogItem::query()->where('is_active', true)->count());
        $weights = $counts->map(fn ($n) => log(1 + $total / $n));

        $sums = [];
        foreach (DB::table('catalog_item_terms')->whereIn('term', $counts->keys())->get(['catalog_item_id', 'term']) as $row) {
            $sums[(int) $row->catalog_item_id] = ($sums[(int) $row->catalog_item_id] ?? 0.0) + $weights[$row->term];
        }
        arsort($sums);
        $sums = array_slice($sums, 0, self::POOL, true);
        $out = [];
        foreach (CatalogItem::query()->where('is_active', true)->whereIn('id', array_keys($sums))->get() as $card) {
            $has = PositionDesignations::of((string) $card->name, null, true);
            $penalty = array_sum(array_map(fn ($k) => self::PENALTY[$k], $asked->conflicts($has)));
            $penalty += $asked->sizesDiffer($has) ? 0.5 : ($asked->mm !== [] && array_diff($asked->mm, $has->mm) === [] ? -0.4 : 0.0);
            $penalty += $asked->head !== null && ! in_array($asked->head, [$has->head, PositionDesignations::head((string) $card->part_type)], true) ? 0.35 : 0.0;
            $out[] = ['card' => $card, 'score' => $sums[(int) $card->id] / sqrt(count(self::termsOf($card)) + 3) * exp(-$penalty)];
        }
        usort($out, fn ($a, $b) => $b['score'] <=> $a['score'] ?: $a['card']->id <=> $b['card']->id);

        return array_slice($out, 0, $limit);
    }

    /** @return list<string> */
    public static function termsOf(CatalogItem $card): array
    {
        $articles = array_filter(array_map(CatalogImportService::normalizeArticle(...), [(string) $card->brand_article_normalized, ...explode('|', (string) $card->articles_search)]), fn ($a) => mb_strlen((string) $a) >= PositionDesignations::MIN_CODE);
        $terms = [...PositionDesignations::of((string) $card->name, null, true)->terms(), ...array_map(fn ($a) => 'c:'.$a, $articles)];

        return array_values(array_unique(array_filter($terms, fn ($t) => mb_strlen($t) <= 80)));
    }
}
