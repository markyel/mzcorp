<?php

namespace App\Enums;

/** Оценка в анкете клиента: семь ступеней бланка, от лучшей к худшей. */
enum SurveyGrade: int
{
    case Excellent = 7;
    case Good = 6;
    case RatherGood = 5;
    case RatherBad = 4;
    case Bad = 3;
    case VeryBad = 2;
    case Unacceptable = 1;

    public function label(): string
    {
        return match ($this) {
            self::Excellent => 'Отлично',
            self::Good => 'Хорошо',
            self::RatherGood => 'Скорее хорошо',
            self::RatherBad => 'Скорее плохо',
            self::Bad => 'Плохо',
            self::VeryBad => 'Очень плохо',
            self::Unacceptable => 'Неприемлемо',
        };
    }

    public function isLow(): bool
    {
        return $this->value <= self::RatherBad->value;
    }

    public function chipClass(): string
    {
        return match (true) {
            $this->value >= self::Good->value => 'chip-ok',
            $this === self::RatherGood => 'chip-neutral',
            $this === self::RatherBad => 'chip-warn',
            default => 'chip-danger',
        };
    }
}
