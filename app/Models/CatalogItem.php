<?php

namespace App\Models;

use App\Models\Kb\EquipmentCategory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Реплика строки корпоративного каталога (MDB → push API).
 *
 * См. миграцию `2026_05_12_180001_create_catalog_items_table.php` и
 * `App\Services\Catalog\CatalogImportService`.
 *
 * Источник истины — MDB на офисной машине. Любые UPDATE здесь
 * перезатираются следующим snapshot'ом. Никогда не правим вручную
 * из админки (если что-то не так — правим в MDB).
 */
class CatalogItem extends Model
{
    protected $fillable = [
        'sku',
        'name',
        'name_en',
        'unit_name',
        // Полный список «Узлы» из MDB (`;`-split). Скалярный unit_name = первый non-empty.
        'units',
        'placement',
        'part_type',
        // FK на equipment_categories (Phase B): прямая привязка SKU к KB-категории
        // вместо substring-фильтрации по synonyms. Заполняется командой
        // kb:backfill-categories (rule-based + LLM fallback).
        'equipment_category_id',
        'brand',
        'brand_article',
        // Нормализованная форма (uppercase + удалены [\s\-_./]) для быстрого
        // article-match в use-case B (см. миграцию add_brand_article_normalized).
        'brand_article_normalized',
        // Полные списки «Бренды» и «Артикулы» (1:1 по индексу). brand/brand_article =
        // primary-OEM-выбор из этих списков (см. CatalogImportService::pickPrimaryOem).
        'brands',
        'articles',
        'form_factor',
        'size_a',
        'size_b',
        'size_c',
        'size_d',
        'size_e',
        'size_f',
        'weight',
        'price',
        // «ЦенаМин» — минимальная отпускная (со скидкой).
        'price_min',
        // «ЦенаЗакупки» — закупочная (себестоимость). ВНУТРЕННЕЕ поле,
        // не транслируется клиенту (см. миграцию add_purchase_price...).
        'purchase_price',
        // «Актуальность» из MDB: можно ли транслировать цену клиенту.
        'is_price_actual',
        'stock_available',
        // «СрокПоставки» в днях.
        'lead_time_days',
        // «СвободноВПути» → [{qty:int, date:'Y-m-d'}] (кол-во + дата прихода).
        'stock_in_transit',
        'photo_url',
        // Фото без водяного знака: обработанное в разделе «Фото» (белый фон), файл у нас — импорт его не трогает.
        'clean_photo_path',
        'clean_photo_at',
        'description',
        'comment',
        'source_hash',
        'is_active',
        'last_imported_at',
        'last_import_id',
    ];

    /** Адрес фото через наш прокси (route catalog.photo) с меткой версии: сменилась ссылка — браузер берёт новое. */
    public function photoProxyUrl(): string
    {
        return \App\Services\Catalog\CatalogPhotoCache::proxyUrl((int) $this->id, $this->photo_url);
    }

    protected function casts(): array
    {
        return [
            'clean_photo_at' => 'datetime',
            'is_active' => 'boolean',
            'is_price_actual' => 'boolean',
            'brands' => 'array',
            'articles' => 'array',
            'units' => 'array',
            'last_imported_at' => 'datetime',
            'size_a' => 'decimal:3',
            'size_b' => 'decimal:3',
            'size_c' => 'decimal:3',
            'size_d' => 'decimal:3',
            'size_e' => 'decimal:3',
            'size_f' => 'decimal:3',
            'weight' => 'decimal:3',
            'price' => 'decimal:2',
            'price_min' => 'decimal:2',
            'purchase_price' => 'decimal:2',
            'stock_available' => 'integer',
            'lead_time_days' => 'integer',
            'stock_in_transit' => 'array',
        ];
    }

    public function lastImport(): BelongsTo
    {
        return $this->belongsTo(CatalogImport::class, 'last_import_id');
    }

    public function equipmentCategory(): BelongsTo
    {
        return $this->belongsTo(EquipmentCategory::class, 'equipment_category_id');
    }

    /**
     * OEM-код для ВНЕШНИХ сервисов (IQOT и т.п.) — без нашего M-артикула.
     * brand_article иногда дублирует sku (M-код); такие значения отсекаем,
     * берём первый «настоящий» OEM из brand_article/articles[]. null = нет OEM.
     */
    public function oemForExternal(): ?string
    {
        foreach (array_merge([$this->brand_article], (array) ($this->articles ?? [])) as $candidate) {
            $candidate = self::externalArticle((string) $candidate);
            if ($candidate !== null && ! self::isInternalCode($candidate, $this->sku)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Артикул производителя для внешних сервисов (IQOT ищет по нему страницы товара): без наших
     * пояснений в скобках с размером или назначением — «0411С.23.00.300 (16 мм)» → «0411С.23.00.300»,
     * «OX-847W (for guide rail 16 mm)» → «OX-847W». Значение, которое само размер или спецификация
     * («d=10,0 mm», «16 мм», «600x400»), артикулом не считается — null.
     */
    public static function externalArticle(string $value): ?string
    {
        $v = preg_replace('/\s*\([^)]*(?:\d\s*(?:мм|mm|см|cm)(?!\p{L})|for\s|для\s)[^)]*\)\s*/iu', ' ', $value) ?? $value;
        $v = trim((string) preg_replace('/\s+/u', ' ', $v));
        if ($v === '') {
            return null;
        }
        if (preg_match('/(?<![\p{L}\d])[dhlbвшDHLBВШ]\s*=\s*\d|\d+(?:[.,]\d+)?\s*(?:мм|mm|см|cm)(?!\p{L})|^\d+(?:[.,]\d+)?\s*[*xх×]\s*\d+(?:[.,]\d+)?$/iu', $v) === 1) {
            return null;
        }

        return $v;
    }

    /**
     * Все OEM-артикулы позиции для внешних сервисов (основной первым), без наших M-кодов и
     * повторов — для IQOT oem_articles: страница поставщика с любым из них считается этой позицией.
     *
     * @return list<string>
     */
    public function oemsForExternal(int $limit = 20): array
    {
        $out = [];
        foreach (array_merge([$this->brand_article], (array) ($this->articles ?? [])) as $candidate) {
            $candidate = self::externalArticle((string) $candidate);
            if ($candidate === null || self::isInternalCode($candidate, $this->sku)) {
                continue;
            }
            $out[mb_strtoupper($candidate)] ??= mb_substr($candidate, 0, 255);
        }

        return array_slice(array_values($out), 0, $limit);
    }

    /**
     * OEM-бренд для внешних сервисов (без значений-дублей M-артикула).
     */
    public function brandForExternal(): ?string
    {
        foreach (array_merge([$this->brand], (array) ($this->brands ?? [])) as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate !== '' && ! self::isInternalCode($candidate, $this->sku)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Название позиции с нашим M-артикулом впереди — для поставщика с отметкой «всегда показывать M-артикул»
     * (Supplier::quoteparts_show_code). Уже стоит (менеджер поставил кнопкой «+») — не дублируем.
     */
    public static function nameWithCode(string $name, ?string $sku): string
    {
        $sku = trim((string) $sku);
        if ($sku === '' || preg_match('/^'.preg_quote($sku, '/').'(?![\p{L}\p{N}])/iu', trim($name)) === 1) {
            return $name;
        }

        return trim($sku.' '.$name);
    }

    /**
     * Является ли значение нашим внутренним M-артикулом (нельзя слать наружу/
     * показывать как OEM): равно sku (нормализованно) или похоже на M-код
     * (латинское «M####» / кириллическое «МЗ-…»).
     */
    public static function isInternalCode(string $value, ?string $sku): bool
    {
        $norm = static fn ($s) => mb_strtoupper(preg_replace('/[\s\-._]+/u', '', trim((string) $s)));
        $v = $norm($value);
        if ($v === '') {
            return true;
        }
        if ($sku !== null && $sku !== '' && $v === $norm($sku)) {
            return true;
        }
        if (preg_match('/^M\d{3,}$/iu', $value) === 1) {
            return true;
        }
        if (preg_match('/^МЗ\b/u', mb_strtoupper(trim($value))) === 1) {
            return true;
        }

        return false;
    }

    /** Папка схем форм-факторов в public: файл назван кодом форм-фактора («17-3.png», «Handrail.png»). */
    public const FORM_FACTOR_IMAGES = 'images/form-factors';

    /** @var array<string, string>|null код => имя файла */
    private static ?array $formFactorFiles = null;

    /**
     * Схема форм-фактора (габариты A, B, C… как в размерах позиции) — адрес картинки, или null,
     * если для кода схемы нет (тогда показываем сам код).
     */
    public static function formFactorImage(?string $code): ?string
    {
        $code = trim((string) $code);
        if ($code === '') {
            return null;
        }
        if (self::$formFactorFiles === null) {
            self::$formFactorFiles = [];
            foreach (glob(public_path(self::FORM_FACTOR_IMAGES.'/*')) ?: [] as $file) {
                if (in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['png', 'jpg', 'jpeg', 'webp'], true)) {
                    self::$formFactorFiles[mb_strtolower(pathinfo($file, PATHINFO_FILENAME))] = basename($file);
                }
            }
        }
        $file = self::$formFactorFiles[mb_strtolower($code)] ?? null;

        return $file !== null ? asset(self::FORM_FACTOR_IMAGES.'/'.$file) : null;
    }
}
