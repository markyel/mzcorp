<?php

namespace App\Services\Supplier;

use App\Models\RequestItem;
use App\Support\EnglishText;

/**
 * Английское название позиции без карточки каталога (request_items.name_en) — оно уходит иностранному поставщику.
 * Готовится, когда менеджер правит название во вкладке «Позиции», и правится там же; форма запроса и QuoteParts берут
 * готовое, а не переводят заново. Относится к одному русскому названию (name_en_source): переименовали позицию —
 * перевод больше не действует (MZ2026-04803: письмо ушло со старым английским).
 */
class RequestItemEnglishName
{
    public function __construct(private readonly SupplierItemTranslator $translator) {}

    /**
     * Перевести название позиции и запомнить. null — не получилось (или нечего переводить).
     *
     * @param  bool  $force  «Перевести заново»: заменить и вписанное вручную. Не получилось — вписанное остаётся
     */
    public function prepare(RequestItem $item, bool $force = false): ?string
    {
        $source = trim((string) $item->parsed_name);
        if ($source === '') {
            return null;
        }
        // Название уже латиницей (код модели, английский текст клиента) — переводить нечего.
        $en = EnglishText::isEnglish($source) ? EnglishText::fold($source) : ($this->translator->translate([(int) $item->id => $source])[$item->id] ?? null);
        if ($en === null) {
            return null;
        }
        $this->remember([(int) $item->id => ['source' => $source, 'en' => $en]], $force);

        return $en;
    }

    /**
     * Запомнить готовые переводы. Перевод идёт секунды: название за это время сменили или менеджер вписал своё — не трогаем.
     *
     * @param  array<int, array{source: string, en: string}>  $names  request_item_id => русское название и перевод
     * @param  bool  $force  заменить и вписанное вручную
     */
    public function remember(array $names, bool $force = false): void
    {
        foreach ($names as $id => $n) {
            RequestItem::query()->whereKey($id)->whereNull('catalog_item_id')->whereRaw('trim(parsed_name) = ?', [$n['source']])
                ->when(! $force, fn ($w) => $w->where(fn ($q) => $q->where('name_en_manual', false)->orWhereNull('name_en_manual')->orWhereNull('name_en_source')->orWhereColumn('name_en_source', '!=', 'parsed_name')))
                ->toBase()->update(['name_en' => $n['en'], 'name_en_source' => $n['source'], 'name_en_manual' => false]);
        }
    }
}
