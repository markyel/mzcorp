<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Подсказка «похоже на один сайт»: у пары доменов совпадают цены по общим позициям мониторинга. */
class MarketSellerTwinHint extends Model
{
    public const PENDING = 'pending';

    public const REJECTED = 'rejected';

    public const MERGED = 'merged';

    protected $fillable = ['domain_a', 'domain_b', 'shared', 'equal', 'status', 'decided_by_user_id', 'decided_at'];

    protected $casts = ['decided_at' => 'datetime'];

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }
}
