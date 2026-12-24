<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Точность автоподбора за неделю по одному виду запроса (MatchQualityService). */
class CatalogMatchQualityWeek extends Model
{
    protected $fillable = ['week_start', 'kind', 'matched', 'other', 'missed', 'suggested', 'suggested_right'];

    protected function casts(): array
    {
        return ['week_start' => 'date:Y-m-d', 'matched' => 'integer', 'other' => 'integer', 'missed' => 'integer', 'suggested' => 'integer', 'suggested_right' => 'integer'];
    }

    public function quoted(): int
    {
        return $this->matched + $this->other + $this->missed + $this->suggested;
    }
}
