<?php

namespace App\Services\Request;

use App\Enums\DetectorType;
use App\Models\OutboundQuote;
use App\Models\Request;
use App\Models\RequestItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Засев позиций заявки из НАШЕГО ЖЕ КП (outbound_quotation_full), когда клиент
 * присылает это КП обратно с просьбой обновить/дослать.
 *
 * Кейс M-2026-12063: клиент переслал наше «Предложение МЗ-344330» («обновите КП»).
 * Наш КП-PDF корректно НЕ разбирается в позиции (isOwnOutboundDocument), инлайн-
 * спеки из цитаты тоже больше не разбираются (см. RequestItemParsingService), но
 * тогда у заявки не остаётся каталожных позиций. При этом сам КП уже распарсен в
 * outbound_quote_items со сматченным каталогом (M-коды). Берём их как источник
 * истины по позициям.
 *
 * Гард: сеем ТОЛЬКО если у заявки нет ни одной активной каталожно-сматченной
 * позиции. У нормальной заявки (КП сделан ИЗ неё) такие позиции есть → выходим,
 * ничего не трогаем. Идемпотентно.
 */
class OwnQuoteRequestItemSeeder
{
    public const SOURCE = 'own_quote_seed';

    /**
     * Наш документ, который клиент прислал или назвал в письме («Обновите КП» с «Предложение МЗ-371022…pdf»,
     * «актуален ли счёт» со «Счет МЗ-10706…», MZ2026-01507, 02897, 02641): ищем по номеру в любой заявке, КП или счёт.
     */
    private function citedDocument(?int $messageId): ?OutboundQuote
    {
        $m = $messageId ? \App\Models\EmailMessage::query()->find($messageId) : null;
        if ($m === null) {
            return null;
        }
        $text = implode("\n", array_merge(
            $m->attachments()->pluck('filename')->all(),
            [(string) $m->subject, mb_substr((string) $m->body_plain, 0, 20000)],
        ));
        if (! preg_match_all('/(?:МЗ|MZ)-(\d{4,6})|(?:КП|предложени\p{L}*|сч[её]т\p{L}*)\s*(?:№|N)?\s*(\d{5,6})(?!\d)/iu', $text, $mm, PREG_SET_ORDER)) {
            return null;
        }
        $numbers = array_values(array_unique(array_filter(array_map(fn ($x) => $x[1] !== '' ? $x[1] : ($x[2] ?? ''), $mm))));

        return $numbers === [] ? null : OutboundQuote::query()
            ->whereIn('document_number', $numbers)
            ->whereIn('document_type', [DetectorType::OutboundQuotationFull->value, DetectorType::OutboundInvoice->value])
            ->whereIn('status', [OutboundQuote::STATUS_MATCHED, OutboundQuote::STATUS_PARSED])
            ->latest('id')
            ->first();
    }

    /** Коды из строки: артикулы (через запятую / пробел) и наши M#####, без знаков, заглавными; только с цифрой, от 4 знаков. */
    public static function codes(string $text): array
    {
        $out = [];
        foreach (preg_split('/[,;\s\/]+/u', str_replace('М', 'M', $text)) ?: [] as $t) {
            $t = preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtoupper($t));
            if (mb_strlen($t) >= 4 && preg_match('/\d/', $t)) {
                $out[] = $t;
            }
        }

        return array_values(array_unique($out));
    }

    /** У позиций из этого письма есть артикул, которого нет в документе (ни в его строках, ни в подобранных карточках). */
    private static function asksBeyondQuote(Request $request, OutboundQuote $quote, int $sourceMessageId): bool
    {
        $own = $request->items()->where('is_active', true)->where('source_email_message_id', $sourceMessageId)
            ->where(fn ($q) => $q->whereNull('data_source')->orWhere('data_source', '!=', self::SOURCE))
            ->get(['parsed_article', 'parsed_name']);
        if ($own->isEmpty()) {
            return false;
        }
        $known = [];
        foreach ($quote->items()->with('catalogItem:id,sku')->get(['id', 'raw_article', 'raw_name', 'matched_catalog_item_id']) as $qi) {
            $known = array_merge($known, self::codes((string) $qi->raw_article.' '.$qi->raw_name), $qi->catalogItem?->sku ? self::codes($qi->catalogItem->sku) : []);
        }
        foreach ($own as $it) {
            $codes = self::codes((string) $it->parsed_article);
            if ($codes !== [] && array_intersect($codes, $known) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  ?int  $sourceMessageId  письмо-источник КП: несматченный авто-шум
     *                                 ИЗ ЭТОГО ЖЕ письма (позиции из процитированного
     *                                 КП-треда) деактивируется; позиции из других
     *                                 писем и ручные — не трогаются.
     * @return int  сколько позиций засеяно
     */
    public function seedForRequest(Request $request, ?int $sourceMessageId = null): int
    {
        // Наше исходящее КП по заявке с распарсенными позициями (последнее).
        $quote = OutboundQuote::query()
            ->where('request_id', $request->id)
            ->where('document_type', DetectorType::OutboundQuotationFull->value)
            ->whereIn('status', [OutboundQuote::STATUS_MATCHED, OutboundQuote::STATUS_PARSED])
            ->latest('id')
            ->first()
            ?? $this->citedDocument($sourceMessageId);
        if (! $quote) {
            return 0;
        }

        $matched = $quote->items()
            ->whereNotNull('matched_catalog_item_id')
            ->where('is_analog', false)
            ->orderBy('position')
            ->get();
        if ($matched->isEmpty()) {
            return 0;
        }

        // Гард: у заявки уже есть каталожно-сматченная активная позиция → нормальная
        // заявка, КП сделан из неё. Не вмешиваемся.
        $hasMatched = $request->items()
            ->where('is_active', true)
            ->whereNotNull('catalog_item_id')
            ->exists();
        if ($hasMatched) {
            return 0;
        }

        // Гард 2: у заявки уже есть позиции клиента из ДРУГИХ писем (или ручные).
        // Строка КП, не сматченная с ними, — это задача матчинга (Step 3.5 /
        // LLM в OutboundQuoteItemMatcher + enricher), а не повод завести дубль
        // запрошенного. Кейс M-2026-18523, за 30 дней — 469 заявок с дублями.
        $hasClientItems = $request->items()
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('source_email_message_id')
                ->orWhere('source_email_message_id', '!=', (int) $sourceMessageId)
                ->orWhere('data_source', 'manual'))
            ->exists();
        if ($hasClientItems) {
            Log::info('OwnQuoteRequestItemSeeder: skipped — request already has client items', [
                'request_id' => $request->id,
                'source_message_id' => $sourceMessageId,
            ]);

            return 0;
        }

        // Гард 3: клиент в своём письме просит то, чего в этом КП нет (его артикул не встречается в КП) — это новый
        // запрос, а наш документ лишь в цитате старой переписки. MZ2026-03643 (30.11.2026): «платы LCECPU375,
        // KM773390G03 — 2 шт» + КП №370534 в цитате → 23 позиции старого заказа, а сама плата выключена как «шум».
        if ($sourceMessageId !== null && self::asksBeyondQuote($request, $quote, $sourceMessageId)) {
            Log::info('OwnQuoteRequestItemSeeder: skipped — the letter asks for items that are not in the cited document', [
                'request_id' => $request->id,
                'source_message_id' => $sourceMessageId,
                'document_number' => $quote->document_number,
            ]);

            return 0;
        }

        return DB::transaction(function () use ($request, $matched, $sourceMessageId) {
            // Деактивировать несматченный авто-шум ИЗ письма-источника КП (позиции
            // из процитированного треда — как «КВШ» из тела/спеков). Ручные и позиции
            // из других писем сохраняем.
            if ($sourceMessageId !== null) {
                $request->items()
                    ->where('is_active', true)
                    ->whereNull('catalog_item_id')
                    ->where('source_email_message_id', $sourceMessageId)
                    ->where(fn ($q) => $q->whereNull('data_source')->orWhere('data_source', '!=', 'manual'))
                    ->update(['is_active' => false]);
            }

            $pos = (int) ($request->items()->max('position') ?? 0);
            $seeded = 0;
            foreach ($matched as $qi) {
                // Не дублируем уже присутствующую каталожную позицию.
                $exists = $request->items()
                    ->where('is_active', true)
                    ->where('catalog_item_id', $qi->matched_catalog_item_id)
                    ->exists();
                if ($exists) {
                    continue;
                }
                $pos++;
                RequestItem::create([
                    'request_id' => $request->id,
                    'position' => $pos,
                    'parsed_name' => mb_substr(trim((string) $qi->raw_name), 0, 250) ?: null,
                    'parsed_article' => $qi->raw_article,
                    'parsed_brand' => $qi->raw_brand,
                    'parsed_qty' => $qi->quantity !== null ? (float) $qi->quantity : 1,
                    'parsed_unit' => $qi->unit_measure ?: 'шт',
                    'catalog_item_id' => $qi->matched_catalog_item_id,
                    'data_source' => self::SOURCE,
                    'is_active' => true,
                    'source_email_message_id' => $sourceMessageId,
                    'quality_assessment_payload' => [
                        'catalog_match' => [
                            'method' => 'own_quote_seed',
                            'matched_at' => now()->toIso8601String(),
                            'catalog_item_id' => $qi->matched_catalog_item_id,
                            'source_outbound_quote_id' => $qi->outbound_quote_id,
                        ],
                    ],
                ]);
                $seeded++;
            }

            if ($seeded > 0) {
                Log::info('OwnQuoteRequestItemSeeder: seeded request items from own КП', [
                    'request_id' => $request->id,
                    'seeded' => $seeded,
                    'source_message_id' => $sourceMessageId,
                ]);
            }

            return $seeded;
        });
    }
}
