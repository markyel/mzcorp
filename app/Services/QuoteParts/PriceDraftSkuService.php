<?php

namespace App\Services\QuoteParts;

use App\Models\CatalogItem;
use App\Models\CatalogItemSupplierChoice;
use App\Models\PriceDraftSku;
use App\Models\PricePosition;
use App\Models\QuotePartsOffer;
use App\Models\RequestItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * M-артикул новой позиции (13.11.2026). Позиция без M-артикула уходит в QuoteParts предварительной
 * (T-…, QuotePartsDraftService); когда снабжение узнаёт артикул, оно указывает его в «Актуализации цен»:
 *   - артикул есть в каталоге — позиция сразу привязывается к карточке (позиции заявок, предложения,
 *     выбор, список выгрузки), дальше QuotePartsDraftService::promoteMatched делает её в QuoteParts постоянной;
 *   - артикула в каталоге ещё нет — выбор и выгрузка идут по коду T-…, в файл 1С — под этим M-артикулом;
 *     как только 1С выгрузит товар, linkPending() привяжет позицию к карточке.
 * Каталог не пишем: он — копия корп. базы.
 */
class PriceDraftSkuService
{
    /** «M27410», в т.ч. набранное кириллической «М». */
    public static function normalize(string $sku): ?string
    {
        $sku = mb_strtoupper(trim(str_replace(['М', 'м'], 'M', $sku)));

        return preg_match('/^M\d{4,6}$/', $sku) === 1 ? $sku : null;
    }

    /**
     * @return array{sku: string, catalog_item_id: ?int}
     */
    public function assign(string $draftCode, string $sku, User $by): array
    {
        if (! str_starts_with($draftCode, 'T-')) {
            throw new \DomainException('M-артикул указывается только у новой позиции (T-…).');
        }
        $norm = self::normalize($sku);
        if ($norm === null) {
            throw new \DomainException('M-артикул — буква M и 4–6 цифр, например M27410.');
        }

        $row = PriceDraftSku::query()->updateOrCreate(['draft_code' => $draftCode], [
            'sku' => $norm, 'set_by_user_id' => $by->id, 'catalog_item_id' => null, 'linked_at' => null,
        ]);
        $item = CatalogItem::query()->where('sku', $norm)->first();
        if ($item !== null) {
            $this->link($row, $item);
        }
        Log::info('PriceDraftSku: assigned', ['draft' => $draftCode, 'sku' => $norm, 'catalog_item_id' => $item?->id, 'by' => $by->id]);

        return ['sku' => $norm, 'catalog_item_id' => $item?->id];
    }

    /**
     * M-артикул новой позиции — из нашего КП / счёта (02.12.2026). КП выдано из 1С, значит артикул известен: позиция
     * заявки получает карточку из КП (OutboundQuoteCatalogEnricher), а предложения поставщиков, выбор и строка выгрузки
     * оставались на коде T-…, и в «Актуализации цен» позиция висела «новой без карточки» (116 из 152 таких позиций с
     * выданным КП). Тот же перенос, что при ручном вводе M-артикула; карточки ещё нет — связь T → M запоминается, и
     * linkPending() привяжет её, когда 1С выгрузит товар. Связь, которую снабжение указало руками, не перебиваем.
     *
     * @return string linked — перенесено на карточку; pending — карточки ещё нет; same — уже связано так же;
     *                conflict — уже связано иначе (руками или другой карточкой); skip — не T-… или не M-артикул
     */
    public function linkFromQuote(string $draftCode, string $sku, bool $dry = false): string
    {
        $norm = self::normalize($sku);
        if (! str_starts_with($draftCode, 'T-') || $norm === null) {
            return 'skip';
        }
        $row = PriceDraftSku::query()->where('draft_code', $draftCode)->first();
        if ($row !== null && $row->sku !== $norm && ($row->catalog_item_id !== null || $row->set_by_user_id !== null)) {
            return 'conflict';
        }
        if ($row !== null && $row->sku === $norm && $row->catalog_item_id !== null) {
            return 'same';
        }
        $item = CatalogItem::query()->where('sku', $norm)->first();
        if ($dry) {
            return $item === null ? 'pending' : 'linked';
        }
        $row = PriceDraftSku::query()->updateOrCreate(['draft_code' => $draftCode], ['sku' => $norm]);
        if ($item === null) {
            return 'pending';
        }
        $this->link($row, $item);
        Log::info('PriceDraftSku: linked from quote', ['draft' => $draftCode, 'sku' => $norm, 'catalog_item_id' => $item->id]);

        return 'linked';
    }

    /** Снять M-артикул (ошиблись), пока позиция не привязана к карточке. */
    public function clear(string $draftCode): void
    {
        PriceDraftSku::query()->where('draft_code', $draftCode)->whereNull('catalog_item_id')->delete();
    }

    /** M-артикулы, которые за это время появились в каталоге, — к карточкам. @return int сколько привязано */
    public function linkPending(): int
    {
        $rows = PriceDraftSku::query()->whereNull('catalog_item_id')->get();
        if ($rows->isEmpty()) {
            return 0;
        }
        $items = CatalogItem::query()->whereIn('sku', $rows->pluck('sku')->unique())->get()->keyBy('sku');
        $n = 0;
        foreach ($rows as $row) {
            if (($item = $items->get($row->sku)) !== null) {
                $this->link($row, $item);
                $n++;
            }
        }

        return $n;
    }

    /** Позиция T-… — к карточке каталога: всё, что копилось по коду T-…, переходит на карточку. */
    private function link(PriceDraftSku $row, CatalogItem $item): void
    {
        $code = $row->draft_code;
        DB::transaction(function () use ($row, $item, $code) {
            // Позиции заявок: с карточкой QuotePartsDraftService::promoteMatched переведёт T-… в постоянную.
            RequestItem::query()->where('quoteparts_code', $code)->whereNull('catalog_item_id')
                ->update(['catalog_item_id' => $item->id, 'match_path' => \App\Enums\MatchPath::Manual->value]);
            QuotePartsOffer::query()->where('sku', $code)->whereNull('catalog_item_id')->update(['catalog_item_id' => $item->id]);
            // Внесённая вручную цена живёт только у нас — сразу под M-артикулом (у пришедших код сменит QuoteParts).
            QuotePartsOffer::query()->where('sku', $code)->whereNotNull('entered_by_user_id')->update(['sku' => $item->sku]);
            // Предложение, перенесённое с этой новой позиции: исходная карточка теперь известна.
            QuotePartsOffer::query()->where('moved_from_sku', $code)->whereNull('moved_from_catalog_item_id')->update(['moved_from_catalog_item_id' => $item->id]);

            // Выбор «Закупаем здесь»: у карточки свой выбор главнее.
            $draftChoice = CatalogItemSupplierChoice::query()->where('draft_code', $code)->first();
            if ($draftChoice !== null) {
                CatalogItemSupplierChoice::query()->where('catalog_item_id', $item->id)->exists()
                    ? $draftChoice->delete()
                    : $draftChoice->forceFill(['catalog_item_id' => $item->id, 'draft_code' => null])->save();
            }

            // Список выгрузки и завершённый сбор: строка T-… становится строкой M-артикула.
            $pos = PricePosition::query()->where('sku', $code)->first();
            if ($pos !== null) {
                PricePosition::query()->where('sku', $item->sku)->exists()
                    ? $pos->delete()
                    : $pos->forceFill(['sku' => $item->sku, 'catalog_item_id' => $item->id])->save();
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('price_purchase_decisions')) {
                DB::table('price_purchase_decisions')->whereNull('catalog_item_id')->where('sku', $item->sku)
                    ->update(['catalog_item_id' => $item->id]);
            }

            $row->forceFill(['catalog_item_id' => $item->id, 'linked_at' => now()])->save();
        });
    }
}
