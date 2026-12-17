<?php

namespace Tests\Unit\Request;

use App\Enums\StepOutcome;
use App\Enums\StepVerb;
use App\Models\RequestSignal;
use App\Services\Request\Picture\StepOutcomeService;
use Tests\TestCase;

/** Чем кончился совет: сделал рекомендованное, другое, ничего, шаг снят событием (план v4, этап 2.2). */
class StepOutcomeTest extends TestCase
{
    private function e(string $at, string $by, string $type): array
    {
        return ['at' => '2026-12-17 '.$at, 'by' => $by, 'type' => $type, 'text' => ''];
    }

    private function outcome(StepVerb $verb, array $events, bool $superseded = true, bool $overdue = false): array
    {
        [$o, $e] = StepOutcomeService::decide($verb, $events, $superseded, $overdue);

        return [$o, $e['type'] ?? null];
    }

    public function test_the_recommended_action_anywhere_in_the_window_is_done(): void
    {
        $this->assertSame([StepOutcome::Done, 'kp'], $this->outcome(StepVerb::Quote, [$this->e('10:00', 'manager', 'items'), $this->e('11:00', 'manager', 'kp')]));
        $this->assertSame([StepOutcome::Done, 'rfq'], $this->outcome(StepVerb::AskMore, [$this->e('10:00', 'client', 'client'), $this->e('11:00', 'manager', 'rfq')]));
    }

    public function test_another_action_is_other_and_silence_is_nothing(): void
    {
        $this->assertSame([StepOutcome::Other, 'kp'], $this->outcome(StepVerb::AskPrice, [$this->e('10:00', 'manager', 'kp')]));
        $this->assertSame([StepOutcome::Nothing, null], $this->outcome(StepVerb::Reply, [], superseded: false, overdue: true));
        $this->assertSame([StepOutcome::Nothing, 'client'], $this->outcome(StepVerb::Reply, [$this->e('15:00', 'client', 'client')], overdue: true));
    }

    public function test_an_event_that_came_before_the_manager_drops_the_step(): void
    {
        $this->assertSame([StepOutcome::Dropped, 'supplier'], $this->outcome(StepVerb::AskMore, [$this->e('10:00', 'supplier', 'supplier')]));
        // Поставщик успел раньше, менеджер потом занялся другим — это уже по новому шагу.
        $this->assertSame([StepOutcome::Dropped, 'supplier'], $this->outcome(StepVerb::AskMore, [$this->e('10:00', 'supplier', 'supplier'), $this->e('11:00', 'manager', 'choose')]));
    }

    public function test_waiting_is_right_when_the_other_side_moves_first(): void
    {
        $this->assertSame([StepOutcome::Done, 'client'], $this->outcome(StepVerb::WaitClient, [$this->e('09:00', 'manager', 'remind'), $this->e('10:00', 'client', 'client'), $this->e('11:00', 'manager', 'letter')]));
        $this->assertSame([StepOutcome::Other, 'letter'], $this->outcome(StepVerb::WaitClient, [$this->e('09:00', 'manager', 'letter'), $this->e('10:00', 'client', 'client')]));
        $this->assertSame([StepOutcome::Done, 'auto_close'], $this->outcome(StepVerb::WaitClient, [$this->e('09:00', 'system', 'auto_close')]));
        // Цена поставщика — не ход клиента.
        $this->assertSame([StepOutcome::Dropped, 'supplier'], $this->outcome(StepVerb::WaitClient, [$this->e('09:00', 'supplier', 'supplier')]));
        $this->assertSame([StepOutcome::Dropped, null], $this->outcome(StepVerb::WaitSupplier, [$this->e('09:00', 'manager', 'letter')]));
    }

    public function test_letters_and_signals_become_actions_of_the_right_side(): void
    {
        $l = fn (string $who, string $text, ?string $doc = null) => StepOutcomeService::letterEvent(['at' => '2026-12-17 10:00', 'who' => $who, 'snippet' => $text], $doc);
        $this->assertSame('kp', $l('we_client', 'Направляем предложение', 'outbound_quotation_full')['type']);
        $this->assertSame('invoice', $l('we_client', 'Счёт во вложении', 'outbound_invoice')['type']);
        $this->assertSame('remind', $l('we_client', 'Подскажите, актуальна ли заявка?')['type']);
        $this->assertSame('letter', $l('we_client', 'Пришлите фото шильдика')['type']);
        $this->assertNull($l('we_client', 'Готово КП [notify]'));
        $this->assertNull($l('auto', 'Ваш запрос принят'));

        $s = fn (string $kind, bool $user, array $p = []) => StepOutcomeService::signalEvent($kind, '2026-12-17 10:00:05', $user, $p);
        $this->assertNull($s(RequestSignal::ITEM_MATCHED, false)); // подобрала система
        $this->assertSame('match', $s(RequestSignal::ITEM_MATCHED, true, ['name' => 'Ролик'])['type']);
        $this->assertSame(['manager', 'close'], array_values(array_intersect_key($s(RequestSignal::STATUS, true, ['to' => 'closed_lost']), ['by' => 1, 'type' => 1])));
        $this->assertSame(['system', 'auto_close'], array_values(array_intersect_key($s(RequestSignal::STATUS, false, ['to' => 'closed_lost']), ['by' => 1, 'type' => 1])));
        $this->assertNull($s(RequestSignal::ONEC_NUMBER, true, ['event' => 'onec_number_cleared']));
    }
}
