<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Новое чтение писем заявки (v4): ответы модели на закрытые вопросы, факты на тот момент и шаг по таблице. */
class RequestReading extends Model
{
    protected $fillable = ['request_id', 'letters_hash', 'evaluated_at', 'facts', 'input', 'answers', 'step', 'model', 'prompt_version', 'error'];

    protected function casts(): array
    {
        return ['evaluated_at' => 'datetime', 'facts' => 'array', 'answers' => 'array', 'step' => 'array'];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(Request::class);
    }

    /** Последнее удачное чтение заявки. */
    public static function latestFor(int $requestId): ?self
    {
        return self::query()->where('request_id', $requestId)->whereNotNull('answers')->latest('id')->first();
    }
}
