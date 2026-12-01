<?php

namespace Tests\Unit\Request;

use App\Services\Request\Picture\RequestPictureDialogSteps;
use Tests\TestCase;

class RequestPictureDialogStepsTest extends TestCase
{
    private function letter(int $id, string $who, string $at, string $text, array $files = [], string $from = '', array $to = []): array
    {
        return ['id' => $id, 'who' => $who, 'at' => $at, 'snippet' => $text, 'files' => $files, 'from' => $from, 'to' => $to, 'request' => null, 'channel' => 'почта'];
    }

    private function empty(): array
    {
        return ['mode' => RequestPictureDialogSteps::mode(), 'letter_ids' => [], 'gists' => [], 'questions' => [], 'claims' => [], 'chains' => []];
    }

    /** Письма по одному: $steps — [письмо, ответ модели]. */
    private function walk(array $steps, array $documents = []): array
    {
        $letters = array_column($steps, 0);
        $state = $this->empty();
        foreach ($steps as $i => [$l, $a]) {
            $state = RequestPictureDialogSteps::merge($state, $a, $l, $letters, $i, $documents, [1, 2]);
        }

        return $state;
    }

    public function test_sides_come_from_the_letter_and_answers_only_from_the_addressee(): void
    {
        $s = $this->walk([
            [$this->letter(1, 'client', '2026-11-20 09:00', 'Цена на пульт и шкив?'), ['gist' => 'запрос цены', 'questions' => [['from' => 'мы', 'to' => 'клиент', 'q' => 'Цена пульта', 'positions' => [1, 7]]]]],
            // Письмо поставщику не может ответить клиенту.
            [$this->letter(2, 'we_supplier', '2026-11-20 10:00', 'Quote please', [], '', ['s@x.ru']), ['answers' => [['id' => 'Q1', 'kind' => 'ответ']], 'questions' => [['q' => 'Цена пульта']]]],
            [$this->letter(3, 'supplier', '2026-11-20 11:00', '100 USD', [], 'other@y.ru'), ['answers' => [['id' => 'Q2', 'kind' => 'ответ']]]],
        ]);

        $this->assertSame(['клиент', 'мы', [1]], [$s['questions'][0]['from'], $s['questions'][0]['to'], $s['questions'][0]['positions']]);
        $this->assertNull($s['questions'][0]['answer_letter_id']);
        $this->assertSame(['мы', 'поставщик', 's@x.ru'], [$s['questions'][1]['from'], $s['questions'][1]['to'], $s['questions'][1]['addr']]);
        // Ответ другого поставщика — не ответ.
        $this->assertNull($s['questions'][1]['answer_letter_id']);
        $this->assertSame('запрос цены', $s['gists']['1']);
    }

    public function test_client_promise_is_not_an_answer_and_our_promise_keeps_the_question_open(): void
    {
        $s = $this->walk([
            [$this->letter(1, 'we_client', '2026-11-22 10:00', 'Пришлите фото кнопки'), ['questions' => [['q' => 'Фото кнопки']]]],
            [$this->letter(2, 'client', '2026-11-22 12:00', 'фото смогут завтра сделать, вышлю вам'), ['answers' => [['id' => 'Q1', 'kind' => 'ответ']], 'questions' => [['q' => 'Есть ли контакт?']]]],
            [$this->letter(3, 'we_client', '2026-11-22 13:00', 'Уточню у поставщика'), ['answers' => [['id' => 'Q2', 'kind' => 'обещание', 'answer' => 'уточню']]]],
        ]);

        $this->assertNull($s['questions'][0]['answer_letter_id']);
        $this->assertSame([3, 'обещание'], [$s['questions'][1]['answer_letter_id'], $s['questions'][1]['answer_kind']]);
        $this->assertTrue(RequestPictureDialogSteps::isOpen($s['questions'][1]));
    }

    public function test_answered_counter_question_reopens_the_client_question(): void
    {
        // MZ2026-02839: «выставьте счёт» → мы: «пришлите фото этикетки» → клиент прислал фото → счёт снова за нами.
        $s = $this->walk([
            [$this->letter(1, 'client', '2026-11-20 09:00', 'Прошу выставить счёт на отводку'), ['questions' => [['q' => 'Выставить счёт на отводку']]]],
            [$this->letter(2, 'we_client', '2026-11-20 10:00', 'Пришлите фото этикетки'), ['answers' => [['id' => 'Q1', 'kind' => 'встречный вопрос']], 'questions' => [['q' => 'Фото этикетки']]]],
        ]);
        $this->assertSame('встречный вопрос', $s['questions'][0]['answer_kind']);

        $l3 = $this->letter(3, 'client', '2026-11-21 09:00', 'Этикетки нет, общее фото во вложении', ['IMG_1.jpg']);
        $s = RequestPictureDialogSteps::merge($s, ['answers' => [['id' => 'Q2', 'kind' => 'ответ']]], $l3, [], 2, [], []);

        $this->assertSame(3, $s['questions'][1]['answer_letter_id']);
        $this->assertNull($s['questions'][0]['answer_letter_id']);
    }

    public function test_invoice_ask_after_our_quote_is_closed_only_by_an_invoice(): void
    {
        $ask = fn (int $id, string $at) => [$this->letter($id, 'client', $at, 'Прошу выставить счёт'), ['questions' => [['q' => 'Выставить счёт']]]];
        $kp = fn (int $id, string $at, string $q) => [$this->letter($id, 'we_client', $at, 'КП во вложении', ['Предложение МЗ-374000.pdf']), ['answers' => [['id' => $q, 'kind' => 'ответ']]]];

        // До первого КП «выставьте счёт» — запрос цены: КП закрывает.
        $first = $this->walk([$ask(1, '2026-11-20 09:00'), $kp(2, '2026-11-20 10:00', 'Q1')]);
        $this->assertSame(2, $first['questions'][0]['answer_letter_id']);

        // После КП — только счёт.
        $after = $this->walk([$kp(1, '2026-11-19 10:00', 'Q9'), $ask(2, '2026-11-20 09:00'), $kp(3, '2026-11-20 10:00', 'Q1')]);
        $this->assertNull($after['questions'][0]['answer_letter_id']);
        $l4 = $this->letter(4, 'we_client', '2026-11-20 11:00', 'Счёт во вложении', ['Счет МЗ-12612 от 2026-11-20.pdf']);
        $after = RequestPictureDialogSteps::merge($after, ['answers' => [['id' => 'Q1', 'kind' => 'ответ']]], $l4, [], 3, [], []);
        $this->assertSame(4, $after['questions'][0]['answer_letter_id']);
    }

    public function test_our_quote_answers_open_price_asks_and_repeats_are_not_new_questions(): void
    {
        $s = $this->walk([
            [$this->letter(1, 'client', '2026-11-20 09:00', 'M02545 8'), ['questions' => [['q' => 'КП на M02545, 8 шт']]]],
            [$this->letter(2, 'client', '2026-11-20 09:05', 'M02546 16'), ['questions' => [['q' => 'КП на M02546, 16 шт']]]],
            [$this->letter(3, 'client', '2026-11-21 09:00', 'Перевыставьте счёт на ООО «ДВ Лифтмонтаж-2»'), ['questions' => [['q' => 'перевыставить счёт на ООО «ДВ Лифтмонтаж-2»']]]],
            [$this->letter(4, 'client', '2026-11-21 10:00', 'Перевыставьте счёт'), ['questions' => [['q' => 'перевыставить счет на ООО «ДВ Лифтмонтаж 2»']]]],
            // КП без слов о запросе — ответ на обе просьбы о КП, но не на счёт.
            [$this->letter(5, 'we_client', '2026-11-21 11:00', 'КП во вложении', ['Предложение МЗ-374000.pdf']), []],
        ]);

        $this->assertCount(3, $s['questions']);
        $this->assertSame([5, 5, null], array_column($s['questions'], 'answer_letter_id'));
        $this->assertFalse(RequestPictureDialogSteps::sameAsk('КП на M02545, 8 шт', 'КП на M02546, 8 шт'));
    }

    public function test_client_colleague_from_another_address_and_quote_asks_in_supplier_letters(): void
    {
        // MZ2026-01620: бухгалтерия клиента с другого адреса, наш ответ ей числится письмом «поставщику».
        $s = $this->walk([
            [$this->letter(1, 'other', '2026-11-26 09:00', 'Прошу направить акт сверки', [], 'buh@client.ru'), ['questions' => [['q' => 'Направить акт сверки']]]],
            [$this->letter(2, 'supplier', '2026-11-26 10:00', 'Hi Maciej, could you please quote', [], 's@x.ru'), ['questions' => [['q' => 'КП на отводку B152ACKX03']]]],
            [$this->letter(3, 'we_supplier', '2026-11-26 11:00', 'Акт сверки во вложении', ['Акт.pdf'], '', ['buh@client.ru']), ['answers' => [['id' => 'Q1', 'kind' => 'ответ']]]],
        ]);

        $this->assertCount(1, $s['questions']);
        $this->assertSame(['клиент', 'мы', 3], [$s['questions'][0]['from'], $s['questions'][0]['to'], $s['questions'][0]['answer_letter_id']]);
    }

    public function test_supplier_chain_goes_through_its_stages_in_order(): void
    {
        $s = $this->walk([
            [$this->letter(1, 'supplier', '2026-11-20 09:00', 'Need lift serial number', [], 's@x.ru'), ['questions' => [['q' => 'Заводской номер лифта', 'client_knows' => true]]]],
            // Клиент «ответил» раньше, чем его спросили, — этап не засчитан.
            [$this->letter(2, 'client', '2026-11-20 10:00', 'Добрый день'), ['chains' => [['id' => 'C1', 'stage' => 'клиент ответил']]]],
            [$this->letter(3, 'we_client', '2026-11-20 11:00', 'Подскажите заводской номер'), ['chains' => [['id' => 'C1', 'stage' => 'спросили клиента']]]],
            [$this->letter(4, 'client', '2026-11-20 12:00', 'Номер 12345'), ['chains' => [['id' => 'C1', 'stage' => 'клиент ответил']]]],
        ]);

        $this->assertSame(['2026-11-20 11:00', '2026-11-20 12:00', null], [$s['chains'][0]['asked_client_at'], $s['chains'][0]['client_answered_at'], $s['chains'][0]['passed_back_at']]);
        $this->assertSame([1, 2, 3, 4], $s['letter_ids']);
    }
}
