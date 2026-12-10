<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Домен сайта-близнеца: ASCII (punycode для кириллицы), без www. */
class MarketSellerDomain extends Model
{
    protected $fillable = ['market_seller_group_id', 'domain', 'added_by_user_id'];

    public function group(): BelongsTo
    {
        return $this->belongsTo(MarketSellerGroup::class, 'market_seller_group_id');
    }
}
