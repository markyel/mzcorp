<?php

namespace Tests\Unit\Request;

use App\Services\Request\Dialog\DialogState;
use PHPUnit\Framework\TestCase;

/**
 * Сигналы системы в теневом разборе (DialogState::applySignal): события вне переписки — правки позиций менеджером,
 * оплата из 1С, QuoteParts, закрытие — меняют состояние правилами, без модели (09.12.2026).
 */
class DialogSignalsTest extends TestCase
{
    /** Клиент просит цену на позиции; мы спросили про первую «что это». */
    private function state(): DialogState
    {
        $s = new DialogState();
        $s->positions = [
            'P1' => ['name' => 'Отводной блок противовеса D480*7*d8мм, посадочный вал D60мм', 'qty' => '1 шт', 'details' => 'SJEC', 'history' => ['#0 заведена'], 'gone' => false],
            'P2' => ['name' => 'Подшипник 6312 RZ', 'qty' => '2 шт', 'details' => '', 'history' => ['#0 заведена'], 'gone' => false],
        ];
        $s->pn = 2;
        $s->goals = [
            'G1' => ['msg' => 0, 'sender' => 'клиент', 'goal' => 'приобрести', 'op' => null, 'subjects' => ['P1', 'P2'], 'details' => [], 'how' => '', 'missing' => null, 'by' => null, 'closed' => false, 'party' => 'клиент'],
            'G2' => ['msg' => 1, 'sender' => 'мы', 'goal' => 'опознать', 'op' => null, 'subjects' => ['P1'], 'details' => [], 'how' => '', 'missing' => null, 'by' => null, 'closed' => false, 'party' => 'клиент'],
        ];
        $s->gn = 2;

        return $s;
    }

    private function owedTo(DialogState $s, string $who): array
    {
        return array_column(array_filter($s->owed(), fn ($o) => $o['who'] === $who), 'goal_id');
    }

    public function test_an_item_of_the_request_is_linked_to_the_position_of_the_letters(): void
    {
        $s = $this->state();
        $this->assertSame('P1', $s->positionFor(39870, 'Отводной блок D480x7xd8mm, подшипник 6312, width 110mm', null));
        $this->assertSame('P2', $s->positionFor(40169, 'Подшипник 6312 RZ', '6312 RZ'));
        $this->assertNull($s->positionFor(1, 'Канат тяговый 10 мм'));
        // Наш код в названии, кириллическая «М» — та же.
        $s->positions['P3'] = ['name' => 'М12001', 'qty' => '', 'details' => '', 'history' => [], 'gone' => false];
        $this->assertSame('P3', $s->positionFor(2, 'Запасная часть (артикул M12001)'));
        // Противоположные признаки — разные детали.
        $s->positions['P4'] = ['name' => 'Сегмент прямой нижней направляющей ступеней', 'qty' => '', 'details' => '', 'history' => [], 'gone' => false];
        $this->assertNull($s->positionFor(3, 'Сегмент радиусный левый нижней направляющей ступеней'));
    }

    public function test_sizes_and_codes_pick_the_right_position_and_the_parser_does_not_duplicate(): void
    {
        // MZ2026-04941: «Порог 1390х90» — это «Порог 90/1390», а не «Порог 1830х90».
        $s = new DialogState();
        $s->positions = ['P1' => ['name' => 'Порог 1830х90 (Fermator/Kleeman)', 'qty' => '', 'details' => '', 'history' => [], 'gone' => false],
            'P2' => ['name' => 'Порог 90/1390 (Fermator/Kleeman)', 'qty' => '', 'details' => '', 'history' => [], 'gone' => false]];
        $this->assertSame('P2', $s->positionFor(40263, 'Порог 1390х90'));
        $this->assertSame('P1', $s->positionFor(40262, 'Порог 1830х90'));
        // MZ2026-04921: «Кнопка лифта KONE (артикул 301)» — та, что «… 51399290/301Y».
        $s->positions = ['P1' => ['name' => 'Кнопка KONE (артикул 51399240V201)', 'qty' => '', 'details' => '', 'history' => [], 'gone' => false],
            'P2' => ['name' => 'Кнопка KONE (артикул 51399290/301Y)', 'qty' => '', 'details' => '', 'history' => [], 'gone' => false]];
        $this->assertSame('P2', $s->positionFor(40265, 'Кнопка лифта KONE (артикул 301)'));
        // Позиция разбора письма, не связанная с позицией тени, — не новая позиция тени; позиция менеджера — новая.
        $s->applySignal(5, 'item_added', ['name' => 'Ручка сервисная', 'active' => true], 9, false);
        $this->assertCount(2, $s->positions);
        $s->applySignal(6, 'item_added', ['name' => 'Ручка сервисная', 'active' => true], 9, true);
        $this->assertCount(3, $s->positions);
    }

    public function test_a_rematch_by_the_manager_is_identification(): void
    {
        $s = $this->state();
        $res = $s->applySignal(2, 'item_matched', ['name' => 'Отводной блок D480x7xd8mm', 'catalog_item_id' => 7, 'sku' => 'M05780'], 39870, true);

        $this->assertSame('полностью', $s->goals['G2']['how']);
        $this->assertSame([39870], $s->positions['P1']['items']);
        $this->assertSame(7, $s->positions['P1']['catalog']);
        $this->assertContains('P1 опознана: M05780', $res['log']);
        // Наш вопрос клиенту снят — клиент нам больше ничего не должен.
        $this->assertSame([], $this->owedTo($s, 'клиент'));
    }

    public function test_a_position_added_by_the_manager_reopens_the_answered_purchase(): void
    {
        $s = $this->state();
        $s->goals['G1']['how'] = 'полностью';
        $s->applySignal(2, 'item_added', ['name' => 'Канат тяговый 10 мм', 'qty' => '110 м', 'active' => true], 501, true);

        $this->assertSame('P3', array_key_last($s->positions));
        $this->assertSame(['P1', 'P2', 'P3'], $s->goals['G1']['subjects']);
        $this->assertSame('вновь открыта', $s->goals['G1']['how']);
        $this->assertContains('G1', $this->owedTo($s, 'мы'));
        // Предложение разбора, которое ждёт менеджера, — ещё не позиция.
        $s->applySignal(3, 'item_added', ['name' => 'Ролик', 'pending' => true, 'active' => false], 502, false);
        $this->assertCount(3, $s->positions);
    }

    public function test_removed_positions_close_their_goals(): void
    {
        $s = $this->state();
        $s->applySignal(2, 'item_removed', ['name' => 'Отводной блок противовеса D480*7*d8мм, посадочный вал D60мм'], 39870, true);
        $this->assertTrue($s->positions['P1']['gone']);
        $this->assertTrue($s->goals['G2']['closed']);
        $this->assertFalse($s->goals['G1']['closed']);
    }

    public function test_invoice_payment_and_shipment(): void
    {
        $s = $this->state();
        $s->applySignal(2, 'invoice', ['event' => 'invoice_auto_issued', 'invoice' => '12942'], null, false);
        $pay = array_key_last($s->goals);
        $this->assertSame('получить_оплату', $s->goals[$pay]['goal']);
        $this->assertContains($pay, $this->owedTo($s, 'клиент'));

        $s->applySignal(3, 'payment', ['event' => 'invoice_paid', 'invoice' => '12942'], null, false);
        $this->assertSame('полностью', $s->goals[$pay]['how']);
        $ship = array_key_last($s->goals);
        $this->assertSame('получить_товар', $s->goals[$ship]['goal']);
        $this->assertContains($ship, $this->owedTo($s, 'мы'));

        $s->applySignal(4, 'status', ['event' => 'auto_close_won_after_paid', 'from' => 'paid', 'to' => 'closed_won'], null, false);
        $this->assertSame([], $s->owed());
    }

    public function test_quoteparts_request_and_price(): void
    {
        $s = $this->state();
        $s->applySignal(2, 'qp_rfq', ['tag' => '[QP-PNNMEZ]', 'codes' => ['M22754']], null, true);
        $rfq = array_key_last($s->goals);
        $this->assertSame('поставщик quoteparts', $s->goals[$rfq]['party']);
        $this->assertContains($rfq, $this->owedTo($s, 'поставщик'));
        $s->applySignal(3, 'qp_offer', ['supplier' => 'UniSystem', 'price' => 32.45], null, false);
        $this->assertNotContains($rfq, array_column($s->owed(), 'goal_id'));
    }

    public function test_ball_on_the_client_turns_the_clients_goals(): void
    {
        $s = $this->state();
        $s->applySignal(2, 'ball_client', ['event' => 'manual_ball_client'], null, true);
        $this->assertSame('встречная_цель', $s->goals['G1']['how']);
        $this->assertContains('G1', $this->owedTo($s, 'клиент'));
    }
}
