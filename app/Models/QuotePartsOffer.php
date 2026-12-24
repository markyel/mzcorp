<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Копия оффера поставщика из QuoteParts (QuotePartsOfferSync): ответ на запрос или строка
 * прайса. Показывается в «Снабжении» как ответ поставщика.
 */
class QuotePartsOffer extends Model
{
    protected $table = 'quoteparts_offers';

    protected $fillable = [
        'remote_id',
        'catalog_item_id',
        'sku',
        'supplier_key',
        'supplier_name',
        'price',
        'currency',
        'tiers',
        'lead_time_days',
        'valid_until',
        'kind',
        'source_type',
        'status',
        'superseded',
        'remote_updated_at',
        'brand',
        'part_number',
        'product_name',
        'note',
        // Наименование предлагаемого товара от поставщика (любой вид), необязательное.
        'description',
        // Поставщик писал по-китайски: в полях выше — перевод, здесь — его текст по полям.
        'original_texts',
        // Цена агента (UniSystem): реальный поставщик за ней — Sicor, Donati…; null — не агент или не назвал.
        'origin_supplier',
        // Базис поставки цены («EXW Europe») и за что цена, когда не за единицу (кусок каната 135 м).
        'incoterm',
        'incoterm_place',
        'price_for_qty',
        'price_for_unit',
        'photos',
        'review_status',
        'reviewed_by_user_id',
        'reviewed_at',
        'rfq_remote_id',
        'rfq_tag',
        'request_id',
        'clarify_asked_at',
        'clarify_cleared_at',
        'ignored_at',
        'ignored_by_user_id',
        'export_comment',
        'export_comment_by_user_id',
        // Пересчёт на нашу единицу (снабжение): цена поставщика за unit_from_qty — нам нужна за unit_to_qty.
        'unit_from_qty',
        'unit_to_qty',
        'unit_set_by_user_id',
        // Цена для 1С вручную (снабжение/менеджер): главнее цены поставщика и пересчёта единицы.
        'manual_price',
        'manual_price_by_user_id',
        'manual_price_at',
        // Цена агента: конкретный поставщик, под которым она уходит в 1С (AgentSupplierService); null — не указан.
        'export_supplier_key',
        'export_supplier_name',
        'export_supplier_by_user_id',
        'export_supplier_at',
        // НДС, прибавляемый к цене «без НДС» при выгрузке (SupplierVatService); null — цена как есть.
        'vat_percent',
        // Перенос на другую позицию каталога (HandmadeOfferService::move): откуда, кем, когда.
        'moved_at',
        'moved_by_user_id',
        'moved_from_sku',
        'moved_from_catalog_item_id',
        'moved_from_kind',
        // Цена внесена вручную, без запроса через QuoteParts (remote_id пуст): кто внёс.
        'entered_by_user_id',
    ];

    /** Разбор отклонения (не оригинала): ждёт, принято к закупке, отклонено. */
    public const REVIEW_PENDING = 'pending';

    public const REVIEW_ACCEPTED = 'accepted';

    public const REVIEW_REJECTED = 'rejected';

    protected $casts = [
        'tiers' => 'array',
        'original_texts' => 'array',
        'price' => 'decimal:4',
        'price_for_qty' => 'decimal:3',
        'unit_from_qty' => 'decimal:3',
        'unit_to_qty' => 'decimal:3',
        'manual_price' => 'decimal:4',
        'manual_price_at' => 'datetime',
        'export_supplier_at' => 'datetime',
        'vat_percent' => 'decimal:2',
        'moved_at' => 'datetime',
        'valid_until' => 'date',
        'superseded' => 'boolean',
        'remote_updated_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'clarify_asked_at' => 'datetime',
        'clarify_cleared_at' => 'datetime',
        'ignored_at' => 'datetime',
    ];

    /** Внесённая вручную цена, которую убрали (HandmadeOfferService::withdraw): не действует. */
    public const STATUS_WITHDRAWN = 'withdrawn';

    /** Откуда предложение (source_type): пришло через QuoteParts. */
    public const SOURCES = ['form' => 'форма запроса', 'email' => 'письмо', 'cabinet' => 'кабинет', 'price_list' => 'прайс', 'api' => 'API'];

    /** Откуда цена, внесённая вручную (24.12.2026): поставщика через QuoteParts не спрашивали. */
    public const ENTERED_SOURCES = ['site' => 'с сайта поставщика', 'offline' => 'из запроса вне QuoteParts', 'earlier' => 'дана ранее'];

    public static function sourceLabel(?string $source): string
    {
        return self::SOURCES[$source] ?? (isset(self::ENTERED_SOURCES[$source]) ? 'вручную · '.self::ENTERED_SOURCES[$source] : (string) $source);
    }

    /** Цену внёс наш сотрудник, в QuoteParts этого предложения нет. */
    public function isEntered(): bool
    {
        return $this->entered_by_user_id !== null;
    }

    /** Предложение перенесли сюда с другой позиции. */
    public function isMoved(): bool
    {
        return $this->moved_at !== null;
    }

    /** Предложение появилось у этой позиции руками снабжения — перенесено или внесено. */
    public function isHandmade(): bool
    {
        return $this->isEntered() || $this->isMoved();
    }

    /** Когда предложение появилось у ЭТОЙ позиции: перенесённое — когда перенесли. */
    public function arrivedAt(): ?\Illuminate\Support\Carbon
    {
        return $this->moved_at ?? $this->created_at;
    }

    /** То же, что arrivedAt(), — выражением SQL. */
    public const ARRIVED_SQL = 'coalesce(quoteparts_offers.moved_at, quoteparts_offers.created_at)';

    /** «предложено как аналог на запрос по M12345, артикул FR-60» — в комментарий 1С; null — не переносили. */
    public function movedNote(): ?string
    {
        if (! $this->isMoved()) {
            return null;
        }
        $from = $this->moved_from_kind ?? 'original';
        $note = 'предложено'.($from !== 'original' ? ' как '.self::kindLabel($from) : '').' на запрос по '.$this->moved_from_sku;
        // У не-оригинала бренд и артикул уже названы в описании отклонения.
        if (($this->kind ?? 'original') === 'original') {
            $note .= (self::isBlank($this->brand) ? '' : ', бренд '.trim((string) $this->brand)).(self::isBlank($this->part_number) ? '' : ', артикул '.trim((string) $this->part_number));
        }

        return $note;
    }

    /** Что предложено (вид оффера QuoteParts). */
    public const KINDS = [
        'original' => 'оригинал',
        'analog' => 'аналог',
        'copy' => 'копия',
        'refurbished' => 'восстановленное',
        'replacement' => 'замена',
    ];

    /**
     * Что значит вид предложения — для подсказок и комментария в 1С. «Не оригинал» — только копия и аналог:
     * замена — новый артикул самого производителя, восстановленное — б/у оригинал (26.10.2026: «на разборе ·
     * не оригинал» у замены Sicor читалось как «б/у с разборки»).
     */
    public const KIND_HINTS = [
        'analog' => 'другой производитель, не оригинал',
        'copy' => 'не оригинал',
        'refurbished' => 'б/у оригинал, восстановленный',
        'replacement' => 'новый артикул производителя вместо прежнего',
    ];

    /** Статус проверки снабжением (не оригинал / замена / б/у — цена позиции только после «Принять к закупке»). */
    public const REVIEW_LABELS = [
        self::REVIEW_PENDING => 'на проверке у снабжения',
        self::REVIEW_ACCEPTED => 'принято к закупке',
        self::REVIEW_REJECTED => 'отклонено',
    ];

    /**
     * Слова-заглушки в бренде, артикуле, названии: обязательное поле формы заполнили «ничем». YuanQi на копию M18101
     * (07.12.2026) написал «无» (кит. «нет») — в карточке выходило «копия: нет нет».
     */
    private const BLANK_WORDS = ['нет', 'нету', 'без', 'бренда', 'бренд', 'артикула', 'артикул', 'отсутствует', 'неизвестно',
        'none', 'no', 'n', 'a', 'na', 'null', 'nil', 'unknown', 'brand', '无', '没有', '沒有', '无品牌', '品牌'];

    public static function isBlank(?string $value): bool
    {
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(trim((string) $value)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_diff($tokens, self::BLANK_WORDS) === [];
    }

    /** Что предложено вместо оригинала, коротко для карточки: «Fermator FR-60», «без бренда и артикула». */
    public function offeredWhat(): string
    {
        $brand = self::isBlank($this->brand) ? null : trim((string) $this->brand);
        $pn = self::isBlank($this->part_number) ? null : trim((string) $this->part_number);
        if ($brand === null && $pn === null) {
            return in_array($this->kind, ['analog', 'copy'], true) ? 'без бренда и артикула' : '';
        }

        return trim(($brand ?? 'без бренда').' '.($pn ?? ''));
    }

    public static function kindLabel(?string $kind): string
    {
        return self::KINDS[$kind ?? 'original'] ?? (string) $kind;
    }

    public static function kindHint(?string $kind): ?string
    {
        return self::KIND_HINTS[$kind ?? 'original'] ?? null;
    }

    public static function reviewLabel(?string $status): string
    {
        return self::REVIEW_LABELS[$status ?? self::REVIEW_PENDING] ?? self::REVIEW_LABELS[self::REVIEW_PENDING];
    }

    public function catalogItem(): BelongsTo
    {
        return $this->belongsTo(CatalogItem::class);
    }

    /** Заявка, по которой шёл запрос QuoteParts (ответ на запрос по заявке). */
    public function request(): BelongsTo
    {
        return $this->belongsTo(Request::class);
    }

    /** Цена годится как цена позиции: оригинал или отклонение, принятое к закупке. */
    public function countsAsItemPrice(): bool
    {
        // «Игнорировать» — снабжение решило, что предложение не о том: цены позиции нет.
        if ($this->ignored_at !== null) {
            return false;
        }

        return ($this->kind ?? 'original') === 'original' || $this->review_status === self::REVIEW_ACCEPTED;
    }

    /** Действующие предложения — то же, что isUsable(), запросом. */
    public function scopeUsable(\Illuminate\Database\Eloquent\Builder $q): \Illuminate\Database\Eloquent\Builder
    {
        return $q->where('superseded', false)->whereIn('status', ['active', 'expiring'])
            ->where(fn ($w) => $w->whereNull('valid_until')->orWhere('valid_until', '>=', now()->toDateString()));
    }

    /** Действует: не вытеснен и не истёк (и по статусу QuoteParts, и по сроку действия цены). */
    public function isUsable(): bool
    {
        return ! $this->superseded && in_array($this->status, ['active', 'expiring'], true) && ! $this->isExpired();
    }

    /**
     * Срок цены прошёл: статус QuoteParts меняется с опозданием, и цена «до 16.11» 17.11 ещё шла в выгрузку
     * как действующая (АТ-Электро, YuanQi, 17.11.2026).
     */
    public function isExpired(): bool
    {
        return $this->valid_until !== null && $this->valid_until->lt(now()->startOfDay());
    }

    /**
     * Во сколько раз цена поставщика отличается от цены нашей единицы: снабжение указало «цена за unit_from_qty —
     * нужна за unit_to_qty» (OTI: за 1 ступень, позиция — комплект на 10 → ×10). 1 — пересчёта нет.
     */
    public function unitFactor(): float
    {
        $from = (float) ($this->unit_from_qty ?? 0);
        $to = (float) ($this->unit_to_qty ?? 0);

        return $from > 0 && $to > 0 ? $to / $from : 1.0;
    }

    public function hasUnitConversion(): bool
    {
        return abs($this->unitFactor() - 1.0) > 1e-9;
    }

    /**
     * Цена нашей единицы — в выгрузку 1С, выбор поставщика и сравнение: заданная вручную (UniSystem M16131, 20.11.2026:
     * разбор взял итог с доставкой и НДС), иначе цена поставщика с пересчётом единицы и с НДС, если поставщик работает с
     * НДС, а цену назвал без него (SupplierVatService).
     */
    public function exportPrice(): ?float
    {
        if ($this->manual_price !== null) {
            return round((float) $this->manual_price, 4);
        }

        return $this->price !== null ? round((float) $this->price * $this->unitFactor() * $this->vatFactor(), $this->hasVatAdded() ? 2 : 4) : null;
    }

    /** Поставщик сказал «цена без НДС» — рублёвая цена, к которой НДС ещё не прибавлен (пометку ставит разбор QuoteParts). */
    public function isQuotedWithoutVat(): bool
    {
        return $this->currency === 'RUB' && preg_match(self::WITHOUT_VAT, (string) $this->note) === 1
            && preg_match('/(?<![\p{L}])цена\s+с\s+НДС/iu', (string) $this->note) !== 1;
    }

    /** «цена без НДС» / «цена без НДС, НДС 5%» в примечании; «…; у поставщика с НДС 19%» — не она (цена уже пересчитана). */
    private const WITHOUT_VAT = '/(?<![\p{L}])без\s+(?:уч[её]та\s+)?НДС(?![\p{L}])(?:,\s*НДС\s*(\d+(?:[.,]\d+)?)\s*%)?/iu';

    /** Ставка НДС, которую назвал сам поставщик («цена без НДС, НДС 5%»); null — не назвал. */
    public function statedVatPercent(): ?float
    {
        return preg_match(self::WITHOUT_VAT, (string) $this->note, $m) === 1 && isset($m[1]) ? (float) str_replace(',', '.', $m[1]) : null;
    }

    /** К цене прибавлен НДС; у цены, заданной вручную, — нет: её пишут такой, какая нужна. */
    public function hasVatAdded(): bool
    {
        return $this->manual_price === null && (float) $this->vat_percent > 0;
    }

    public function vatFactor(): float
    {
        return $this->hasVatAdded() ? 1 + (float) $this->vat_percent / 100 : 1.0;
    }

    /** «цена с НДС 22% (поставщик назвал 720 RUB без НДС)» — в комментарий 1С; null — НДС не прибавляли. */
    public function vatNote(): ?string
    {
        if (! $this->hasVatAdded() || $this->price === null) {
            return null;
        }
        $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ' '), '0'), ',');

        return 'цена с НДС '.$num($this->vat_percent).'% (поставщик назвал '.$num($this->price).' '.$this->currency.' без НДС)';
    }

    /** Примечание поставщика для комментария 1С: НДС прибавлен — слова «цена без НДС» о цене в файле уже неправда. */
    public function noteForExport(): string
    {
        $note = trim((string) $this->note);
        if (! $this->hasVatAdded()) {
            return $note;
        }

        return trim((string) preg_replace('/(?:^|;)\s*цена\s+без\s+НДС(?:,\s*НДС\s*[\d.,]+\s*%)?\s*(?=;|$)/iu', '', $note), "; \t\n");
    }

    /** Под каким поставщиком цена уходит в 1С: у агента — указанный человеком, иначе тот, кто дал цену. */
    public function exportKey(): ?string
    {
        return $this->export_supplier_key ?? $this->supplier_key;
    }

    /** Цена агента, для которой указан другой, конкретный поставщик. */
    public function hasConcreteSupplier(): bool
    {
        return $this->export_supplier_key !== null && $this->export_supplier_key !== $this->supplier_key;
    }

    /** «SICOR S.p.A (через UniSystem)» — кого закупаем, для людей. */
    public function exportSupplierLabel(?string $name = null): string
    {
        $own = (string) ($this->supplier_name ?: $this->supplier_key);

        if (! $this->hasConcreteSupplier()) {
            return $name ?: $own;
        }
        $name = (string) ($name ?: $this->export_supplier_name);

        // В 1С поставщик часто так и назван: «SICOR Italy (запрос-заказ через UniSystem)».
        return mb_stripos($name, $own) !== false ? $name : $name.' (через '.$own.')';
    }

    public function hasManualPrice(): bool
    {
        return $this->manual_price !== null;
    }

    /** «цена поставщика 901,47 EUR, в 1С — 746,64 (указана вручную)» — в комментарий 1С; null — не задана. */
    public function manualPriceNote(): ?string
    {
        if ($this->manual_price === null) {
            return null;
        }
        $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', ' '), '0'), ',');

        return 'цена поставщика '.($this->price !== null ? $num($this->price).' '.$this->currency : '—').', в 1С — '.$num($this->manual_price).' (указана вручную)';
    }

    /** «цена поставщика 62,90 USD за 1, пересчитано на 10» — в комментарий 1С; null — пересчёта нет. */
    public function unitConversionNote(): ?string
    {
        if (! $this->hasUnitConversion() || $this->price === null) {
            return null;
        }
        $num = fn ($v, $d) => rtrim(rtrim(number_format((float) $v, $d, ',', ' '), '0'), ',');

        return 'цена поставщика '.$num($this->price, 4).' '.$this->currency.' за '.$num($this->unit_from_qty, 3)
            .', пересчитано на '.$num($this->unit_to_qty, 3);
    }

    /**
     * Цена за кусок / упаковку / набор из нескольких единиц: «за 135 m (≈ 239,67 RUB за m)»; null — за единицу.
     */
    public function priceForNote(): ?string
    {
        $qty = $this->price_for_qty !== null ? (float) $this->price_for_qty : 0.0;
        if ($qty <= 1) {
            return null;
        }
        $num = fn ($v, $d) => rtrim(rtrim(number_format((float) $v, $d, ',', ' '), '0'), ',');
        $unit = trim((string) $this->price_for_unit) !== '' ? ' '.trim((string) $this->price_for_unit) : '';
        $per = $this->price !== null ? ' (≈ '.$num((float) $this->price * $this->vatFactor() / $qty, 2).' '.$this->currency.' за'.($unit !== '' ? $unit : ' ед.').')' : '';

        return 'цена за '.$num($qty, 3).$unit.$per;
    }
}
