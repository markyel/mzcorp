<?php

namespace App\Services\Catalog;

use App\Models\CatalogItem;
use App\Models\RequestItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Подбор карточки по обозначениям, а не по общей похожести названий (разбор 24.12.2026: сверка с КП за 09–24.12,
 * 1 445 позиций без M-артикула). Сначала понимаем, ЧТО просят (деталь, код, надпись кнопки, напряжение, размеры —
 * PositionDesignations), потом ищем карточку, которая этому не противоречит.
 *
 *   rank()        — несколько карточек с одним артикулом: какая ближе к словам клиента и прошлым КП;
 *   byNameCode()  — код из слов клиента стоит в названии карточки или среди её артикулов;
 *   similar()     — ближайшие карточки по обозначениям, кандидаты для модели;
 *   byPastQuotes()— этот код или название уже не раз выдавали одной карточкой.
 */
class CatalogDesignationMatcher
{
    /** Столько разных заявок с одной карточкой в КП, чтобы доверять истории без проверки. */
    public const MIN_PAST_QUOTES = 2;

    /** Доля этой карточки среди всех выданных по такому же коду. */
    private const MIN_PAST_SHARE = 0.6;

    /** Короче — серия или номинал («V3F25» — уже код, «250T» — ещё нет). */
    private const MIN_CODE = 5;

    private const MIN_NAME = 10;

    /** «6002RS», «2000R», «250T» — подшипник, модель лифта, марка каната: стоят у разных деталей, карточку не определяют. */
    private const WEAK_CODE = '/^\d{3,5}[A-Z]{1,2}$/';

    /** «(ДУБЛЬ M07999) …», «… (УЦЕНЕННЫЙ ТОВАР)» — при равных выбираем основную карточку. */
    private const SECONDARY = '/ДУБЛЬ|УЦЕН/ui';

    /** Противоречие любого из них — это другая деталь. Цвет — нет: «синяя» и «голубая» путают обе стороны. */
    private const HARD = ['label', 'side', 'volts', 'contacts', 'power', 'speed', 'direction'];

    public function __construct(private readonly CatalogTermIndex $index) {}

    /**
     * Карточки по близости к позиции, лучшая первой.
     *
     * @param  Collection<int, CatalogItem>  $cards
     * @return list<array{card: CatalogItem, score: float}>
     */
    public function rank(RequestItem $item, Collection $cards): array
    {
        $asked = $this->read($item);
        $past = $this->pastByCode($item);
        $out = [];
        foreach ($cards as $card) {
            $out[] = ['card' => $card, 'score' => self::score($asked, $card, $past[(int) $card->id] ?? 0)];
        }
        usort($out, fn ($a, $b) => $b['score'] <=> $a['score'] ?: strcmp((string) $a['card']->sku, (string) $b['card']->sku));

        return $out;
    }

    /**
     * Карточки, не менее похожие на просьбу, чем выбранная: есть хоть одна — выбор сомнителен.
     *
     * @param  Collection<int, CatalogItem>  $near  ближайшие по смыслу
     * @return list<CatalogItem> ближайшая первой
     */
    public function rivals(RequestItem $item, CatalogItem $pick, Collection $near, float $gap): array
    {
        $ranked = $this->rank($item, $near->reject(fn (CatalogItem $c) => $c->id === $pick->id)->push($pick)->values());
        $mine = collect($ranked)->first(fn (array $r) => $r['card']->id === $pick->id)['score'];

        return array_values(array_column(array_filter($ranked, fn (array $r) => $r['card']->id !== $pick->id && $mine - $r['score'] < $gap), 'card'));
    }

    /**
     * Один артикул у нескольких карточек — выбор за менеджером. Дубль и уценённая карточка основной не соперник.
     *
     * @param  Collection<int, CatalogItem>  $cards
     */
    public static function ambiguous(Collection $cards): bool
    {
        return $cards->reject(fn (CatalogItem $c) => preg_match(self::SECONDARY, (string) $c->name) === 1)->count() > 1
            || ($cards->count() > 1 && $cards->every(fn (CatalogItem $c) => preg_match(self::SECONDARY, (string) $c->name) === 1));
    }

    /**
     * Карточки, в названии которых стоит код клиента. sure — ставить без модели: карточка одна, деталь та же
     * (шкив ограничителя ≠ ограничитель), ни одно обозначение не противоречит. Иначе — кандидаты для модели.
     *
     * @return array{cards: list<CatalogItem>, code: string, sure: bool}|null
     */
    public function byNameCode(RequestItem $item): ?array
    {
        $asked = $this->read($item);
        foreach ([$asked->codes, $asked->joined] as $glued => $codes) {
            $codes = array_values(array_filter($codes, fn (string $c) => mb_strlen($c) >= self::MIN_CODE && preg_match('/\d.*\d/', $c) === 1));
            usort($codes, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
            $hits = $this->index->cards($codes);
            foreach ($codes as $code) {
                if (empty($hits[$code])) {
                    continue;
                }
                $fits = $this->active($item, $hits[$code])->filter(fn (CatalogItem $c) => ! self::contradicts($asked, $c));
                if ($fits->isEmpty()) {
                    continue;
                }
                $same = $fits->filter(fn (CatalogItem $c) => self::samePart($asked, $c));
                $cards = ($same->isNotEmpty() ? $same : $fits)->values();

                return [
                    'cards' => array_column($this->rank($item, $cards), 'card'),
                    'code' => $code,
                    // Склейка соседних слов чаще случайна (6 ошибок на 13) — только кандидат.
                    'sure' => $glued === 0 && preg_match(self::WEAK_CODE, $code) !== 1 && $same->count() === 1 && ! $asked->sizesDiffer(self::designations($same->first())),
                ];
            }
        }

        return null;
    }

    /**
     * Кандидаты для модели: ближайшие по обозначениям, без противоречащих.
     *
     * @return list<CatalogItem>
     */
    public function similar(RequestItem $item, int $limit): array
    {
        $asked = $this->read($item);
        $rejected = CatalogResolutionService::rejectedCards($item);
        $out = [];
        foreach ($this->index->search($asked, $limit * 2) as $hit) {
            if (! in_array((int) $hit['card']->id, $rejected, true) && ! self::contradicts($asked, $hit['card'])) {
                $out[] = $hit['card'];
            }
        }

        return array_slice($out, 0, $limit);
    }

    /** Карточка, которую по этому же коду или названию уже выдавали в КП. @return array{card: CatalogItem, quotes: int, by: string}|null */
    public function byPastQuotes(RequestItem $item): ?array
    {
        $asked = $this->read($item);
        foreach (['code' => $this->pastByCode($item), 'name' => $this->pastByName($item)] as $by => $past) {
            if ($past === []) {
                continue;
            }
            $id = (int) array_key_first($past);
            if ($past[$id] < self::MIN_PAST_QUOTES || $past[$id] / array_sum($past) < self::MIN_PAST_SHARE) {
                continue;
            }
            $card = $this->active($item, [$id])->first();
            // Несколько кодов в позиции — часто комплект (кнопка с модулем): карточка другой детали тут не ответ.
            if ($card !== null && preg_match('/[,;]/', (string) $item->parsed_article) === 1 && ! self::samePart($asked, $card)) {
                continue;
            }
            if ($card !== null && ! self::contradicts($asked, $card) && ! $asked->sizesDiffer(self::designations($card))) {
                return ['card' => $card, 'quotes' => $past[$id], 'by' => $by];
            }
        }

        return null;
    }

    /** Обозначения позиции и карточки противоречат: «символ 0» и «2», «24 В» и «110 В». */
    public static function contradicts(PositionDesignations $asked, CatalogItem $card): bool
    {
        return array_intersect($asked->conflicts(self::designations($card)), self::HARD) !== [];
    }

    /** Одна и та же деталь: главное существительное совпало с названием карточки или с её типом. */
    public static function samePart(PositionDesignations $asked, CatalogItem $card): bool
    {
        return $asked->head !== null
            && in_array($asked->head, [self::designations($card)->head, PositionDesignations::head((string) $card->part_type)], true);
    }

    public static function score(PositionDesignations $asked, CatalogItem $card, int $pastQuotes): float
    {
        $has = self::designations($card);
        $share = fn (array $mine, array $theirs): float => $mine === [] ? 0.0 : count(array_intersect($mine, $theirs)) / count($mine);

        return 0.6 * $share($asked->words, $has->words)
            + 0.6 * $share($asked->numbers, $has->numbers)
            + 0.3 * $share($asked->codes, $has->codes)
            - 0.4 * count($asked->conflicts($has))
            - ($asked->sizesDiffer($has) ? 0.2 : 0.0)
            + 0.25 * min(3, $pastQuotes)
            + ((float) $card->stock_available > 0 ? 0.05 : 0.0)
            - (preg_match(self::SECONDARY, (string) $card->name) === 1 ? 0.5 : 0.0);
    }

    private static function designations(CatalogItem $card): PositionDesignations
    {
        return PositionDesignations::of((string) $card->name, null, true);
    }

    private function read(RequestItem $item): PositionDesignations
    {
        return PositionDesignations::of((string) $item->parsed_name, (string) $item->parsed_article);
    }

    /**
     * Действующие карточки, кроме снятых менеджером с этой позиции; вместо «ЗАМЕНЕНО НА …» — замена.
     *
     * @param  list<int>  $ids
     * @return Collection<int, CatalogItem>
     */
    private function active(RequestItem $item, array $ids): Collection
    {
        $rejected = CatalogResolutionService::rejectedCards($item);

        return CatalogItem::query()->where('is_active', true)->whereIn('id', $ids)->get()
            ->map(fn (CatalogItem $c) => CatalogResolutionService::followReplacement($c))
            ->unique('id')->reject(fn (CatalogItem $c) => in_array((int) $c->id, $rejected, true))->values();
    }

    /** @return array<int, int> карточка => в скольких чужих заявках её выдали по этому коду */
    private function pastByCode(RequestItem $item): array
    {
        $codes = [];
        foreach (preg_split('/\s*[,\/;]\s*/', (string) $item->parsed_article) ?: [] as $token) {
            $code = CatalogImportService::normalizeArticle($token);
            if ($code !== null && mb_strlen($code) >= 4 && ! LocalSupplierCodePattern::isLocalToken($token) && preg_match('/^M\d{5}$/', $code) !== 1) {
                $codes[] = $code;
            }
        }
        if ($codes === []) {
            return [];
        }

        return $this->past($item, fn ($q) => $q->where(function ($w) use ($codes) {
            foreach (array_unique($codes) as $code) {
                $w->orWhereRaw('? = any(string_to_array('.self::ARTICLE_SQL.", ','))", [$code]);
            }
        }));
    }

    /** @return array<int, int> */
    private function pastByName(RequestItem $item): array
    {
        $name = mb_strtolower(trim((string) $item->parsed_name));

        return mb_strlen($name) < self::MIN_NAME ? []
            : $this->past($item, fn ($q) => $q->whereRaw('lower(btrim(i.parsed_name)) = ?', [$name]));
    }

    /** Артикул позиции так же, как CatalogImportService::normalizeArticle: похожие буквы — латиницей, без разделителей. */
    private const ARTICLE_SQL = "regexp_replace(translate(upper(replace(coalesce(i.parsed_article, ''), ';', ',')), 'АВЕКМНОРСТХ', 'ABEKMHOPCTX'), '[\\s_./-]', '', 'g')";

    /** @return array<int, int> */
    protected function past(RequestItem $item, callable $where): array
    {
        $rows = $where(DB::table('request_items as i')
            ->join('outbound_quote_items as o', 'o.matched_request_item_id', '=', 'i.id')
            ->whereNotNull('o.matched_catalog_item_id')->where('o.is_analog', false)
            ->where('i.request_id', '<>', (int) $item->request_id)
            ->when($item->created_at !== null, fn ($q) => $q->where('o.created_at', '<', $item->created_at)))
            ->groupBy('o.matched_catalog_item_id')
            ->orderByRaw('count(distinct i.request_id) desc')->orderBy('o.matched_catalog_item_id')
            ->limit(20)
            ->selectRaw('o.matched_catalog_item_id as card, count(distinct i.request_id) as n')->get();

        return $rows->mapWithKeys(fn ($r) => [(int) $r->card => (int) $r->n])->all();
    }
}
