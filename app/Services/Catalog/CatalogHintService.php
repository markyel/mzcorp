<?php

namespace App\Services\Catalog;

use App\Models\CatalogItem;
use App\Models\RequestItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Подсказки каталога к позициям без карточки — перед запросом поставщикам (24.12.2026). За месяц 373 позиции ушли
 * поставщикам текстом, у 77 карточка в каталоге уже была; в нескольких M-артикул стоял прямо в тексте позиции
 * (MZ2026-04911: M07033). Ничего не привязывает — решает человек.
 *
 *   exact()   — M-артикул назван в позиции или артикул производителя совпал целиком. Мгновенно, почти без ошибок
 *               (на тех 77 — 12 подсказок, 11 верных; на 120 новых товарах — одна лишняя);
 *   similar() — ближайшие по смыслу. Верная карточка в первых трёх примерно в трети случаев, а мера сходства верные
 *               от неверных не отличает, — поэтому просто список «посмотрите», без предупреждений.
 */
class CatalogHintService
{
    /** Короче — размеры и номиналы («220В», «D330»), а не артикулы. */
    private const MIN_ARTICLE = 5;

    private const MIN_NAME_TOKEN = 6;

    private const SIMILAR_PER_ITEM = 3;

    private const SIMILAR_CACHE_MINUTES = 60;

    /** Один и тот же код у десятков карточек (общий артикул серии) ничего не подсказывает. */
    private const MAX_EXACT = 3;

    public function __construct(private readonly CatalogEmbeddingService $embeddings) {}

    /**
     * @param  Collection<int, RequestItem>  $items  без карточки каталога
     * @return array<int, list<array{card: CatalogItem, by: string, code: string}>> request_item_id => карточки; by: sku | article
     */
    public function exact(Collection $items): array
    {
        $codes = [];
        foreach ($items as $it) {
            if ($it->catalog_item_id === null) {
                $codes[(int) $it->id] = self::codes((string) $it->parsed_name, (string) $it->parsed_article);
            }
        }
        $skus = array_values(array_unique(array_merge([], ...array_column($codes, 'skus'))));
        $articles = array_values(array_unique(array_merge([], ...array_column($codes, 'articles'))));
        if ($skus === [] && $articles === []) {
            return [];
        }

        $cards = CatalogItem::query()->where('is_active', true)
            ->where(function ($q) use ($skus, $articles) {
                $q->whereIn('sku', $skus)->orWhereIn('brand_article_normalized', $articles);
                foreach ($articles as $a) {
                    $q->orWhere('articles_search', 'like', '%'.$a.'%'); // GIN trgm; точное равенство — ниже
                }
            })
            ->orderBy('sku')->limit(300)->get(['id', 'sku', 'name', 'brand', 'brand_article', 'brand_article_normalized', 'articles_search', 'photo_url']);

        $out = [];
        foreach ($items as $it) {
            if (! isset($codes[(int) $it->id])) {
                continue;
            }
            ['skus' => $own, 'articles' => $arts] = $codes[(int) $it->id];
            $rejected = CatalogResolutionService::rejectedCards($it);
            $bySku = $byArticle = [];
            foreach ($cards as $card) {
                if (in_array((int) $card->id, $rejected, true)) {
                    continue; // менеджер уже снял эту карточку с позиции
                }
                if (in_array($card->sku, $own, true)) {
                    $bySku[] = ['card' => $card, 'by' => 'sku', 'code' => (string) $card->sku];

                    continue;
                }
                $has = array_filter([(string) $card->brand_article_normalized, ...explode('|', (string) $card->articles_search)]);
                if (($hit = array_values(array_intersect($arts, $has))) !== []) {
                    $byArticle[] = ['card' => $card, 'by' => 'article', 'code' => (string) $hit[0]];
                }
            }
            $found = count($byArticle) <= self::MAX_EXACT ? [...$bySku, ...$byArticle] : $bySku;
            if ($found !== []) {
                $out[(int) $it->id] = array_slice($found, 0, self::MAX_EXACT);
            }
        }

        return $out;
    }

    /**
     * @param  Collection<int, RequestItem>  $items  без карточки каталога
     * @return array<int, list<CatalogItem>> request_item_id => похожие карточки
     */
    public function similar(Collection $items): array
    {
        $items = $items->filter(fn (RequestItem $it) => $it->catalog_item_id === null)->keyBy('id');
        $near = $this->embeddings->nearestByMeaning($items->map(fn (RequestItem $it) => $this->embeddings->buildQueryText($it))->all(), self::SIMILAR_PER_ITEM * 2);
        $cards = CatalogItem::query()->whereIn('id', collect($near)->flatten(1)->pluck('catalog_id')->unique())
            ->get(['id', 'sku', 'name', 'brand', 'brand_article', 'photo_url'])->keyBy('id');

        $out = [];
        foreach ($near as $id => $rows) {
            $skip = CatalogResolutionService::rejectedCards($items[$id]);
            $asked = self::numbers((string) $items[$id]->parsed_name);
            $list = collect($rows)->reject(fn ($r) => in_array($r['catalog_id'], $skip, true))
                ->map(fn ($r) => $cards->get($r['catalog_id']))->filter()
                ->sortByDesc(fn (CatalogItem $c) => count(array_intersect($asked, self::numbers((string) $c->name)))) // при равенстве — прежний порядок
                ->take(self::SIMILAR_PER_ITEM)->values()->all();
            if ($list !== []) {
                $out[(int) $id] = $list;
            }
        }

        return $out;
    }

    /**
     * Что показать у позиции без карточки: сначала карточки, между которыми остановился подбор (CardChoiceService),
     * затем похожие по смыслу. Варианты одной детали — только они: подходит каждая, остальное отвлекает.
     *
     * @param  Collection<int, RequestItem>  $items  без карточки каталога
     * @return array<int, list<CatalogItem>> request_item_id => карточки
     */
    public function near(Collection $items): array
    {
        $items = $items->filter(fn (RequestItem $it) => $it->catalog_item_id === null)->keyBy('id');
        $chosen = $items->map(fn (RequestItem $it) => CardChoiceService::cardIds($it))->all();
        $cards = CatalogItem::query()->where('is_active', true)->whereIn('id', array_merge([], ...array_values($chosen)))->get()->keyBy('id');
        $own = array_map(fn (array $ids) => array_values(array_filter(array_map(fn (int $id) => $cards->get($id), $ids))), $chosen);

        $similar = $this->similarRemembered($items->reject(fn (RequestItem $it) => $own[$it->id] !== [] && CardChoiceService::cardIds($it, CardChoiceService::VARIANTS) !== []));
        $out = [];
        foreach ($own as $id => $list) {
            $out[$id] = collect([...$list, ...($similar[$id] ?? [])])->unique('id')->values()->all();
        }

        return $out;
    }

    /**
     * То же, что similar(), но посчитанное помнит час: позицию открыли снова — не считаем заново; правка названия,
     * артикула или бренда — считаем. Только действующие карточки, со всеми полями.
     *
     * @param  Collection<int, RequestItem>  $items  без карточки каталога
     * @return array<int, list<CatalogItem>> request_item_id => похожие карточки
     */
    public function similarRemembered(Collection $items): array
    {
        $items = $items->keyBy('id');
        if ($items->isEmpty()) {
            return [];
        }
        $keys = $items->map(fn (RequestItem $it) => 'catalog-similar:'.$it->id.':'.md5($it->parsed_name.'|'.$it->parsed_article.'|'.$it->parsed_brand))->all();
        $known = Cache::many(array_values($keys));
        $ids = array_map(fn (string $k) => $known[$k] ?? null, $keys);
        $new = $items->filter(fn (RequestItem $it) => $ids[$it->id] === null);
        if ($new->isNotEmpty()) {
            foreach ($this->similar($new) as $id => $cards) { // не нашлось ничего — не помним: возможен сбой поиска по смыслу
                $ids[$id] = array_map(fn (CatalogItem $c) => (int) $c->id, $cards);
                Cache::put($keys[$id], $ids[$id], now()->addMinutes(self::SIMILAR_CACHE_MINUTES));
            }
        }
        $cards = CatalogItem::query()->where('is_active', true)->whereIn('id', array_merge([], ...array_values(array_filter($ids))))->get()->keyBy('id');

        return array_map(fn ($list) => array_values(array_filter(array_map(fn ($id) => $cards->get($id), $list ?? []))), $ids);
    }

    /**
     * Числа названия: «0,1 мкФ 100 Ом» => 0.1, 100. Смысл номиналов не различает (0,33 мкФ стояла выше точной 0,1),
     * поэтому среди похожих первыми — где тех же чисел больше: верная в первой тройке 62 раза из 240 против 58.
     *
     * @return list<string>
     */
    private static function numbers(string $name): array
    {
        preg_match_all('/\d+(?:[.,]\d+)?/', $name, $m);

        return array_values(array_unique(array_map(fn (string $n) => (string) (float) str_replace(',', '.', $n), $m[0])));
    }

    /**
     * M-артикулы и артикулы производителя, названные в позиции.
     *
     * @return array{skus: list<string>, articles: list<string>}
     */
    public static function codes(string $name, string $article): array
    {
        $skus = [];
        if (preg_match_all('/(?<![\p{L}\p{N}])[MМmм]\s?(\d{5})(?!\d)/u', $name.' '.$article, $m)) {
            foreach ($m[1] as $digits) {
                $skus['M'.$digits] = true;
            }
        }
        $articles = [];
        $add = function (string $token, int $min, int $digits) use (&$articles, $skus) {
            $norm = (string) CatalogImportService::normalizeArticle($token);
            if (mb_strlen($norm) >= $min && preg_match_all('/\d/', $norm) >= $digits && ! isset($skus[$norm]) && ! LocalSupplierCodePattern::isLocalToken($token)) {
                $articles[$norm] = true;
            }
        };
        foreach (preg_split('/[,;]+/u', $article) ?: [] as $part) {
            $add($part, self::MIN_ARTICLE, 2);
            foreach (explode('/', $part) as $piece) {
                $add($piece, self::MIN_ARTICLE, 2);
            }
        }
        foreach (preg_split('/[\s,;()"«»]+/u', $name) ?: [] as $token) {
            // «550х4х12», «1000x400мм» — размеры.
            if (! preg_match('/^[DdLl]?=?\d+([.,]\d+)?([xXхХ*]\d+([.,]\d+)?)+\p{L}*$/u', $token)) {
                $add($token, self::MIN_NAME_TOKEN, 4);
            }
        }

        return ['skus' => array_keys($skus), 'articles' => array_map('strval', array_keys($articles))];
    }
}
