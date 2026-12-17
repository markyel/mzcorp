<?php

namespace Tests\Unit\Request;

use App\Console\Commands\RequestsReadingReplayCommand;
use App\Enums\StepVerb;
use App\Models\PictureReviewCase as ReviewCase;
use App\Models\RequestReading;
use App\Services\Request\Picture\PictureReviewService;
use App\Services\Request\Reading\LetterReadingService;
use App\Services\Request\Reading\ReadingQuestions;
use App\Services\Request\Reading\RequestStepTable;
use Tests\TestCase;

/** Новое чтение писем (v4): таблица шагов, ответы списком для куратора, исправления → эталон, проверка «не хуже». */
class RequestReadingTest extends TestCase
{
    private function hard(array $over = []): array
    {
        $p = fn (int $n, string $state) => ['n' => $n, 'name' => 'Плата '.$n, 'article' => 'A'.$n, 'active' => true, 'state' => $state, 'state_label' => $state, 'no_offer' => false,
            'in_invoice' => [], 'asked' => [], 'prices' => [], 'missing' => [], 'dup_of' => null];

        return $over + ['T' => '2026-12-17 12:00', 'paid_at' => null, 'documents' => [], 'suppliers' => [],
            'letters' => [['id' => 1, 'at' => '2026-12-15 10:00', 'who' => 'client', 'foreign' => null], ['id' => 2, 'at' => '2026-12-16 10:00', 'who' => 'client', 'foreign' => null]],
            'positions' => [$p(1, 'matched'), $p(2, 'unmatched')]];
    }

    private function soft(array $over = []): array
    {
        return $over + ['positions' => [['n' => 1, 'asked' => 'да'], ['n' => 2, 'asked' => 'да']], 'missing' => [], 'threads' => [], 'decision' => ['value' => 'нет'], 'reminders' => []];
    }

    private function step(array $hard, array $soft): array
    {
        return (new RequestStepTable)->decide($hard, $soft);
    }

    public function test_the_table_puts_the_client_question_first_then_the_quote(): void
    {
        $this->assertSame('Подготовить КП', $this->step($this->hard(), $this->soft())['verb']);
        $q = ['kind' => 'вопрос клиента', 'about' => 'срок поставки', 'opened' => 2, 'closed' => null];
        $s = $this->step($this->hard(), $this->soft(['threads' => [$q]]));
        $this->assertSame(['Ответить клиенту', 'мы'], [$s['verb'], $s['turn']]);
        $this->assertContains('Подготовить КП', $s['also']);
        // Закрытая нить и нить чужой заявки хода не дают.
        $this->assertSame('Подготовить КП', $this->step($this->hard(), $this->soft(['threads' => [['closed' => ['by' => 3]] + $q, ['from_request' => 'MZ2026-00001'] + $q]]))['verb']);
    }

    public function test_a_first_price_request_is_led_by_the_positions_not_by_a_thread(): void
    {
        $ask = fn (array $t) => $this->soft(['threads' => [$t + ['kind' => 'просьба о документе', 'opened' => 1, 'closed' => null]]]);
        $noPrice = $this->hard(['positions' => [['state' => 'matched_noprice', 'state_label' => 'цены нет'] + $this->hard()['positions'][0]]]);
        // КП ещё не было: «выставьте КП» — та же просьба о цене, документ модель могла и не назвать.
        $this->assertSame('Запросить цену у поставщиков', $this->step($noPrice, $ask(['about' => 'выставить КП, сообщить стоимость']))['verb']);
        $this->assertSame('Запросить цену у поставщиков', $this->step($noPrice, $ask(['doc' => 'КП', 'about' => 'предложение']))['verb']);
        // КП выдано, просят новое или счёт — это уже наше дело.
        $kp = ['documents' => [['type' => 'КП', 'number' => '1', 'at' => '2026-12-15 12:00', 'expires' => null, 'paid' => false]]];
        $this->assertSame('Подготовить КП', $this->step($this->hard($kp), $ask(['about' => 'переслать КП ещё раз']))['verb']);
        $this->assertSame('Выставить счёт', $this->step($this->hard($kp), $ask(['about' => 'счёт по КП']))['verb']);
        $this->assertSame('Исправить документ', $this->step($this->hard($kp), $ask(['about' => 'исправить КП: другое количество']))['verb']);
    }

    public function test_refusal_payment_and_unseen_answers(): void
    {
        $this->assertSame('Закрыть: клиент отказался', $this->step($this->hard(), $this->soft(['decision' => ['value' => 'отказался']]))['verb']);
        $this->assertSame('Закрыть: оплачено', $this->step($this->hard(['paid_at' => '2026-12-16 10:00']), $this->soft())['verb']);
        // Ничего не просил: твёрдо «нет» — не заявка, «не видно» — шаг не угадываем.
        $no = [['n' => 1, 'asked' => 'нет', 'why_not' => 'не товар'], ['n' => 2, 'asked' => 'нет', 'why_not' => 'контекст']];
        $this->assertSame('Закрыть: не заявка', $this->step($this->hard(), $this->soft(['positions' => $no]))['verb']);
        $this->assertSame('Проверить: не видно', $this->step($this->hard(), $this->soft(['positions' => $no, 'decision' => ['value' => 'не видно']]))['verb']);
    }

    public function test_every_table_step_is_in_the_closed_list(): void
    {
        $code = (string) file_get_contents(app_path('Services/Request/Reading/RequestStepTable.php'));
        preg_match_all('/\'((?:Закрыть: |Проверить: |Ответить |Выставить |Исправить |Подготовить |Опознать |Запросить |Дозапросить |Выбрать |Выполнить |Проверить |Напомнить |Ждать )[^\']+)\'/u', $code, $m);
        $this->assertGreaterThan(18, count(array_unique($m[1])));
        foreach (array_unique($m[1]) as $verb) {
            $this->assertNotNull(StepVerb::fromLive($verb), $verb);
        }
    }

    public function test_answers_become_questions_and_corrections_become_the_reference(): void
    {
        $answers = $this->soft([
            'positions' => [['n' => 1, 'asked' => 'да'], ['n' => 2, 'asked' => 'нет', 'why_not' => 'дубль', 'dup_of' => 1]],
            'missing' => [['what' => 'ремень', 'quote' => 'и ремень']],
            'threads' => [['kind' => 'вопрос клиента', 'about' => 'срок', 'closed' => null, 'quote' => 'какой срок?'], ['kind' => 'наш вопрос', 'about' => 'фото', 'closed' => ['by' => 2, 'how' => 'отвечено']]],
        ]);
        $list = collect(ReadingQuestions::list($answers, $this->hard()))->keyBy('key');
        $this->assertSame(['position:1', 'position:2', 'missing:0', 'thread:0', 'decision'], $list->keys()->all());
        $this->assertSame('не просил — дубль поз. 1', $list['position:2']['says']);

        $gold = ReadingQuestions::apply($answers, ['position:2' => 'да', 'missing:0' => 'нет', 'thread:0' => 'закрыто', 'decision' => 'принял', 'position:1' => 'выдумка'],
            [['kind' => 'наше обещание', 'about' => 'вернуться с ценой'], ['kind' => 'нет такого вида', 'about' => 'x']]);
        $this->assertSame(['да', 'да'], array_map([ReadingQuestions::class, 'askedValue'], $gold['positions']));
        $this->assertSame([], $gold['missing']);
        $this->assertSame('принял', $gold['decision']['value']);
        $this->assertSame(['наше обещание'], array_column(array_filter($gold['threads'], [ReadingQuestions::class, 'isOpen']), 'kind'));

        $this->assertSame(['positions' => [1, 2], 'decision' => [0, 1], 'threads' => [0, 1]], ReadingQuestions::score($answers, $gold, $this->hard()));
        $this->assertSame(['positions' => [2, 2], 'decision' => [1, 1], 'threads' => [1, 1]], ReadingQuestions::score($gold, $gold, $this->hard()));
    }

    public function test_answers_about_unknown_positions_are_dropped(): void
    {
        $clean = LetterReadingService::clean(['positions' => [['n' => 1, 'asked' => 'да'], ['n' => 77, 'asked' => 'да']], 'threads' => ['мусор'], 'decision' => 'принял'], $this->hard());

        $this->assertSame([1], array_column($clean['positions'], 'n'));
        $this->assertSame([], $clean['threads']);
        $this->assertSame('не видно', $clean['decision']['value']);
    }

    public function test_both_ways_are_compared_on_the_same_verdicts(): void
    {
        $c = function (string $verdict, StepVerb $live, StepVerb $new, ?StepVerb $correct = null, ?array $corrections = null) {
            $case = new ReviewCase(['verdict' => $verdict, 'step_verb' => $live, 'reading_verb' => $new, 'correct_verb' => $correct, 'corrections' => $corrections]);

            return $case->setRelation('reading', new RequestReading(['facts' => $this->hard(), 'answers' => $this->soft()]));
        };
        $r = PictureReviewService::compare([
            $c('right', StepVerb::Quote, StepVerb::Quote, null, ['changes' => [], 'added' => []]),
            $c('wrong', StepVerb::WaitClient, StepVerb::Reply, StepVerb::Reply, ['changes' => ['decision' => 'принял'], 'added' => []]),
            $c('unseen', StepVerb::Quote, StepVerb::Quote),
        ]);

        $this->assertSame(['total' => 2, 'live' => 1, 'reading' => 2, 'checked' => 2, 'answers' => 6, 'wrong' => 1], $r);
    }

    public function test_a_change_that_loses_a_step_is_not_released(): void
    {
        $x = fn (int $step, int $rest) => ['positions' => [$rest, 10], 'decision' => [1, 1], 'threads' => [1, 1], 'step' => [$step, 10]];

        $this->assertTrue(RequestsReadingReplayCommand::notWorse($x(8, 9), $x(9, 9)));
        $this->assertFalse(RequestsReadingReplayCommand::notWorse($x(8, 9), $x(7, 10)));
        $this->assertFalse(RequestsReadingReplayCommand::notWorse($x(8, 9), $x(8, 8)));
    }
}
