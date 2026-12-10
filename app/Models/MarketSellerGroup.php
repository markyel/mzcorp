<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Компания под несколькими сайтами (сайты-близнецы) в ценах рынка IQOT — см. App\Services\Iqot\SellerTwins.
 */
class MarketSellerGroup extends Model
{
    protected $fillable = ['name', 'note', 'created_by_user_id'];

    public function domains(): HasMany
    {
        return $this->hasMany(MarketSellerDomain::class)->orderBy('domain');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
