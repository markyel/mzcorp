<?php

namespace Tests\Unit\Requests;

use App\Enums\RequestStatus as S;
use App\Services\Request\RequestCardActions;
use Tests\TestCase;

/** Шапка заявки: частое — кнопками, остальное — в меню; ни один нужный переход не потерян и не повторён. */
class RequestCardActionsTest extends TestCase
{
    private function all(S $s): array
    {
        return (new RequestCardActions)->buttons($s) + (new RequestCardActions)->menu($s);
    }

    public function test_buttons_and_menu_together_are_what_the_status_allows(): void
    {
        $targets = ['quoted' => S::Quoted, 'paid' => S::Paid, 'won' => S::ClosedWon, 'lost' => S::ClosedLost];
        foreach (S::cases() as $status) {
            $all = $this->all($status);
            foreach ($targets as $key => $target) {
                $this->assertSame(in_array($target, $status->allowedTransitions(), true), isset($all[$key]), "{$status->value}: {$key}");
            }
            $this->assertSame($status->canBePaused(), isset($all['pause']), $status->value);
            $this->assertSame(in_array($status, [S::Assigned, S::InProgress], true), isset($all['ball']), $status->value);
            // Назад в работу ровно одним действием; «Новая» и «Назначена» переходят сами — открытием карточки.
            $back = in_array($status, [S::Paused, S::ClosedLost], true) || (in_array(S::InProgress, $status->allowedTransitions(), true) && ! in_array($status, [S::New, S::Assigned], true));
            $this->assertCount($back ? 1 : 0, array_intersect(['work', 'answered', 'resume', 'reanimate'], array_keys($all)), $status->value);
            $this->assertSame([], array_intersect_key((new RequestCardActions)->buttons($status), (new RequestCardActions)->menu($status)), $status->value);
            foreach ($all as $key => $a) {
                $this->assertStringContainsString('<svg', view('components.action-icon', ['name' => $a['icon'], 'attributes' => new \Illuminate\View\ComponentAttributeBag])->render(), $key);
            }
            $this->assertStringNotContainsString('awaiting_invoice', json_encode($all), 'просьбу о счёте вручную не отмечают');
        }
    }

    public function test_frequent_actions_are_buttons_and_rare_ones_are_in_the_menu(): void
    {
        $b = fn (S $s) => array_keys((new RequestCardActions)->buttons($s));
        $m = fn (S $s) => array_keys((new RequestCardActions)->menu($s));
        $this->assertSame(['quoted', 'ball', 'lost'], $b(S::InProgress));
        $this->assertSame(['won', 'pause'], $m(S::InProgress));
        $this->assertSame(['answered', 'quoted', 'lost'], $b(S::AwaitingClientClarification));
        $this->assertSame(['lost'], $b(S::Quoted));
        $this->assertSame(['work', 'won', 'pause'], $m(S::Quoted));
        $this->assertSame(['lost'], $b(S::AwaitingInvoice), 'клиент согласился — новое КП уже не следующий шаг');
        $this->assertContains('quoted', $m(S::AwaitingInvoice));
        $this->assertSame(['lost'], $b(S::PostponedUntil), 'отложена после КП — повторно отмечать КП незачем');
        $this->assertContains('quoted', $m(S::PostponedUntil));
        $this->assertSame(['won', 'lost'], $b(S::Invoiced));
        $this->assertSame(['work', 'paid', 'pause'], $m(S::Invoiced));
        $this->assertSame(['resume'], $b(S::Paused));
        $this->assertSame(['reanimate'], $b(S::ClosedLost));
        $this->assertSame([], $this->all(S::ClosedWon));
    }

    public function test_going_back_and_closing_ask_first(): void
    {
        $this->assertStringContainsString('Счёт отправлен', $this->all(S::Invoiced)['work']['confirm']);
        $this->assertNull($this->all(S::UnderReview)['work']['confirm']);
        $this->assertNotNull($this->all(S::InProgress)['won']['confirm']);
        $this->assertSame('bad', $this->all(S::InProgress)['lost']['tone']);
        $this->assertStringContainsString('open-close-lost-dialog', $this->all(S::InProgress)['lost']['call'], 'потеря — только с причиной');
    }
}
