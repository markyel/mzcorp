<?php

namespace App\Console\Commands;

use App\Models\OutboundQuote;
use App\Services\Quotes\OutboundQuoteCatalogEnricher;
use Illuminate\Console\Command;

/**
 * Новые позиции (код T-… в QuoteParts), по которым уже выдано КП / счёт под M-артикулом: предложения поставщиков,
 * выбор и строка выгрузки «Актуализации цен» — на карточку (OutboundQuoteCatalogEnricher::linkDrafts). Для КП,
 * разобранных до 02.12.2026: тогда перенос шёл только при ручном вводе M-артикула, и в «Актуализации цен» висели
 * «новыми без карточки» позиции с давно выданным КП. Заявки — с services.quotes.link_new_cards_since (как у
 * quotes:link-new-cards: решение заказчика).
 *
 *   php artisan quoteparts:link-drafts-from-quotes --dry-run
 *   php artisan quoteparts:link-drafts-from-quotes
 */
class QuotePartsLinkDraftsFromQuotesCommand extends Command
{
    protected $signature = 'quoteparts:link-drafts-from-quotes
        {--days=90 : КП / счета не старше N дней}
        {--dry-run : показать, ничего не менять}';

    protected $description = 'Новые позиции T-… с выданным КП — на карточку M-артикула в «Актуализации цен»';

    public function handle(OutboundQuoteCatalogEnricher $enricher): int
    {
        $dry = (bool) $this->option('dry-run');
        $quotes = OutboundQuote::query()
            ->whereNotNull('request_id')
            ->where('created_at', '>=', now()->subDays(max(1, (int) $this->option('days'))))
            ->whereHas('request', fn ($r) => $r->where('created_at', '>=', (string) config('services.quotes.link_new_cards_since', '2026-11-09')))
            ->whereHas('items.requestItem', fn ($i) => $i->where('quoteparts_code', 'like', 'T-%'))
            ->with('items.catalogItem', 'items.requestItem', 'request:id,internal_code')
            ->orderBy('id')
            ->get();

        $byDraft = [];
        foreach ($quotes as $quote) {
            foreach ($enricher->linkDrafts($quote, $dry) as $r) {
                $byDraft[$r['draft']] ??= ['sku' => $r['sku'], 'result' => $r['result'], 'quotes' => []];
                $byDraft[$r['draft']]['quotes'][] = $quote->request?->internal_code.' · '.$quote->document_number;
                // Один код — разные M-артикулы в разных КП: решает снабжение руками.
                if ($byDraft[$r['draft']]['sku'] !== $r['sku']) {
                    $byDraft[$r['draft']]['result'] = 'conflict';
                }
            }
        }

        $counts = [];
        foreach ($byDraft as $draft => $d) {
            $counts[$d['result']] = ($counts[$d['result']] ?? 0) + 1;
            $this->line(sprintf('%s → %s · %s · %s', $draft, $d['sku'], $d['result'], implode(', ', array_unique($d['quotes']))));
        }
        ksort($counts);
        $this->info('Новых позиций: '.count($byDraft).' · '.implode(', ', array_map(fn ($k, $v) => "$k $v", array_keys($counts), $counts)).($dry ? ' (проба)' : ''));

        return self::SUCCESS;
    }
}
