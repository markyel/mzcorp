<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Позиция, исключённая из «Работы с ценами»: работать с её ценой не нужно. Держится, пока не вернут руками;
 * catalog_price — цена каталога на момент исключения (изменилась — повод пересмотреть).
 */
class PriceWorkExclusion extends Model
{
    protected $fillable = ['catalog_item_id', 'comment', 'catalog_price', 'excluded_by_user_id'];

    protected $casts = ['catalog_price' => 'decimal:2'];

    public function catalogItem(): BelongsTo
    {
        return $this->belongsTo(CatalogItem::class);
    }

    public function excludedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'excluded_by_user_id');
    }
}
