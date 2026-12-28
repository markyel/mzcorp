<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Зритель ролика за день: visitor — случайный номер из браузера, персональных данных нет. */
class CalendarVideoView extends Model
{
    protected $fillable = ['calendar_video_id', 'day', 'visitor', 'of_clip', 'plays', 'finished_at'];

    protected $casts = ['of_clip' => 'boolean', 'plays' => 'integer', 'finished_at' => 'datetime'];
}
