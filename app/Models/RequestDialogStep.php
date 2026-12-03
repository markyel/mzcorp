<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Шаг пошагового разбора переписки — одно письмо: суть, ответ модели, правки кода, кто кому должен после письма.
 */
class RequestDialogStep extends Model
{
    protected $fillable = [
        'request_id',
        'letter_key',
        'letter_no',
        'who',
        'sent_at',
        'essence',
        'answer',
        'events',
        'changes',
        'owed_after',
    ];

    protected function casts(): array
    {
        return [
            'letter_no' => 'integer',
            'sent_at' => 'datetime',
            'essence' => 'array',
            'answer' => 'array',
            'events' => 'array',
            'changes' => 'array',
            'owed_after' => 'array',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(Request::class);
    }
}
