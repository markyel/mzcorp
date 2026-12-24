<?php

namespace Tests\Unit\Requests;

use App\Enums\RequestStatus as S;
use App\Services\Request\RequestCardActions;
use Tests\TestCase;

/** Шапка заявки: ни один разрешённый переход не потерян, лишних нет, откат и закрытие — с подтверждением. */
class RequestCardActionsTest extends TestCase
{
    public function test_the_menu_offers_exactly_what_the_status_allows(): void
    {
        $targets = ['quoted' => S::Quoted, 'invoice_asked' => S::AwaitingInvoice, 'invoice' => S::Invoiced, 'paid' => S::Paid, 'won' => S::ClosedWon, 'lost' => S::ClosedLost];
        foreach (S::cases() as $status) {
            $menu = (new RequestCardActions)->menu($status);
            foreach ($targets as $key => $target) {
                $this->assertSame(in_array($target, $status->allowedTransitions(), true), isset($menu[$key]), "{$status->value}: {$key}");
            }
            $this->assertSame($status->canBePaused(), isset($menu['pause']), $status->value);
            $this->assertSame(in_array(S::InProgress, $status->allowedTransitions(), true) && ! in_array($status, [S::New, S::Assigned], true), isset($menu['work']), $status->value);
            $this->assertSame(in_array($status, [S::Assigned, S::InProgress], true), isset($menu['ball']), $status->value);
        }
        $this->assertSame([], (new RequestCardActions)->menu(S::ClosedWon));
        $this->assertSame([], (new RequestCardActions)->menu(S::Paused));
    }

    public function test_the_next_step_follows_the_status(): void
    {
        $next = fn (S $s) => array_keys((new RequestCardActions)->next($s));
        $this->assertSame(['quoted', 'ball'], $next(S::InProgress));
        $this->assertSame(['answered', 'quoted'], $next(S::AwaitingClientClarification));
        foreach ([S::Quoted, S::PartiallyQuoted, S::UnderReview, S::PostponedUntil, S::AwaitingInvoice] as $s) {
            $this->assertSame(['invoice'], $next($s), $s->value);
        }
        $this->assertSame(['paid'], $next(S::Invoiced));
        $this->assertSame(['won'], $next(S::Paid));
        $this->assertSame(['resume'], $next(S::Paused));
        $this->assertSame(['reanimate'], $next(S::ClosedLost));
        $this->assertSame([], $next(S::ClosedWon));
    }

    public function test_going_back_and_closing_ask_first(): void
    {
        $a = new RequestCardActions;
        $this->assertStringContainsString('Счёт отправлен', $a->menu(S::Invoiced)['work']['confirm']);
        $this->assertNull($a->menu(S::UnderReview)['work']['confirm']);
        $this->assertNotNull($a->menu(S::InProgress)['won']['confirm']);
        $this->assertTrue($a->menu(S::InProgress)['lost']['danger']);
        $this->assertStringContainsString('open-close-lost-dialog', $a->menu(S::InProgress)['lost']['call'], 'потеря — только с причиной');
    }
}
