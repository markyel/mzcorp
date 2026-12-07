<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Вариант позиции на выбор клиенту (2, 3…; вариант 1 — сама позиция). Цена — из каталога (catalog_item_id); без
 * привязки — только название, бренд и артикул. Поставщикам не уходит, позицией заявки не считается.
 */
class RequestItemVariant extends Model
{
    protected $fillable = [
        'request_item_id',
        'position',
        'catalog_item_id',
        'name',
        'brand',
        'article',
        'note',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
        ];
    }

    public function requestItem(): BelongsTo
    {
        return $this->belongsTo(RequestItem::class);
    }

    public function catalogItem(): BelongsTo
    {
        return $this->belongsTo(CatalogItem::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** Сумма по количеству позиции (метраж — как у неё, RequestItem::effectiveQty). */
    public function total(RequestItem $item): ?float
    {
        $price = $this->catalogItem?->price;
        $qty = $item->effectiveQty();

        return $price === null || $qty <= 0 ? null : (float) $price * $qty;
    }
}
