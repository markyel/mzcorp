<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Пошаговый разбор переписки заявки — см. App\Services\Request\Dialog\RequestDialogService.
 *
 * @property array|null $state
 * @property array|null $letter_keys
 */
class RequestDialog extends Model
{
    protected $fillable = [
        'request_id',
        'version',
        'state',
        'letter_keys',
        'letters_done',
        'last_error',
        'failed_at',
        'advanced_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'state' => 'array',
            'letter_keys' => 'array',
            'letters_done' => 'integer',
            'failed_at' => 'datetime',
            'advanced_at' => 'datetime',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(Request::class);
    }
}
