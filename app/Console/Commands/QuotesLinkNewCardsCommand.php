<?php

namespace App\Console\Commands;

use App\Models\CatalogItem;
use App\Models\OutboundQuote;
use App\Models\OutboundQuoteItem;
use App\Services\Catalog\CatalogImportService;
use App\Services\Quotes\OutboundQuoteCatalogEnricher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Строки наших КП/счетов с M-артикулом, карточки которого в каталоге не было на момент разбора (менеджер завёл товар
 * в 1С под этот КП, импорт пришёл позже), получают карточку, как только она появилась, — и КП перебивает карточку
 * позиции по обычным правилам (OutboundQuoteCatalogEnricher). Иначе позиция навсегда оставалась на старой карточке:
 * MZ2026-03007 — КП 26.11 на замену CT60G M34950, карточка M34950 пришла 27.11, позиция осталась на CPI48 M27101 и
 * просилась в «К актуализации».
 *
 *   php artisan quotes:link-new-cards --dry-run
 *   php artisan quotes:link-new-cards --days=90
 */
class QuotesLinkNewCardsCommand extends Command
{
    protected $signature = 'quotes:link-new-cards
        {--days=60 : документы не старше N дней}
        {--dry-run : показать, ничего не менять}';

    protected $description = 'Строкам КП/счетов — карточки каталога, появившиеся после разбора документа';

    public function handle(OutboundQuoteCatalogEnricher $enricher): int
    {
        $dry = (bool) $this->option('dry-run');
        $lines = OutboundQuoteItem::query()
            ->whereNull('matched_catalog_item_id')
            ->whereHas('quote', fn ($q) => $q->whereNotNull('request_id')->where('created_at', '>=', now()->subDays(max(1, (int) $this->option('days'))))
                ->whereHas('request', fn ($r) => $r->where('created_at', '>=', (string) config('services.quotes.link_new_cards_since', '2026-11-09'))))
            ->where(fn ($q) => $q->where('raw_article', '~*', '[MМ][0-9]{4,6}')->orWhere('raw_name', '~*', '[MМ][0-9]{4,6}'))
            ->get();

        $linked = 0;
        $quotes = [];
        foreach ($lines as $line) {
            $sku = self::sku((string) $line->raw_article) ?? self::sku((string) $line->raw_name);
            $card = $sku !== null ? CatalogItem::query()->where('sku', $sku)->where('is_active', true)->first() : null;
            if ($card === null) {
                continue;
            }
            $linked++;
            $this->line(sprintf('КП/счёт #%d, строка #%d: %s → карточка #%d', $line->outbound_quote_id, $line->id, $sku, $card->id));
            if ($dry) {
                continue;
            }
            $line->matched_catalog_item_id = $card->id;
            $line->match_reason = mb_substr(trim('карточка '.$sku.' появилась в каталоге после разбора'.($line->match_reason ? ' · '.$line->match_reason : '')), 0, 500);
            $line->save();
            $quotes[$line->outbound_quote_id] = true;
        }

        $enriched = 0;
        foreach (array_keys($quotes) as $id) {
            $quote = OutboundQuote::query()->find($id);
            if ($quote === null) {
                continue;
            }
            try {
                $enriched += $enricher->enrich($quote)['enriched'];
            } catch (\Throwable $e) {
                Log::warning('quotes:link-new-cards: enrich failed', ['outbound_quote_id' => $id, 'error' => $e->getMessage()]);
            }
        }
        $this->info(sprintf('Строк с новой карточкой: %d, документов: %d, позиций с карточкой из КП: %d%s.', $linked, count($quotes), $enriched, $dry ? ' (проба)' : ''));

        return self::SUCCESS;
    }

    /** M-артикул строки: «M34950», «М34950» (кириллица) — первый отдельно стоящий. */
    public static function sku(string $text): ?string
    {
        return preg_match('/(?<![\p{L}\p{N}])M(\d{4,6})(?![\p{L}\p{N}])/u', CatalogImportService::cyrillicLookalikeFold($text), $m) ? 'M'.$m[1] : null;
    }
}
