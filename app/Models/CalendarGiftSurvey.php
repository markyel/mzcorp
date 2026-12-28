<?php

namespace App\Models;

use App\Enums\SurveyGrade;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Ответы на анкету клиента (myzipcalendar.ru/anketa). Вопросы и порядок — как в печатном бланке
 * (public/myzipcalendar/anketa.pdf): меняются там и здесь вместе.
 */
class CalendarGiftSurvey extends Model
{
    /** Вопросы с оценкой: поле => [название — для раздела сотрудников, вопрос — для анкеты на сайте]. Комментарий — в поле «<поле>_comment». */
    public const RATINGS = [
        'price' => ['Цена', 'Как Вы относитесь к ценам компании Мой Лифт?'],
        'supply' => ['Стабильность поставок', 'Как Вы оцениваете своевременность и правильность выполнения поставок?'],
        'speed' => ['Скорость реагирования', 'Как Вы оцениваете быстроту предоставления коммерческого предложения и счёта?'],
        'overall' => ['«Мой Лифт» в общем', 'Как Вы оцениваете «Мой Лифт» в общем: качество, стабильность поставок, быстрота реагирования, уровень сервиса?'],
    ];

    /** Вопросы со свободным ответом. */
    public const TEXTS = [
        'improve' => ['Замечания', 'Что, на Ваш взгляд, стоило бы улучшить?'],
        'strengths' => ['Сильные стороны', 'Что Вы цените в работе с компанией Мой Лифт?'],
        'other' => ['Другие замечания и предложения', null],
    ];

    protected $fillable = [
        'campaign', 'recipient_id', 'price', 'price_comment', 'supply', 'supply_comment', 'speed', 'speed_comment',
        'overall', 'overall_comment', 'improve', 'strengths', 'other',
    ];

    protected $casts = [
        'price' => SurveyGrade::class,
        'supply' => SurveyGrade::class,
        'speed' => SurveyGrade::class,
        'overall' => SurveyGrade::class,
    ];

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(CalendarGiftRecipient::class, 'recipient_id');
    }

    /** Скан, с которого прочитана анкета; заполнена на сайте — нет. */
    public function scan(): HasOne
    {
        return $this->hasOne(CalendarGiftSurveyScan::class, 'survey_id');
    }

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('campaign', (string) config('services.calendar_gift.campaign'));
    }

    /** Написанное словами: название вопроса => текст. @return array<string, string> */
    public function comments(): array
    {
        $out = [];
        foreach (self::RATINGS as $key => [$title]) {
            $out[$title] = (string) $this->{$key.'_comment'};
        }
        foreach (self::TEXTS as $key => [$title]) {
            $out[$title] = (string) $this->{$key};
        }

        return array_filter($out, fn (string $text) => $text !== '');
    }
}
