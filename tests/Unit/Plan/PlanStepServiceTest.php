<?php

namespace Tests\Unit\Plan;

use App\Services\Plan\PlanBoard;
use App\Services\Plan\PlanStepService;
use App\Services\Request\Picture\RequestNextStepRules;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PlanStepServiceTest extends TestCase
{
    private function rule(string $verb, ?string $key = 'quote', ?string $since = '2026-11-25 10:00'): array
    {
        return ['verb' => $verb, 'owed' => $key ? ['key' => $key, 'since' => $since] : null, 'family' => [$verb], 'why' => ''];
    }

    public function test_step_key_changes_with_the_verb_the_debt_and_its_start(): void
    {
        $a = PlanStepService::key($this->rule('Подготовить КП'));

        $this->assertSame($a, PlanStepService::key($this->rule('Подготовить КП')));
        $this->assertNotSame($a, PlanStepService::key($this->rule('Запросить цену у поставщиков')));
        $this->assertNotSame($a, PlanStepService::key($this->rule('Подготовить КП', 'quote', '2026-11-27 10:00')));
        $this->assertSame('Ничего не делать|-|', PlanStepService::key($this->rule('Ничего не делать', null)));
    }

    public function test_priority_puts_our_debts_first_and_older_higher_and_waiting_last(): void
    {
        $now = Carbon::parse('2026-11-30 10:00');

        $reply = PlanStepService::priority($this->rule('Ответить клиенту', 'ai:q:1', '2026-11-29 10:00'), $now);
        $quoteOld = PlanStepService::priority($this->rule('Подготовить КП', 'quote', '2026-11-20 10:00'), $now);
        $quoteNew = PlanStepService::priority($this->rule('Подготовить КП', 'quote', '2026-11-29 10:00'), $now);
        $wait = PlanStepService::priority($this->rule('Ждать клиента', 'decision:1', '2026-11-01 10:00'), $now);

        $this->assertGreaterThan($quoteOld, $reply);
        $this->assertGreaterThan($quoteNew, $quoteOld);
        $this->assertGreaterThan($wait, $quoteNew);
    }

    public function test_within_an_action_fresher_hours_bigger_deals_and_due_payments_rank_higher(): void
    {
        $now = Carbon::parse('2026-12-01 18:00');
        $p = fn (string $verb, string $key, string $since, array $extra = []) => ['verb' => $verb, 'owed' => array_merge(['key' => $key, 'since' => $since], $extra)];
        $deal = fn (float $total) => ['documents' => [['type' => 'КП', 'at' => '2026-12-01 10:00', 'total' => $total]]];

        // Часы различаются: ждёт 8 ч выше, чем 1 ч.
        $this->assertGreaterThan(PlanStepService::priority($p('Ответить клиенту', 'ai:q:1', '2026-12-01 17:00'), $now),
            PlanStepService::priority($p('Ответить клиенту', 'ai:q:1', '2026-12-01 10:00'), $now));
        // Сумма: КП на 1 млн выше КП на 20 тыс. при равном ожидании.
        $this->assertGreaterThan(PlanStepService::priority($p('Напомнить клиенту о КП', 'decision:1', '2026-11-27 10:00'), $now, $deal(20000)),
            PlanStepService::priority($p('Напомнить клиенту о КП', 'decision:1', '2026-11-27 10:00'), $now, $deal(1000000)));
        // Но действие важнее размера: ответ по мелкой заявке выше КП по крупной.
        $this->assertGreaterThan(PlanStepService::priority($p('Подготовить КП', 'quote', '2026-11-01 10:00'), $now, $deal(5000000)),
            PlanStepService::priority($p('Ответить клиенту', 'ai:q:1', '2026-12-01 17:59'), $now, $deal(1000)));
        // Срок оплаты: просрочено выше, чем через неделю.
        $this->assertGreaterThan(PlanStepService::priority($p('Напомнить об оплате', 'payment:1', '2026-11-25 10:00', ['due' => '2026-12-08 23:59']), $now),
            PlanStepService::priority($p('Напомнить об оплате', 'payment:1', '2026-11-25 10:00', ['due' => '2026-11-30 23:59']), $now));
        // Всё внутри веса.
        $this->assertLessThan(7600, PlanStepService::priority($p('Подготовить КП', 'quote', '2026-01-01 10:00'), $now, $deal(1.0e9)));
    }

    public function test_every_step_verb_has_a_weight_and_every_action_verb_a_button(): void
    {
        $verbs = ['Сверить оплату', 'Проверить позиции и подбор', 'Выбрать поставщика и актуализировать цену', 'Дозапросить поставщиков', 'Закрыть заявку', 'Закрыть: не можем предложить', 'Подготовить отгрузку', 'Переслать поставщику ответ клиента', 'Спросить клиента (вопрос поставщика)',
            'Предложить замену', 'Выставить счёт', 'Решить: дубли позиций', 'Подготовить КП', 'Запросить данные у клиента', 'Запросить цену у поставщиков',
            'Ответить поставщику', 'Напомнить об оплате', 'Напомнить клиенту о КП', 'Напомнить про уточнение', 'Напомнить поставщику', ...RequestNextStepRules::REPLY_FAMILY];
        foreach ($verbs as $v) {
            $this->assertArrayHasKey($v, PlanStepService::WEIGHT, $v);
            $this->assertArrayHasKey($v, PlanBoard::ACTIONS, $v);
        }
        foreach (RequestNextStepRules::IDLE as $v) {
            $this->assertArrayHasKey($v, PlanStepService::WEIGHT, $v);
        }
    }
}
