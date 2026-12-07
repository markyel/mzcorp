<?php

namespace App\Services\Quotations;

use App\Enums\OrganizationPricingMode;
use App\Enums\QuotationStatus;
use App\Models\CatalogItem;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Request;
use App\Models\RequestItem;
use App\Models\User;
use App\Services\Clients\ClientDiscountImportService;
use App\Services\Quotes\AutoQuoteRuleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Жизненный цикл КП (исходящего). Single source of truth для:
 *  - создания первого draft'а из RequestItem'ов (auto-fill из сматченных позиций каталога)
 *  - пересчёта итогов (subtotal / discount_amount / total / vat_amount)
 *  - применения правила «MAX(price × (1 - discount%), price_min)»
 *  - freeze версии (immutable snapshot для отправки)
 *  - markSent / markAccepted / markRejected / markCancelled
 *
 * Архитектурные решения см. в doc-блоках migration'ов
 * (2026_05_23_120000_create_quotations_table.php) и enum'а QuotationStatus.
 */
class QuotationService
{
    /**
     * Создать новый КП-черновик для заявки.
     *
     * Авто-fill items: для каждой active RequestItem с непустым
     * catalog_item_id создаётся QuotationItem со snapshot'ом каталога.
     * Несматченные позиции **пропускаются** (по решению из MEMORY:
     * «КП включает только сматченные, остальные показываем warning'ом»).
     *
     * Recipient: client_name / client_email из Request (default).
     * ИНН/адрес — оставляем пустыми, менеджер заполняет.
     */
    public function createDraft(Request $request, User $byUser): Quotation
    {
        return DB::transaction(function () use ($request, $byUser) {
            // Режим цены наследуется от организации-заказчика (если привязана).
            // cost_plus → цена = себестоимость + наценка, скидка обнуляется
            // (см. recalcTotals). Наценку фиксируем на КП для immutability.
            // Организацию ищем так же, как автоматическое КП: сначала привязка
            // заявки, потом — по адресу клиента. Без этого КП, собранное руками
            // по заявке без привязки, выходило вообще без скидки, хотя у того же
            // адреса в системе есть юрлицо с условиями (кейс M-2026-17117:
            // order@liftway.store, скидка не подтянулась ни разу).
            $org = $request->organization ?: app(AutoQuoteRuleService::class)->organizationFor($request);
            $pricingMode = $org?->pricing_mode ?? OrganizationPricingMode::Standard;
            $isCostPlus = $pricingMode === OrganizationPricingMode::CostPlus;
            // Скидка — из карточки организации или выгрузки по ИНН. В режиме
            // «себестоимость + наценка» скидки нет: цена считается от закупочной.
            $discount = $isCostPlus ? 0.0 : app(ClientDiscountImportService::class)->discountFor($org);

            $quotation = new Quotation([
                'request_id' => $request->id,
                'internal_code' => $this->generateInternalCode(),
                'version' => 1,
                'status' => QuotationStatus::Draft->value,
                'recipient_name' => $request->client_name ?: $request->client_email,
                'responsible_user_id' => $request->assigned_user_id ?: $byUser->id,
                'valid_days' => 5,
                'discount_percent' => $discount,
                // ИНН подставляем, когда организация опознана: он и в печатной
                // форме нужен, и показывает менеджеру, чьи условия применились.
                'recipient_inn' => $org?->inn,
                'pricing_mode' => $pricingMode->value,
                'cost_markup_percent' => $isCostPlus
                    ? (float) config('services.pricing.cost_plus_markup', 15)
                    : null,
                'vat_rate' => (float) app_setting('tax.vat_percent', config('services.tax.vat_percent', 22)),
                'created_by_user_id' => $byUser->id,
            ]);
            $quotation->save();

            $this->autoFillItemsFromRequest($quotation, $request);
            $this->recalcTotals($quotation);

            Log::info('QuotationService: draft created', [
                'request_id' => $request->id,
                'quotation_id' => $quotation->id,
                'internal_code' => $quotation->internal_code,
                'items_count' => $quotation->items()->count(),
                'by_user_id' => $byUser->id,
            ]);

            return $quotation->fresh('items');
        });
    }

    /**
     * Создать новую версию КП на основе текущего draft'а (Hybrid versioning,
     * семантика «второй вариант»).
     *
     * UX-сценарий: менеджер хочет предложить клиенту второй вариант
     * комплектации (например, дороже-быстрее vs дешевле-долго). Клонирует
     * текущий draft в v+1 — обе версии становятся в timeline'е КП:
     *  - старая v1 → cancelled (frozen snapshot, видна для просмотра)
     *  - новая v2 → draft, активна для редактирования
     *
     * Правки внутри одной версии идут in-place через wire:blur (auto-save),
     * НЕ требуют явного «сохранить». Эта кнопка — только для развилки
     * «начать новый вариант».
     *
     * При markSent (Фаза 4) — то же самое, только новая версия не создаётся
     * автоматически; sent → immutable, чтобы редактировать дальше — менеджер
     * жмёт «Создать новый вариант» снова.
     */
    public function createNextVersion(Quotation $current, User $byUser, ?string $reason = null): Quotation
    {
        if (! $current->status->isEditable()) {
            throw new \DomainException("Quotation {$current->internal_code} not editable (status={$current->status->value})");
        }

        return DB::transaction(function () use ($current, $byUser, $reason) {
            $clone = $current->replicate(['internal_code', 'sent_at', 'sent_email_message_id', 'accepted_at', 'declined_at', 'cancelled_at']);
            $clone->version = $current->version + 1;
            $clone->status = QuotationStatus::Draft->value;
            $clone->internal_code = $this->generateInternalCode();
            $clone->created_by_user_id = $byUser->id;
            $clone->save();

            foreach ($current->items as $item) {
                $itemClone = $item->replicate();
                $itemClone->quotation_id = $clone->id;
                $itemClone->save();
            }

            $current->forceFill([
                'status' => QuotationStatus::Cancelled->value,
                'cancelled_at' => now(),
                'notes' => trim(($current->notes ? $current->notes."\n" : '')
                    .'Заморожена при создании v'.$clone->version
                    .($reason ? ': '.$reason : '')),
            ])->save();

            Log::info('QuotationService: next version created', [
                'request_id' => $current->request_id,
                'previous_quotation_id' => $current->id,
                'new_quotation_id' => $clone->id,
                'new_version' => $clone->version,
                'by_user_id' => $byUser->id,
            ]);

            return $clone->fresh('items');
        });
    }

    /**
     * Пересчитать subtotal/discount/total/vat. Дёргается:
     *  - после createDraft (auto-fill)
     *  - после каждого item-update в QuotationEditor
     *  - после refreshPrices
     *
     * Формула per-item:
     *   effective_discount = item.discount_percent ?? quotation.discount_percent
     *   final_unit_price = MAX(catalog_unit_price × (1 - effective_discount/100),
     *                          catalog_price_min ?? 0)
     *   line_total = final_unit_price × qty
     *   vat_amount = line_total - (line_total / (1 + vat_rate/100))   // НДС в т.ч.
     *
     * Итоги quotation:
     *   subtotal = SUM(catalog_unit_price × qty)
     *   discount_amount = subtotal - SUM(line_total)
     *   total = SUM(line_total)
     *   vat_amount = SUM(item.vat_amount)
     */
    public function recalcTotals(Quotation $quotation): void
    {
        $vatRate = (float) $quotation->vat_rate;
        $generalDiscount = (float) $quotation->discount_percent;

        // Спец-режим «Себестоимость + наценка» (Organization::pricing_mode).
        // Цена = закупочная × (1 + наценка), БЕЗ пола price_min и БЕЗ скидок.
        // Наценка зафиксирована на КП (cost_markup_percent) для immutability.
        $isCostPlus = $quotation->isCostPlus();
        $markup = (float) ($quotation->cost_markup_percent
            ?? config('services.pricing.cost_plus_markup', 15));

        $subtotal = 0.0;
        $total = 0.0;
        $vatTotal = 0.0;

        foreach ($quotation->items as $item) {
            if ($isCostPlus) {
                $purchase = $item->catalog_purchase_price !== null
                    ? (float) $item->catalog_purchase_price
                    : null;
                // Нет себестоимости в снапшоте — fallback на каталожную цену
                // (не даём уронить позицию в 0). Такие позиции печатаются без скидки.
                $finalUnitPrice = $purchase !== null && $purchase > 0
                    ? round($purchase * (1 + $markup / 100), 2)
                    : (float) $item->catalog_unit_price;
            } else {
                $effectiveDiscount = $item->discount_percent !== null
                    ? (float) $item->discount_percent
                    : $generalDiscount;

                $finalUnitPrice = $this->computeFinalUnitPrice(
                    (float) $item->catalog_unit_price,
                    $item->catalog_price_min !== null ? (float) $item->catalog_price_min : null,
                    $effectiveDiscount,
                );
            }
            // billableQty учитывает метраж мерных позиций: цена за метр →
            // qty × piece_length; цена за штуку → qty. final_unit_price — цена за
            // единицу (за метр или за штуку), поэтому line_total = цена × billableQty.
            $billableQty = $item->billableQty();
            $lineTotal = round($finalUnitPrice * $billableQty, 2);
            // НДС в т.ч. — line_total включает НДС, выделяем.
            $itemVat = $vatRate > 0
                ? round($lineTotal - ($lineTotal / (1 + $vatRate / 100)), 2)
                : 0.0;

            $item->forceFill([
                'final_unit_price' => $finalUnitPrice,
                'line_total' => $lineTotal,
                'vat_amount' => $itemVat,
            ])->save();

            // База «до скидки» для subtotal: обычно каталожная цена. В cost_plus,
            // если наценённая себестоимость ВЫШЕ каталожной, берём её же (max),
            // чтобы discount_amount не ушёл в минус (в PDF это «чистая цена без скидки»).
            $wasBase = $isCostPlus
                ? max((float) $item->catalog_unit_price, $finalUnitPrice)
                : (float) $item->catalog_unit_price;

            $subtotal += $wasBase * $billableQty;
            $total += $lineTotal;
            $vatTotal += $itemVat;
        }

        $subtotal = round($subtotal, 2);
        $goodsTotal = round($total, 2);   // товары ПОСЛЕ скидки (без доставки)
        $vatTotal = round($vatTotal, 2);

        // Доставка: прибавляется к итогу, скидки на неё НЕ распространяются.
        // Цена НДС в т.ч. (весь КП «вкл. НДС») — её НДС-долю добавляем в vat_amount,
        // чтобы «в т. ч. НДС» и «К оплате» оставались согласованными.
        $deliveryPrice = round(max(0.0, (float) $quotation->delivery_price), 2);
        $deliveryVat = ($vatRate > 0 && $deliveryPrice > 0)
            ? round($deliveryPrice - ($deliveryPrice / (1 + $vatRate / 100)), 2)
            : 0.0;

        // total — ГРАНДТОТАЛ к оплате (товары со скидкой + доставка). subtotal и
        // discount_amount остаются ТОЛЬКО по товарам, поэтому «Итого со скидкой» в
        // PDF = subtotal − discount_amount, а «К оплате» = total.
        $grandTotal = round($goodsTotal + $deliveryPrice, 2);

        $quotation->forceFill([
            'subtotal' => $subtotal,
            'discount_amount' => round($subtotal - $goodsTotal, 2),
            'total' => $grandTotal,
            'vat_amount' => round($vatTotal + $deliveryVat, 2),
        ])->save();
    }

    /**
     * Правило заказчика: «При формировании цена со скидкой берётся наибольшая
     * между ценой с указанной скидкой и минимальной ценой из MDB».
     *
     * Защита от продажи ниже catalog_items.price_min даже когда менеджер
     * поставил большую скидку.
     *
     * @param  float|null  $catalogPriceMin  null = нет защиты, считаем как обычно
     * @param  float  $discountPercent  0..100
     */
    public function computeFinalUnitPrice(float $catalogUnitPrice, ?float $catalogPriceMin, float $discountPercent): float
    {
        $discounted = $catalogUnitPrice * (1 - max(0, min(100, $discountPercent)) / 100);
        if ($catalogPriceMin !== null && $catalogPriceMin > 0) {
            $discounted = max($discounted, $catalogPriceMin);
        }

        return round($discounted, 2);
    }

    /**
     * Пере-snapshot catalog данных в QuotationItems из текущих catalog_items.
     * Используется кнопкой «Обновить цены из каталога» в редакторе draft'а.
     * Для sent/accepted версий — запрещено.
     *
     * @return int сколько items реально обновлены (цена / lead_time изменились).
     */
    public function refreshPrices(Quotation $quotation): int
    {
        if (! $quotation->status->isEditable()) {
            throw new \DomainException("Quotation {$quotation->internal_code} not editable for price refresh");
        }
        $changed = 0;
        foreach ($quotation->items as $item) {
            if ($item->catalog_item_id === null) {
                continue;
            }
            /** @var CatalogItem|null $cat */
            $cat = CatalogItem::find($item->catalog_item_id);
            if (! $cat) {
                continue;
            }
            $before = [
                $item->catalog_unit_price, $item->catalog_price_min, $item->catalog_purchase_price,
                $item->catalog_lead_time_days, $item->catalog_in_stock,
                $item->catalog_stock_available, $item->catalog_stock_in_transit,
            ];
            $this->fillSnapshotFromCatalog($item, $cat);
            $after = [
                $item->catalog_unit_price, $item->catalog_price_min, $item->catalog_purchase_price,
                $item->catalog_lead_time_days, $item->catalog_in_stock,
                $item->catalog_stock_available, $item->catalog_stock_in_transit,
            ];
            if ($before !== $after) {
                $item->save();
                $changed++;
            }
        }
        if ($changed > 0) {
            $this->recalcTotals($quotation->fresh('items'));
        }

        return $changed;
    }

    /**
     * Отметить КП как отправленный (вызывается из ComposeForm post-send hook
     * когда detected_artifacts содержит quotation_sent marker).
     */
    public function markSent(Quotation $quotation, int $emailMessageId): void
    {
        $quotation->forceFill([
            'status' => QuotationStatus::Sent->value,
            'sent_email_message_id' => $emailMessageId,
            'sent_at' => now(),
            'snapshot_company' => $quotation->snapshot_company ?: config('services.company'),
        ])->save();

        Log::info('QuotationService: marked sent', [
            'quotation_id' => $quotation->id,
            'internal_code' => $quotation->internal_code,
            'email_message_id' => $emailMessageId,
        ]);
    }

    public function markAccepted(Quotation $quotation): void
    {
        $quotation->forceFill([
            'status' => QuotationStatus::Accepted->value,
            'accepted_at' => now(),
        ])->save();
    }

    public function markRejected(Quotation $quotation, ?string $reason = null): void
    {
        $patch = ['status' => QuotationStatus::Rejected->value, 'declined_at' => now()];
        if ($reason) {
            $patch['notes'] = trim(($quotation->notes ? $quotation->notes."\n" : '').'Отклонено: '.$reason);
        }
        $quotation->forceFill($patch)->save();
    }

    public function markCancelled(Quotation $quotation, ?string $reason = null): void
    {
        $patch = ['status' => QuotationStatus::Cancelled->value, 'cancelled_at' => now()];
        if ($reason) {
            $patch['notes'] = trim(($quotation->notes ? $quotation->notes."\n" : '').'Отменено: '.$reason);
        }
        $quotation->forceFill($patch)->save();
    }

    /**
     * Поднимает items из RequestItem'ов где catalog_item_id != null.
     * Несматченные skip с warning'ом (см. createDraft doc).
     */
    private function autoFillItemsFromRequest(Quotation $quotation, Request $request): void
    {
        $position = 0;
        // Позиции с карточкой каталога — и позиции, у которых карточка есть хотя бы у одного варианта на выбор.
        $items = $request->items()
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNotNull('catalog_item_id')
                ->orWhereHas('variants', fn ($v) => $v->whereNotNull('catalog_item_id')))
            ->with(['catalogItem', 'variants.catalogItem'])
            ->orderBy('position')
            ->get();

        foreach ($items as $reqItem) {
            /** @var RequestItem $reqItem */
            // Позиция (вариант 1), за ней её варианты на выбор (RequestItemVariant) — строками с пометкой; итог КП —
            // сумма всех строк (решение 07.12.2026).
            $lines = [[$reqItem->catalogItem, $reqItem->variants->isNotEmpty() ? 'Вариант 1 — на выбор' : null]];
            foreach ($reqItem->variants as $variant) {
                $lines[] = [$variant->catalogItem, "Вариант {$variant->position} — на выбор"];
            }
            foreach ($lines as [$cat, $note]) {
                if ($cat) {
                    $this->addRequestItemLine($quotation, $reqItem, $cat, ++$position, $note);
                }
            }
        }
    }

    private function addRequestItemLine(Quotation $quotation, RequestItem $reqItem, CatalogItem $cat, int $position, ?string $note): void
    {
        // qty остаётся в ШТУКАХ (parsed_qty), а вторую размерность (метраж)
        // снапшотим отдельно. bill_by_length = как менеджер выставил единицу
        // цены в карточке позиции (billing_unit): если effectiveUnit совпадает
        // с parsed_length_unit — цена за метр, сумму умножаем на длину. Так КП
        // показывает «6 шт × 55 м» и не теряет метраж (см. QuotationItem::billableQty).
        $isMeasured = $reqItem->isMeasured();
        $billByLength = $isMeasured
            && mb_strtolower(trim((string) $reqItem->effectiveUnit()))
                === mb_strtolower(trim((string) $reqItem->parsed_length_unit));

        $item = new QuotationItem([
            'quotation_id' => $quotation->id,
            'position' => $position,
            'request_item_id' => $reqItem->id,
            'catalog_item_id' => $cat->id,
            'qty' => (float) ($reqItem->parsed_qty ?: 1),
            'unit' => $reqItem->parsed_unit ?: 'шт',
            'piece_length' => $isMeasured ? (float) $reqItem->parsed_length : null,
            'piece_length_unit' => $isMeasured ? $reqItem->parsed_length_unit : null,
            'bill_by_length' => $billByLength,
        ]);
        $this->fillSnapshotFromCatalog($item, $cat);
        if ($note !== null) {
            $item->notes = $note;
        }
        $item->save();
    }

    /**
     * Заполнить snapshot-поля item'а из catalog. Используется при autoFill
     * и при refreshPrices.
     */
    private function fillSnapshotFromCatalog(QuotationItem $item, CatalogItem $cat): void
    {
        $item->catalog_unit_price = (float) ($cat->price ?: 0);
        $item->catalog_price_min = $cat->price_min !== null ? (float) $cat->price_min : null;
        // Себестоимость (внутренняя) — база для режима cost_plus. Снапшотим всегда.
        $item->catalog_purchase_price = $cat->purchase_price !== null ? (float) $cat->purchase_price : null;
        $item->catalog_lead_time_days = $cat->lead_time_days;
        $item->catalog_in_stock = ((int) ($cat->stock_available ?? 0)) > 0;
        $item->catalog_stock_available = $cat->stock_available;
        // Снапшот свободных остатков в пути — для разбивки срока поставки в КП
        // (наличие → приходы по датам → под заказ). См. QuotationItem::deliveryRows().
        $item->catalog_stock_in_transit = $cat->stock_in_transit;
        $item->snapshot_name = (string) $cat->name;
        $item->snapshot_sku = $cat->sku;
        $item->snapshot_brand = $cat->brand;
        $item->snapshot_brand_article = $cat->brand_article;
        $item->snapshot_photo_url = $cat->photo_url;
        // Срок поставки НЕ префиллим в delivery_text: deliveryRows() сам считает
        // разбивку (наличие/приходы/под-заказ) из снапшотов. Ручной delivery_text —
        // только явный override менеджера (иначе он схлопнул бы разбивку в одну строку).
    }

    /**
     * Сгенерировать КП-2026-NNNN. Год = текущий, NNNN = nextval из
     * quotations_seq.  Sequence монотонно растёт независимо от года —
     * это компромисс: на 1 января номер не сбрасывается. Если потребуется
     * yearly reset — переделать на per-year sequence (отдельная миграция).
     */
    private function generateInternalCode(): string
    {
        $next = (int) DB::selectOne("SELECT nextval('quotations_seq') AS n")->n;
        $year = now()->year;

        return sprintf('КП-%d-%04d', $year, $next);
    }
}
