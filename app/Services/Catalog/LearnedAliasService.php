<?php

namespace App\Services\Catalog;

use App\Models\CatalogItem;
use App\Models\LearnedArticleAlias;
use App\Models\RequestItem;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Обучаемые привязки «код клиента → каталожная позиция».
 *
 * Идея заказчика (2026-07-06): менеджер вручную привязывает позицию с кодом,
 * который автоматчинг не нашёл, к M-позиции каталога → запоминаем. Когда одно
 * и то же соответствие подтверждено повторно (confirmations >= 2) и не имеет
 * конкурентов, автоматчинг применяет его как шаг D (после точных A/B, до
 * векторного C). Кейс-мотиватор: клиентский «52513669» против каталожной
 * склейки articles=["52513669 + 52517495"] — точный матч бессилен, менеджеры
 * каждый раз привязывают руками одну и ту же позицию.
 *
 * Каталог 1С не трогаем (правило №7) — словарь живёт в нашей БД и переживает
 * импорты каталога.
 */
class LearnedAliasService
{
    /** Минимум подтверждений, чтобы алиас применялся автоматчингом. */
    public const MIN_CONFIRMATIONS = 2;

    /**
     * Запомнить ручную привязку позиции к каталогу. Учим каждый информативный
     * токен parsed_article, который НЕ нашёлся бы точным матчем (иначе шум):
     * идея — запоминать именно те коды, где автоматика бессильна.
     */
    public function learnFromManualLink(RequestItem $item, CatalogItem $catalog, ?User $author = null): void
    {
        $article = trim((string) ($item->parsed_article ?? ''));
        if ($article === '') {
            return;
        }

        $tokens = preg_split('/\s*[,\/]\s*/', $article) ?: [$article];
        foreach ($tokens as $tok) {
            $tok = trim($tok);
            if ($tok === '' || LocalSupplierCodePattern::isLocalToken($tok)) {
                continue;
            }
            $norm = CatalogImportService::normalizeArticle($tok);
            if ($norm === null || mb_strlen($norm) < 4) {
                continue;
            }
            // Код и так находится точным матчем у ЭТОЙ позиции — не учим.
            if ($this->exactMatchable($norm, $catalog)) {
                continue;
            }
            // Наш M-артикул другой ДЕЙСТВУЮЩЕЙ позиции каталога — однозначный
            // адрес, не синоним. M-2026-10667: позицию «M29119 Мотор SG80K»
            // руками перепривязали к M00188 (частотник Schindler) — родился
            // алиас M29119 → частотник. Снятая позиция («ЗАМЕНЕНО НА …») —
            // другое дело: там алиас на замену и нужен.
            if (preg_match('/^[MМ]\d{4,}$/u', $tok) === 1
                && CatalogItem::query()->where('sku', mb_strtoupper(str_replace('М', 'M', $tok)))
                    ->where('is_active', true)->whereKeyNot($catalog->id)->exists()) {
                continue;
            }

            $alias = LearnedArticleAlias::query()
                ->where('article_normalized', $norm)
                ->where('catalog_item_id', $catalog->id)
                ->first();
            if ($alias !== null) {
                $alias->forceFill([
                    'confirmations' => $alias->confirmations + 1,
                    'sample_article' => mb_substr($tok, 0, 190),
                    'sample_name' => mb_substr((string) $item->parsed_name, 0, 190) ?: $alias->sample_name,
                    'last_confirmed_at' => now(),
                    'last_confirmed_by_user_id' => $author?->id,
                ])->save();
            } else {
                $alias = LearnedArticleAlias::create([
                    'article_normalized' => $norm,
                    'catalog_item_id' => $catalog->id,
                    'confirmations' => 1,
                    'sample_article' => mb_substr($tok, 0, 190),
                    'sample_name' => mb_substr((string) $item->parsed_name, 0, 190) ?: null,
                    'last_confirmed_at' => now(),
                    'last_confirmed_by_user_id' => $author?->id,
                ]);
            }

            Log::info('LearnedAlias: manual link recorded', [
                'article_normalized' => $norm,
                'catalog_item_id' => $catalog->id,
                'catalog_sku' => $catalog->sku,
                'confirmations' => $alias->confirmations,
                'request_item_id' => $item->id,
            ]);
        }
    }

    /**
     * Лучший выученный алиас для нормализованного кода: подтверждений >=
     * MIN_CONFIRMATIONS и строгое лидерство (конфликтующие привязки одного
     * кода к разным позициям с равным счётом — не применяем, ждём перевеса).
     */
    public function lookup(string $norm, ?string $itemName = null): ?CatalogItem
    {
        $all = LearnedArticleAlias::query()
            ->where('article_normalized', $norm)
            ->whereHas('catalogItem', fn ($q) => $q->where('is_active', true))
            ->with('catalogItem:id,sku,part_type')
            ->orderByDesc('confirmations')
            ->orderByDesc('last_confirmed_at')
            ->get();
        if ($all->isEmpty()) {
            return null;
        }
        // Код привязан к товарам РАЗНЫХ типов — это модель или серия оборудования, не артикул: «XO-508» (эскалатор
        // XIZI Otis) выучился на датчик и на башмак, и поручень этого эскалатора получил карточку датчика M11915
        // (MZ2026-03129, 29.11.2026).
        if ($all->map(fn ($a) => self::typeStem($a->catalogItem?->part_type))->filter()->unique()->count() > 1) {
            return null;
        }
        $top = $all->take(2)->values();
        /** @var LearnedArticleAlias $best */
        $best = $top->first();
        if ($best->confirmations < self::MIN_CONFIRMATIONS) {
            return null;
        }
        if ($top->count() > 1 && (int) $top[1]->confirmations >= (int) $best->confirmations) {
            return null; // конфликт без явного лидера
        }
        $catalog = CatalogItem::query()->find($best->catalog_item_id);
        // Позиция и товар должны говорить об одной детали: хоть одно общее слово кроме кода и «лифт / эскалатор».
        // «Поручень эскалатора XO-508» и «Датчик … эскалатора XO508» общего не имеют. Название без слов детали
        // («Запасная часть 591876») — не помеха.
        if ($itemName !== null && $catalog !== null) {
            $mine = self::wordStems($itemName);
            if ($mine !== [] && array_intersect($mine, self::wordStems($catalog->name.' '.$catalog->part_type)) === []) {
                return null;
            }
        }

        return $catalog;
    }

    /** Основы значимых слов (5 букв), без кодов, чисел и общих слов. @return list<string> */
    public static function wordStems(string $text): array
    {
        static $generic = ['лифт', 'лифта', 'лифто', 'эскал', 'травол', 'запас', 'часть', 'детал', 'издел', 'товар', 'позиц', 'комплек', 'компл', 'новый', 'новая', 'оригин'];
        preg_match_all('/(?<![\p{L}\p{N}])\p{L}{4,}(?![\p{L}\p{N}])/u', str_replace('ё', 'е', mb_strtolower($text)), $m);

        return array_values(array_unique(array_filter(array_map(fn ($w) => mb_substr($w, 0, 5), $m[0]),
            fn ($s) => ! in_array($s, $generic, true) && ! in_array(mb_substr($s, 0, 4), ['лифт', 'эска'], true))));
    }

    /** Основа первого слова типа товара («Датчик индуктивный» → «датчи»); null — типа нет или слово короткое. */
    public static function typeStem(?string $partType): ?string
    {
        $first = preg_split('/[^\p{L}]+/u', str_replace('ё', 'е', mb_strtolower(trim((string) $partType))), -1, PREG_SPLIT_NO_EMPTY)[0] ?? '';

        return mb_strlen($first) >= 4 ? mb_substr($first, 0, 5) : null;
    }

    /** Нашёлся бы код точным матчем (sku / brand_article / articles[]) у этой позиции? */
    private function exactMatchable(string $norm, CatalogItem $catalog): bool
    {
        if (CatalogImportService::normalizeArticle((string) $catalog->sku) === $norm) {
            return true;
        }
        if ((string) $catalog->brand_article_normalized === $norm) {
            return true;
        }
        foreach ((array) ($catalog->articles ?? []) as $a) {
            if ($a !== null && CatalogImportService::normalizeArticle((string) $a) === $norm) {
                return true;
            }
        }

        return false;
    }
}
