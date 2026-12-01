<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Картина заявки — см. App\Services\Request\Picture\RequestPictureService.
 *
 * @property array $picture
 * @property string $text
 */
class RequestPicture extends Model
{
    protected $fillable = [
        'request_id',
        'version',
        'picture',
        'text',
        'fingerprint',
        'built_at',
        'changed_at',
        'next_step',
        'next_step_key',
        'next_step_priority',
        'next_step_at',
        'story',
        'story_fingerprint',
        'story_at',
    ];

    protected function casts(): array
    {
        return [
            'picture' => 'array',
            'version' => 'integer',
            'built_at' => 'datetime',
            'changed_at' => 'datetime',
            'next_step' => 'array',
            'next_step_priority' => 'integer',
            'next_step_at' => 'datetime',
            'story_at' => 'datetime',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(Request::class);
    }
}
