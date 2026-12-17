<?php

namespace App\Enums;

/** Где ошибка шага: каждый слой исправляется в своём месте (план v4, tools/request-model/implementation-plan.md, §1). */
enum StepLayer: string
{
    /** Факт из базы: статус, документ, оплата, подбор — правка кода, который создаёт данные. */
    case Fact = 'fact';

    /** Чтение письма: что клиент просил, на что ответил — пример в корпус и в уточнения промпта. */
    case Reading = 'reading';

    /** Таблица шагов: факты верны, шаг из них выбран не тот — решение РОПа и директората. */
    case Rule = 'rule';

    public function label(): string
    {
        return match ($this) {
            self::Fact => 'данные',
            self::Reading => 'чтение письма',
            self::Rule => 'правило',
        };
    }
}
