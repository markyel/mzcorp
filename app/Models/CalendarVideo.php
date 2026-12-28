<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Страница ролика по QR-коду календаря: myzipcalendar.ru/v/<code>/ (файлы — только на сервере). */
class CalendarVideo extends Model
{
    protected $fillable = ['campaign', 'code', 'month', 'has_clip'];

    protected $casts = ['month' => 'integer', 'has_clip' => 'boolean'];

    public function views(): HasMany
    {
        return $this->hasMany(CalendarVideoView::class);
    }

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('campaign', (string) config('services.calendar_gift.campaign'));
    }

    public function title(): string
    {
        return $this->month === null ? 'Обложка' : mb_convert_case(CarbonImmutable::create(2027, $this->month)->locale('ru')->isoFormat('MMMM'), MB_CASE_TITLE);
    }

    public function url(): string
    {
        return rtrim((string) config('services.calendar_gift.site_url'), '/').'/v/'.$this->code.'/';
    }
}
