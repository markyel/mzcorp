<?php

namespace App\Services\Quotes;

use App\Models\CatalogItem;
use App\Models\OutboundQuote;
use App\Models\OutboundQuoteItem;
use App\Models\RequestItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Auto-enrich `RequestItem.catalog_item_id` после OutboundQuoteItemMatcher.
 *
 * Логика: если в КП менеджер вручную подобрал M-SKU из нашего каталога, а
 * позиция заявки была ещё не сматчена с каталогом (`catalog_item_id IS NULL`) —
 * подхватываем catalog_item_id обратно в заявку. Это удобно для:
 *  - Hero «Сматчено N/M»: M-SKU из КП — авторитетный источник;
 *  - Use-case A / brand_article fallback: catalog данные приходят в payload;
 *  - Дальнейшего refresh-парсинга (Phase 3, supplier flow).
 *
 * Не использует RequestItemEditor::linkToCatalog, потому что enrich происходит
 * из job-контекста без User. Audit-запись пишется напрямую в
 * `payload.manual_edits[]` с `source=outbound_quote` и `action=auto_link_from_quote`
 * (формат совместим с UI Activity-tab фильтрами).
 *
 * Идемпотентность: та же карточка — пропуск. Другая карточка — КП её перебивает только по quoteOverridesCard
 * (одна строка КП на позицию, карточку ставил не человек — или строку привязал человек), с 20.11.2026.
 */
class OutboundQuoteCatalogEnricher
{
    /**
     * @return array{enriched: int, skipped_already_linked: int, skipped_other: int}
     */
    public function enrich(OutboundQuote $quote): array
    {
        $stats = ['enriched' => 0, 'skipped_already_linked' => 0, 'skipped_other' => 0];

        $quote->loadMissing('items.catalogItem', 'items.requestItem.variants');
        // Кандидаты — quote_item'ы с matched_catalog_item_id + matched_request_item_id.
        $candidates = $quote->items->filter(
            fn (OutboundQuoteItem $qi) => $qi->matched_catalog_item_id !== null
                && $qi->matched_request_item_id !== null
        );
        if ($candidates->isEmpty()) {
            // Карточки M-артикула ещё нет в каталоге — связь новой позиции T → M всё равно запоминаем.
            $this->linkDrafts($quote);

            return $stats;
        }

        $linesByItem = $candidates->groupBy('matched_request_item_id');

        foreach ($candidates as $qi) {
            $ri = $qi->requestItem;
            $catalog = $qi->catalogItem;
            if (! $ri instanceof RequestItem || ! $catalog instanceof CatalogItem) {
                $stats['skipped_other']++;

                continue;
            }
            // Карточка варианта на выбор (request_item_variants) — не карточка позиции: вариант остаётся вариантом.
            if ($ri->variants->contains('catalog_item_id', $catalog->id)) {
                $stats['skipped_other']++;

                continue;
            }
            $replaced = $ri->catalog_item_id;
            if ($replaced !== null && ($replaced === $catalog->id || ! self::quoteOverridesCard($qi, $ri, $linesByItem->get($ri->id)))) {
                $stats['skipped_already_linked']++;

                continue;
            }

            DB::transaction(function () use ($ri, $catalog, $qi, $quote, $replaced) {
                $ri->catalog_item_id = $catalog->id;

                $payload = is_array($ri->quality_assessment_payload) ? $ri->quality_assessment_payload : [];

                $payload['catalog_match'] = [
                    'method' => 'outbound_quote',
                    'matched_at' => now()->toIso8601String(),
                    'catalog_item_id' => $catalog->id,
                    'catalog_sku' => $catalog->sku,
                    'source' => 'outbound_quote',
                    'outbound_quote_id' => $quote->id,
                    'outbound_quote_item_id' => $qi->id,
                ] + ($replaced !== null ? ['replaced_catalog_item_id' => $replaced] : []);
                $payload['catalog'] = [
                    'catalog_item_id' => $catalog->id,
                    'sku' => $catalog->sku,
                    'brand' => $catalog->brand,
                    'brand_article' => $catalog->brand_article,
                    'unit_name' => $catalog->unit_name,
                    'part_type' => $catalog->part_type,
                    'form_factor' => $catalog->form_factor,
                    'price' => $catalog->price,
                    'stock_available' => $catalog->stock_available,
                ];

                $audit = is_array($payload['manual_edits'] ?? null) ? $payload['manual_edits'] : [];
                $audit[] = [
                    'action' => $replaced !== null ? 'relink_from_quote' : 'auto_link_from_quote',
                    'old' => ['catalog_item_id' => $replaced],
                    'source' => 'outbound_quote',
                    'outbound_quote_id' => $quote->id,
                    'outbound_quote_item_id' => $qi->id,
                    'catalog_item_id' => $catalog->id,
                    'catalog_sku' => $catalog->sku,
                    'by' => 'system',
                    'at' => now()->toIso8601String(),
                ];
                $payload['manual_edits'] = $audit;

                $ri->quality_assessment_payload = $payload;
                $ri->save();
            });

            $stats['enriched']++;

            Log::info('OutboundQuoteCatalogEnricher: auto-linked catalog from outbound quote', [
                'request_item_id' => $ri->id,
                'catalog_item_id' => $catalog->id,
                'catalog_sku' => $catalog->sku,
                'outbound_quote_id' => $quote->id,
                'outbound_quote_item_id' => $qi->id,
                'replaced_catalog_item_id' => $replaced,
            ]);
        }

        $this->linkDrafts($quote);

        return $stats;
    }

    /**
     * Новая позиция (код T-… в QuoteParts) в КП под M-артикулом: предложения поставщиков, выбор и строка выгрузки — на
     * карточку, как при ручном вводе M-артикула (PriceDraftSkuService::linkFromQuote, 02.12.2026). Только когда строка
     * КП у позиции одна и карточка позиции — из неё (варианты, аксессуары, ручная привязка — не трогаем). Карточки в
     * каталоге ещё нет (товар заведён в 1С под это КП) — связь T → M ждёт её. Сбой не мешает разбору КП.
     */
    /**
     * @return list<array{draft: string, sku: string, result: string, request_item_id: int}>
     */
    public function linkDrafts(OutboundQuote $quote, bool $dry = false): array
    {
        $out = [];
        $drafts = app(\App\Services\QuoteParts\PriceDraftSkuService::class);
        foreach ($quote->items->whereNotNull('matched_request_item_id')->groupBy('matched_request_item_id') as $lines) {
            $qi = $lines->first();
            $ri = $qi->requestItem?->fresh();
            if ($lines->count() !== 1 || $ri === null || ! str_starts_with((string) $ri->quoteparts_code, 'T-')) {
                continue;
            }
            $sku = $qi->catalogItem?->sku
                ?? \App\Console\Commands\QuotesLinkNewCardsCommand::sku((string) $qi->raw_article)
                ?? \App\Console\Commands\QuotesLinkNewCardsCommand::sku((string) $qi->raw_name);
            $ours = $qi->matched_catalog_item_id !== null ? (int) $ri->catalog_item_id === (int) $qi->matched_catalog_item_id : $ri->catalog_item_id === null;
            if ($sku === null || ! $ours) {
                continue;
            }
            try {
                $out[] = ['draft' => (string) $ri->quoteparts_code, 'sku' => $sku, 'result' => $drafts->linkFromQuote((string) $ri->quoteparts_code, $sku, $dry), 'request_item_id' => (int) $ri->id];
            } catch (\Throwable $e) {
                Log::warning('OutboundQuoteCatalogEnricher: draft link failed', ['request_item_id' => $ri->id, 'draft' => $ri->quoteparts_code, 'sku' => $sku, 'error' => $e->getMessage()]);
            }
        }

        return $out;
    }

    /**
     * КП перебивает карточку позиции: что предложили клиенту — то и позиция (MZ2026-02473, 20.11.2026: у «Пускателя
     * LC1DS32» осталась автопривязка M32038, хотя в КП — замена M04160; «ЗАМЕНЕНО на M03809», «снят с производства»,
     * автопривязка к D587 при КП на D557). Только когда ясно, что строка — про эту позицию:
     *  - к позиции привязана одна строка КП с карточкой: две и больше — это вариант + аксессуар («канат» и «барабан для
     *    каната», левая и правая гребёнка) или выбор из нескольких поручней, а не замена;
     *  - карточку позиции ставил не человек — разве что и строку КП к позиции привязал человек.
     *
     * @param  \Illuminate\Support\Collection<int, OutboundQuoteItem>|null  $linesOfItem  строки этого КП с карточкой на этой позиции
     */
    public static function quoteOverridesCard(OutboundQuoteItem $qi, RequestItem $ri, ?\Illuminate\Support\Collection $linesOfItem): bool
    {
        if (! $ri->is_active || $linesOfItem === null || $linesOfItem->isEmpty()) {
            return false;
        }
        // Снятая карточка («(ЗАМЕНЕН НА M27245 + M31084) Блок управления…») позицию не перебивает: у позиции, как
        // правило, уже её замена (MZ2026-02342).
        if (\App\Services\Catalog\CatalogResolutionService::replacementSku($qi->catalogItem?->name) !== null) {
            return false;
        }
        // Несколько строк на позицию — варианты или аксессуар: карточку не меняем, если она среди предложенных или
        // похожа на позицию. Явно чужую (с позицией ни одного общего слова, среди вариантов её нет) — меняем на первый
        // вариант: поручень с карточкой датчика M11915, в КП три поручня (MZ2026-03129, 29.11.2026).
        if ($linesOfItem->count() > 1) {
            $current = $ri->catalogItem;
            if ($current === null
                || $linesOfItem->contains(fn ($l) => (int) $l->matched_catalog_item_id === (int) $current->id)
                || OutboundQuoteItemMatcher::nameSimilarity((string) $current->name, (string) $ri->parsed_name) > 0
                || (int) $linesOfItem->sortBy('position')->first()->id !== (int) $qi->id) {
                return false;
            }
        }
        if ($qi->match_source === OutboundQuoteItem::MATCH_SOURCE_MANUAL) {
            return true;
        }
        // Строку связали по совпадению карточек, а карточку позиции потом сменили — её сменили сознательно.
        if ($qi->match_source === OutboundQuoteItem::MATCH_SOURCE_CATALOG_TO_REQUEST) {
            return false;
        }
        $payload = is_array($ri->quality_assessment_payload) ? $ri->quality_assessment_payload : [];
        if (($payload['catalog_match']['method'] ?? null) === 'manual_link') {
            return false;
        }

        // Строка КП и позиция — про один товар: у карточки из КП с позицией (или её нынешней карточкой) хотя бы два
        // общих слова. Иначе это промах связки, не замена: «КВШ D=600» ↔ «Барабан для канатов», «Плата энкодера» ↔
        // «Датчик положения» (прогон по КП за 60 дней, 20.11.2026).
        $offered = (string) $qi->catalogItem?->name;
        foreach ([(string) $ri->parsed_name, (string) $ri->catalogItem?->name] as $name) {
            if ($offered !== '' && $name !== '' && OutboundQuoteItemMatcher::nameSimilarity($offered, $name) > 0) {
                return true;
            }
        }

        return false;
    }
}
