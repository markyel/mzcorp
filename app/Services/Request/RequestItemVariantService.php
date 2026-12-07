<?php

namespace App\Services\Request;

use App\Enums\DetectorType;
use App\Models\CatalogItem;
use App\Models\OutboundQuote;
use App\Models\OutboundQuoteItem;
use App\Models\RequestItem;
use App\Models\RequestItemVariant;
use App\Models\User;
use App\Services\Catalog\RequestItemEditor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Варианты позиции на выбор клиенту (07.12.2026): запросили поручень — предлагаем три бренда, клиент берёт один.
 * Вариант 1 — сама позиция, остальные — request_item_variants. Цена — из каталога, поставщикам варианты не уходят.
 *
 * Выбор клиента: менеджер отмечает сам («Клиент выбрал») или его ставит наш счёт — в счёте ровно один из вариантов.
 * Ручной выбор счёт не перебивает.
 */
class RequestItemVariantService
{
    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_INVOICE = 'invoice';

    /** Артикул короче — не опознаёт (совпадёт с чем угодно). */
    private const MIN_ARTICLE_LENGTH = 3;

    public function add(RequestItem $item, User $author, ?CatalogItem $catalog, string $name = '', string $brand = '', string $article = '', string $note = ''): RequestItemVariant
    {
        $this->ensureCanEdit($item, $author);
        $name = trim($name) !== '' ? trim($name) : (string) $catalog?->name;
        if ($name === '') {
            throw new \InvalidArgumentException('У варианта нет названия.');
        }

        $variant = DB::transaction(function () use ($item, $author, $catalog, $name, $brand, $article, $note) {
            $position = max(1, (int) $item->variants()->lockForUpdate()->max('position')) + 1;
            $variant = RequestItemVariant::create([
                'request_item_id' => $item->id,
                'position' => $position,
                'catalog_item_id' => $catalog?->id,
                'name' => mb_substr($name, 0, 500),
                'brand' => self::orNull(trim($brand) !== '' ? $brand : (string) $catalog?->brand, 120),
                'article' => self::orNull(trim($article) !== '' ? $article : (string) ($catalog?->brand_article ?: $catalog?->sku), 120),
                'note' => self::orNull($note, 1000),
                'created_by_user_id' => $author->id,
            ]);
            $this->audit($item, ['action' => 'variant_add', 'variant' => $position, 'catalog_item_id' => $catalog?->id, 'name' => $variant->name], $author);
            $item->save();

            return $variant;
        });
        Log::info('RequestItemVariantService: variant added', ['request_item_id' => $item->id, 'variant_id' => $variant->id, 'by' => $author->id]);

        return $variant;
    }

    /** Удалить вариант; был выбран — выбор снимается. Номера оставшихся сдвигаются (2, 3…). */
    public function remove(RequestItemVariant $variant, User $author): void
    {
        $item = $variant->requestItem;
        $this->ensureCanEdit($item, $author);

        DB::transaction(function () use ($variant, $item, $author) {
            if ($item->variant_chosen_id === $variant->id) {
                $this->forgetChoice($item);
            }
            $variant->delete();
            foreach ($item->variants()->get() as $i => $rest) {
                if ($rest->position !== $i + 2) {
                    $rest->update(['position' => $i + 2]);
                }
            }
            $this->audit($item, ['action' => 'variant_remove', 'variant' => $variant->position, 'name' => $variant->name], $author);
            $item->save();
        });
        $item->unsetRelation('variants');
    }

    /** «Убрать субварианты»: все варианты позиции и выбор клиента. @return int сколько вариантов удалено */
    public function removeAll(RequestItem $item, User $author): int
    {
        $this->ensureCanEdit($item, $author);
        $removed = DB::transaction(function () use ($item, $author) {
            $count = $item->variants()->count();
            if ($count === 0) {
                return 0;
            }
            $this->forgetChoice($item);
            $item->variants()->delete();
            $this->audit($item, ['action' => 'variant_remove_all', 'count' => $count], $author);
            $item->save();

            return $count;
        });
        $item->unsetRelation('variants');

        return $removed;
    }

    /** «Клиент выбрал»: $variant null — вариант 1 (сама позиция). */
    public function choose(RequestItem $item, ?RequestItemVariant $variant, User $author): void
    {
        $this->ensureCanEdit($item, $author);
        if ($variant !== null && $variant->request_item_id !== $item->id) {
            throw new \InvalidArgumentException('Вариант другой позиции.');
        }
        $item->fill([
            'variant_chosen_at' => now(),
            'variant_chosen_id' => $variant?->id,
            'variant_chosen_source' => self::SOURCE_MANUAL,
            'variant_chosen_by_user_id' => $author->id,
            'variant_chosen_outbound_quote_id' => null,
        ]);
        $this->audit($item, ['action' => 'variant_choose', 'variant' => $variant?->position ?? 1], $author);
        $item->save();
    }

    public function clearChoice(RequestItem $item, User $author): void
    {
        $this->ensureCanEdit($item, $author);
        if (! $item->hasVariantChoice()) {
            return;
        }
        $this->forgetChoice($item);
        $this->audit($item, ['action' => 'variant_choice_clear'], $author);
        $item->save();
    }

    /**
     * Наш счёт: по позиции с вариантами в нём ровно один из них — его клиент и выбрал. Строки счёта уже сопоставлены
     * (OutboundQuoteItemMatcher связывает строку варианта с позицией). Ручной выбор не трогаем.
     *
     * @return int сколько позиций получили выбор
     */
    public function applyInvoice(OutboundQuote $quote): int
    {
        if ($quote->document_type !== DetectorType::OutboundInvoice || $quote->request_id === null) {
            return 0;
        }
        $lines = $quote->items()->whereNotNull('matched_request_item_id')->get()->groupBy('matched_request_item_id');
        if ($lines->isEmpty()) {
            return 0;
        }
        $items = RequestItem::query()
            ->whereIn('id', $lines->keys())
            ->where('is_active', true)
            ->whereHas('variants')
            ->with('variants')
            ->get();

        $chosen = 0;
        foreach ($items as $item) {
            if ($item->variant_chosen_source === self::SOURCE_MANUAL) {
                continue;
            }
            $number = self::numberInLines($item, $lines->get($item->id));
            if ($number === null) {
                continue;
            }
            $variant = $number === 1 ? null : $item->variants->firstWhere('position', $number);
            if ($item->hasVariantChoice() && $item->variant_chosen_id === $variant?->id) {
                continue;
            }
            $item->fill([
                'variant_chosen_at' => now(),
                'variant_chosen_id' => $variant?->id,
                'variant_chosen_source' => self::SOURCE_INVOICE,
                'variant_chosen_by_user_id' => null,
                'variant_chosen_outbound_quote_id' => $quote->id,
            ])->save();
            $chosen++;
            Log::info('RequestItemVariantService: variant chosen by invoice', ['request_item_id' => $item->id, 'variant' => $number, 'outbound_quote_id' => $quote->id]);
        }

        return $chosen;
    }

    /**
     * Какой вариант позиции в строках документа: по каталогу строки или артикулу. Ни одного или несколько — null.
     *
     * @param  Collection<int, OutboundQuoteItem>|null  $lines
     */
    public static function numberInLines(RequestItem $item, ?Collection $lines): ?int
    {
        $options = [1 => [$item->catalog_item_id, $item->parsed_article]];
        foreach ($item->variants as $v) {
            $options[$v->position] = [$v->catalog_item_id, $v->article];
        }

        $hit = [];
        foreach ($lines ?? [] as $line) {
            $lineArticle = self::normArticle($line->raw_article);
            foreach ($options as $number => [$catalogId, $article]) {
                $byCatalog = $catalogId !== null && (int) $line->matched_catalog_item_id === (int) $catalogId;
                $article = self::normArticle($article);
                $byArticle = $article !== null && $article === $lineArticle;
                if ($byCatalog || $byArticle) {
                    $hit[$number] = true;
                }
            }
        }

        return count($hit) === 1 ? (int) array_key_first($hit) : null;
    }

    private static function normArticle(?string $article): ?string
    {
        $a = mb_strtoupper((string) preg_replace('/[^\p{L}\p{N}]+/u', '', (string) $article));

        return mb_strlen($a) >= self::MIN_ARTICLE_LENGTH ? $a : null;
    }

    private static function orNull(string $value, int $max): ?string
    {
        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private function forgetChoice(RequestItem $item): void
    {
        $item->fill([
            'variant_chosen_at' => null,
            'variant_chosen_id' => null,
            'variant_chosen_source' => null,
            'variant_chosen_by_user_id' => null,
            'variant_chosen_outbound_quote_id' => null,
        ]);
    }

    private function ensureCanEdit(RequestItem $item, User $author): void
    {
        $request = $item->request;
        if ($request === null || ! $request->isAccessibleBy($author)) {
            abort(403, 'Эта позиция принадлежит заявке другого менеджера.');
        }
    }

    /** Тот же журнал ручных правок, что у RequestItemEditor (quality_assessment_payload.manual_edits). */
    private function audit(RequestItem $item, array $entry, User $author): void
    {
        $payload = is_array($item->quality_assessment_payload) ? $item->quality_assessment_payload : [];
        $edits = is_array($payload['manual_edits'] ?? null) ? $payload['manual_edits'] : [];
        $edits[] = $entry + ['by_user_id' => $author->id, 'by_name' => $author->name, 'at' => now()->toIso8601String()];
        $payload['manual_edits'] = array_slice($edits, -RequestItemEditor::MAX_AUDIT_ENTRIES);
        $item->quality_assessment_payload = $payload;
    }
}
