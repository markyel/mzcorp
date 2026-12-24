<?php

namespace Tests\Unit\Requests;

use App\Enums\RequestStatus as S;
use App\Services\Request\RequestCardActions;
use Tests\TestCase;

/** Шапка заявки: все разрешённые действия видны, лишних нет, откат и закрытие — с подтверждением. */
class RequestCardActionsTest extends TestCase
{
    public function test_the_buttons_are_exactly_what_the_status_allows(): void
    {
        $targets = ['quoted' => S::Quoted, 'invoice_asked' => S::AwaitingInvoice, 'paid' => S::Paid, 'won' => S::ClosedWon, 'lost' => S::ClosedLost];
        foreach (S::cases() as $status) {
            $buttons = (new RequestCardActions)->buttons($status);
            foreach ($targets as $key => $target) {
                $this->assertSame(in_array($target, $status->allowedTransitions(), true), isset($buttons[$key]), "{$status->value}: {$key}");
            }
            $this->assertSame($status->canBePaused(), isset($buttons['pause']), $status->value);
            $this->assertSame(in_array($status, [S::Assigned, S::InProgress], true), isset($buttons['ball']), $status->value);
            // Назад в работу ровно одной кнопкой; «Новая» и «Назначена» переходят сами — открытием карточки.
            $back = in_array($status, [S::Paused, S::ClosedLost], true) || (in_array(S::InProgress, $status->allowedTransitions(), true) && ! in_array($status, [S::New, S::Assigned], true));
            $this->assertCount($back ? 1 : 0, array_intersect(['work', 'answered', 'resume', 'reanimate'], array_keys($buttons)), $status->value);
            $this->assertArrayNotHasKey('invoice', $buttons, 'счёт вручную — на вкладке «Счета»');
        }
    }

    public function test_the_frequent_actions_come_first(): void
    {
        $keys = fn (S $s) => array_keys((new RequestCardActions)->buttons($s));
        $this->assertSame(['quoted', 'ball', 'invoice_asked', 'pause', 'won', 'lost'], $keys(S::InProgress));
        $this->assertSame('answered', $keys(S::AwaitingClientClarification)[0]);
        $this->assertSame(['resume'], $keys(S::Paused));
        $this->assertSame(['reanimate'], $keys(S::ClosedLost));
        $this->assertSame([], $keys(S::ClosedWon));
    }

    public function test_going_back_and_closing_ask_first(): void
    {
        $a = new RequestCardActions;
        $this->assertStringContainsString('Счёт отправлен', $a->buttons(S::Invoiced)['work']['confirm']);
        $this->assertNull($a->buttons(S::UnderReview)['work']['confirm']);
        $this->assertNotNull($a->buttons(S::InProgress)['won']['confirm']);
        $this->assertTrue($a->buttons(S::InProgress)['lost']['danger']);
        $this->assertStringContainsString('open-close-lost-dialog', $a->buttons(S::InProgress)['lost']['call'], 'потеря — только с причиной');
    }
}
