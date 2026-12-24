<?php

namespace App\Services\Catalog;

use App\Models\CatalogItem;
use App\Models\RequestItem;
use Illuminate\Support\Collection;

/**
 * Подбор не решил сам: подходит несколько карточек или модель не выбрала ни одной. Карточки, между которыми он
 * остановился, запоминаем в позиции — менеджер видит их сразу, а не ищет заново, — и подсказываем, что спросить у
 * клиента: признак, которым они различаются, а клиент о нём не сказал (24.12.2026).
 *
 * Хранится в quality_assessment_payload:
 *   catalog_choice = {kind: variants | close | likely (первая — вероятная, by: article | name, sku, name), cards: [id], warnings: [brand | article] — у первой карточки, of: отпечаток
 *   названия и артикула};
 *   catalog_match.same_article_ids — другие карточки с тем же артикулом, когда одна из них уже поставлена.
 */
class CardChoiceService
{
    /** Подходит каждая: варианты одной детали (правая / левая, «1» / «2»). */
    public const VARIANTS = 'variants';

    /** Ближайшие, ни одну из которых подбор не поставил; первая может быть подсказкой второго взгляда (warnings). */
    public const CLOSE = 'close';

    /** Подбор выбрал первую, но уверен не вполне: рядом не менее похожие. Привязывает менеджер. */
    public const LIKELY = 'likely';

    /** Почему сомнение: артикул общий у нескольких карточек / есть не менее похожая карточка. */
    public const BY_ARTICLE = 'article';

    public const BY_NAME = 'name';

    /** Сколько не менее похожих карточек показать рядом с вероятной. */
    private const MAX_RIVALS = 3;

    /** Сколько других карточек с тем же артикулом держать в позиции. */
    public const MAX_SAME_ARTICLE = 8;

    private const MAX_VARIANTS = 8;

    private const MAX_OPTIONS = 10;

    /** Признак => подпись, вопрос клиенту, единица. Порядок — порядок вопросов. */
    private const FEATURES = [
        'label' => ['Надпись / символ', 'Какой символ или надпись (этаж, направление, функция)?', ''],
        'side' => ['Сторона', 'Левое или правое исполнение?', ''],
        'direction' => ['Направление', 'Для какого направления движения?', ''],
        'volts' => ['Напряжение', 'Какое напряжение?', ' В'],
        'power' => ['Мощность', 'Какая мощность?', ' кВт'],
        'speed' => ['Скорость', 'Какая скорость?', ' м/с'],
        'contacts' => ['Контакты', 'Сколько контактов и какие (НО / НЗ)?', ''],
        'color' => ['Цвет', 'Какой цвет?', ''],
    ];

    /** О том же признаке справочник опознания спрашивает своими словами: «Цвет подсветки», «Символы / этажи». */
    private const SAME_QUESTION = [
        'Надпись / символ' => '/символ|надпис|этаж|пиктогр/ui', 'Сторона' => '/сторон|лев|прав/ui', 'Направление' => '/направлен/ui', 'Напряжение' => '/напряжен|питани/ui',
        'Мощность' => '/мощност/ui', 'Скорость' => '/скорост/ui', 'Контакты' => '/контакт/ui', 'Цвет' => '/цвет/ui',
    ];

    private const DISPLAY = [
        'L' => 'левая', 'R' => 'правая', 'C' => 'центральная', 'КРАСН' => 'красный', 'ЖЕЛТ' => 'жёлтый', 'ЗЕЛЕН' => 'зелёный', 'СИН' => 'синий',
        'ГОЛУБ' => 'голубой', 'БЕЛ' => 'белый', 'ЧЕРН' => 'чёрный', 'ЯНТАР' => 'янтарный', 'ОРАНЖ' => 'оранжевый',
    ];

    /**
     * Что записать в позицию; null — показывать нечего.
     *
     * @param  list<CatalogItem>  $variants  подходит каждая
     * @param  list<CatalogItem>  $close  ближайшие (CatalogEmbeddingService::lastClosest)
     * @param  list<string>  $warnings  первую из ближайших назвал второй взгляд — что у неё не сошлось: brand, article
     * @return array{kind: string, cards: list<int>, warnings: list<string>, of: string, at: string}|null
     */
    public static function payload(RequestItem $item, array $variants, array $close, array $warnings = []): ?array
    {
        $cards = $variants !== [] ? array_slice($variants, 0, self::MAX_VARIANTS) : $close;

        return $cards === [] ? null : [
            'kind' => $variants !== [] ? self::VARIANTS : self::CLOSE,
            'cards' => array_values(array_unique(array_map(fn (CatalogItem $c) => (int) CatalogResolutionService::followReplacement($c)->id, $cards))),
            'warnings' => $variants !== [] ? [] : $warnings,
            'of' => self::fingerprint($item),
            'at' => now()->toIso8601String(),
        ];
    }

    /**
     * Вероятная карточка и соперницы.
     *
     * @param  list<CatalogItem>  $rivals
     * @return array{kind: string, by: string, cards: list<int>, sku: string, name: string, of: string, at: string}
     */
    public static function likelyPayload(RequestItem $item, CatalogItem $pick, array $rivals, string $by): array
    {
        $rivals = array_slice($rivals, 0, $by === self::BY_ARTICLE ? self::MAX_SAME_ARTICLE : self::MAX_RIVALS);

        return [
            'kind' => self::LIKELY,
            'by' => $by,
            'cards' => array_values(array_unique(array_map(fn (CatalogItem $c) => (int) $c->id, [$pick, ...$rivals]))),
            'sku' => (string) $pick->sku,
            'name' => mb_substr((string) $pick->name, 0, 250),
            'of' => self::fingerprint($item),
            'at' => now()->toIso8601String(),
        ];
    }

    /** Карточка, которую осталось подтвердить; менеджер её снял или позицию поправили — null. @return array{sku: string, name: string, by: string}|null */
    public static function likely(RequestItem $item): ?array
    {
        $choice = ($item->quality_assessment_payload ?? [])['catalog_choice'] ?? [];
        $ids = self::cardIds($item, self::LIKELY);

        return $ids === [] || $ids[0] !== (int) ($choice['cards'][0] ?? 0) ? null
            : ['sku' => (string) ($choice['sku'] ?? ''), 'name' => (string) ($choice['name'] ?? ''), 'by' => (string) ($choice['by'] ?? self::BY_NAME)];
    }

    /** Кроме этих карточек показывать нечего: варианты одной детали или карточки с одним артикулом. */
    public static function complete(RequestItem $item): bool
    {
        return self::cardIds($item, self::VARIANTS) !== [] || (self::likely($item)['by'] ?? null) === self::BY_ARTICLE;
    }

    /**
     * Карточки, между которыми остановился подбор. Название или артикул с тех пор поправили — уже не показываем.
     *
     * @return list<int>
     */
    public static function cardIds(RequestItem $item, ?string $kind = null): array
    {
        $choice = ($item->quality_assessment_payload ?? [])['catalog_choice'] ?? null;
        if ($item->catalog_item_id !== null || ! is_array($choice) || ($choice['of'] ?? null) !== self::fingerprint($item) || ($kind !== null && ($choice['kind'] ?? null) !== $kind)) {
            return [];
        }

        return array_values(array_diff(array_map('intval', (array) ($choice['cards'] ?? [])), CatalogResolutionService::rejectedCards($item)));
    }

    /** Первая из ближайших — подсказка второго взгляда: «бренд другой», «артикул другой»; не подсказка — null. */
    public static function pickWarning(RequestItem $item): ?string
    {
        $choice = ($item->quality_assessment_payload ?? [])['catalog_choice'] ?? [];
        $ids = self::cardIds($item, self::CLOSE);
        if ($ids === [] || $ids[0] !== (int) ($choice['cards'][0] ?? 0)) {
            return null;
        }
        $what = array_values(array_intersect_key(['brand' => 'бренд', 'article' => 'артикул'], array_flip((array) ($choice['warnings'] ?? []))));

        return $what === [] ? null : implode(' и ', $what).(count($what) > 1 ? ' другие' : ' другой');
    }

    /** Другие карточки с тем же артикулом, что у поставленной автоматически. @return list<int> */
    public static function sameArticleIds(RequestItem $item): array
    {
        $match = ($item->quality_assessment_payload ?? [])['catalog_match'] ?? [];
        if ($item->catalog_item_id === null || (int) ($match['catalog_item_id'] ?? 0) !== (int) $item->catalog_item_id) {
            return [];
        }

        return array_values(array_diff(array_map('intval', (array) ($match['same_article_ids'] ?? [])), [(int) $item->catalog_item_id], CatalogResolutionService::rejectedCards($item)));
    }

    /**
     * Чем карточки различаются, а клиент об этом не сказал, — вопросы с вариантами из каталога. Только среди карточек
     * той детали, которую просят: чем кнопка отличается от платы, клиента не спрашивают.
     *
     * @param  Collection<int, CatalogItem>  $cards
     * @return list<array{name: string, question: string, options: list<string>}>
     */
    public static function differences(RequestItem $item, Collection $cards): array
    {
        $asked = PositionDesignations::of((string) $item->parsed_name, (string) $item->parsed_article);
        $has = $cards->filter(fn (CatalogItem $c) => CatalogDesignationMatcher::samePart($asked, $c))
            ->map(fn (CatalogItem $c) => PositionDesignations::of((string) $c->name, null, true))->values();
        $out = [];
        foreach (self::FEATURES as $feature => [$name, $question, $unit]) {
            if ($asked->$feature !== []) {
                continue;
            }
            $options = $has->map(fn (PositionDesignations $d) => self::display($feature, $d->$feature, $unit))->filter()->unique()->sort(SORT_NATURAL)->values();
            if ($options->count() > 1) {
                $out[] = ['name' => $name, 'question' => $question, 'options' => $options->take(self::MAX_OPTIONS)->all()];
            }
        }

        return $out;
    }

    /** Вопрос с такой подписью — о том же, о чём и отличие $name. */
    public static function asksSame(string $name, string $label): bool
    {
        return preg_match(self::SAME_QUESTION[$name] ?? '/^$/', $label) === 1;
    }

    /** @param  array<int|string, int|string>  $values */
    private static function display(string $feature, array $values, string $unit): string
    {
        if ($feature === 'volts') {
            $values = array_unique(array_map(PositionDesignations::network(...), $values));
        }
        if ($feature === 'contacts') {
            return implode(' + ', array_filter([isset($values['no']) ? $values['no'].' НО' : null, isset($values['nc']) ? $values['nc'].' НЗ' : null]));
        }

        return $values === [] ? '' : implode(' / ', array_map(fn ($v) => self::DISPLAY[$v] ?? $v, $values)).$unit;
    }

    private static function fingerprint(RequestItem $item): string
    {
        return md5(mb_strtolower(trim((string) $item->parsed_name).'|'.trim((string) $item->parsed_article)));
    }
}
