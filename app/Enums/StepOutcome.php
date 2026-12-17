<?php

namespace App\Enums;

/** Что стало с советом системы: менеджер последовал, сделал другое, ничего не сделал или шаг сняло событие. */
enum StepOutcome: string
{
    case Done = 'done';
    case Other = 'other';
    case Nothing = 'nothing';
    case Dropped = 'dropped';

    public function label(): string
    {
        return match ($this) {
            self::Done => 'сделал рекомендованное',
            self::Other => 'сделал другое',
            self::Nothing => 'ничего за срок',
            self::Dropped => 'шаг снят событием',
        };
    }
}
