<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Снимок «чей ход» по тени и по боевой картине и то, что случилось на самом деле (ShadowRealityCheck). */
class RequestShadowCheck extends Model
{
    protected $fillable = [
        'request_id', 'taken_at', 'shadow_turn', 'live_turn', 'shadow_supplier', 'live_supplier', 'shadow_owed', 'live_owed',
        'real_turn', 'real_supplier', 'real_event', 'resolved_at',
        'real_we', 'real_client', 'real_we_event', 'real_client_event',
    ];

    protected $casts = [
        'taken_at' => 'datetime', 'resolved_at' => 'datetime', 'shadow_supplier' => 'boolean', 'live_supplier' => 'boolean',
        'real_supplier' => 'boolean', 'shadow_owed' => 'array', 'live_owed' => 'array', 'real_event' => 'array',
        'real_we' => 'boolean', 'real_client' => 'boolean', 'real_we_event' => 'array', 'real_client_event' => 'array',
    ];

    public function request(): BelongsTo
    {
        return $this->belongsTo(Request::class);
    }
}
