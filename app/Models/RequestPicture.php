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
    ];

    protected function casts(): array
    {
        return [
            'picture' => 'array',
            'version' => 'integer',
            'built_at' => 'datetime',
            'changed_at' => 'datetime',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(Request::class);
    }
}
