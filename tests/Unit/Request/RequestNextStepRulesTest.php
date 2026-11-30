<?php

namespace Tests\Unit\Request;

use App\Services\Request\Picture\RequestNextStepRules;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RequestNextStepRulesTest extends TestCase
{
    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::parse('2026-11-29 10:00');
        config(['services.request_picture.remind_days' => ['quote_decision' => 3, 'client_answer' => 2, 'supplier_price' => 2, 'payment_due' => 1]]);
    }

    private function owed(string $key, string $who, string $to, string $what, string $since, array $extra = []): array
    {
        return array_merge(['key' => $key, 'who' => $who, 'to' => $to, 'what' => $what, 'since' => $since, 'positions' => [], 'detail' => null], $extra);
    }

    private function picture(array $owed, array $positions = [], array $claims = [], array $documents = []): array
    {
        return ['owed' => $owed, 'positions' => $positions, 'documents' => $documents, 'dialog' => ['claims' => $claims]];
    }

    public function test_passing_the_client_answer_to_the_supplier_goes_before_duplicates_in_the_quote(): void
    {
        $p = $this->picture([
            $this->owed('quote', 'we', 'client', 'КП по позициям 1, 2', '2026-11-12 11:05', ['positions' => [1, 2]]),
            $this->owed('ai:chain:5', 'we', 'supplier', 'передать поставщику ответ клиента на «номер лифта»', '2026-11-12 12:11'),
        ], [
            ['n' => 1, 'active' => true, 'state' => 'unmatched', 'article' => null, 'flags' => [], 'identification' => null],
            ['n' => 2, 'active' => true, 'state' => 'unmatched', 'article' => null, 'flags' => ['похоже на дубль позиции 1'], 'identification' => null],
        ]);

        $this->assertSame('Переслать поставщику ответ клиента', RequestNextStepRules::decide($p, $this->now)['verb']);

        unset($p['owed'][1]);
        $this->assertSame('Решить: дубли позиций', RequestNextStepRules::decide($p, $this->now)['verb']);
    }

    public function test_our_reply_wins_over_waiting_for_payment_and_the_model_may_pick_the_verb_in_the_family(): void
    {
        $step = RequestNextStepRules::decide($this->picture([
            $this->owed('payment:11952', 'client', 'we', 'оплату счёта №11952', '2026-11-13 00:00', ['due' => '2026-11-20 23:59']),
            $this->owed('ai:q:9', 'we', 'client', 'ответ на вопрос клиента: контакты курьера', '2026-11-23 14:31'),
        ]), $this->now);

        $this->assertSame('Ответить клиенту', $step['verb']);
        $this->assertContains('Подготовить отгрузку', $step['family']);
    }

    public function test_reminders_only_when_due(): void
    {
        $pay = fn (string $due) => $this->picture([$this->owed('payment:1', 'client', 'we', 'оплату счёта №1', '2026-11-27 00:00', ['due' => $due])]);
        $this->assertSame('Ждать клиента', RequestNextStepRules::decide($pay('2026-12-04 23:59'), $this->now)['verb']);
        $this->assertSame('Напомнить об оплате', RequestNextStepRules::decide($pay('2026-11-30 08:00'), $this->now)['verb']);
        $this->assertSame('Напомнить об оплате', RequestNextStepRules::decide($pay('2026-11-20 23:59'), $this->now)['verb']);

        $ask = fn (string $since) => $this->picture([$this->owed('ai:q:3', 'client', 'we', 'ответ на наш вопрос: размеры', $since)]);
        $this->assertSame('Ждать клиента', RequestNextStepRules::decide($ask('2026-11-27 16:31'), $this->now)['verb']);
        $this->assertSame('Напомнить про уточнение', RequestNextStepRules::decide($ask('2026-11-27 09:00'), $this->now)['verb']);

        $kp = fn (string $since) => $this->picture([$this->owed('decision:1', 'client', 'we', 'решение по КП №1', $since)]);
        $this->assertSame('Ждать клиента', RequestNextStepRules::decide($kp('2026-11-27 16:57'), $this->now)['verb']);
        $this->assertSame('Напомнить клиенту о КП', RequestNextStepRules::decide($kp('2026-11-25 14:27'), $this->now)['verb']);

        // Автонапоминание после КП включено — менеджеру не напоминать: система напомнит и закроет сама.
        $auto = RequestNextStepRules::decide($kp('2026-11-25 14:27') + ['letters' => [['who' => 'auto', 'at' => '2026-11-28 08:00']]], $this->now, ['quote_followup_reminder']);
        $this->assertSame('Ждать клиента', $auto['verb']);
        $this->assertStringContainsString('автонапоминание ушло 28.11.26 08:00', $auto['why']);
        $this->assertStringContainsString('уйдёт само', RequestNextStepRules::decide($kp('2026-11-25 14:27'), $this->now, ['quote_followup_reminder'])['why']);
    }

    public function test_quoteparts_is_waited_not_reminded_and_a_supplier_refusal_is_not_the_client_refusing(): void
    {
        $p = $this->picture([$this->owed('price:QuoteParts [QP-1]', 'supplier', 'we', 'цену: QuoteParts [QP-1]', '2026-11-20 10:00')]);
        $this->assertSame('Ждать поставщика', RequestNextStepRules::decide($p, $this->now)['verb']);

        $p = $this->picture(
            [$this->owed('payment:12305', 'client', 'we', 'оплату счёта №12305', '2026-11-23 00:00', ['due' => '2026-11-30 23:59'])],
            [],
            [['who' => 'поставщик', 'kind' => 'отказались', 'at' => '2026-10-19 04:12', 'text' => 'не можем поставить'],
                ['who' => 'клиент', 'kind' => 'оплатили', 'at' => '2026-11-27 08:16', 'text' => '4 шт вчера оплатили']],
            [['type' => 'счёт', 'payment' => ['state' => 'unpaid']]],
        );
        $this->assertSame('Сверить оплату', RequestNextStepRules::decide($p, $this->now)['verb']);
    }

    public function test_quote_verb_follows_the_positions(): void
    {
        $quote = fn (array $pos) => $this->picture([$this->owed('quote', 'we', 'client', 'КП по позициям 1', '2026-11-28 10:00', ['positions' => [1]])], [$pos + ['n' => 1, 'active' => true, 'flags' => []]]);

        $this->assertSame('Подготовить КП', RequestNextStepRules::decide($quote(['state' => 'supplier_price', 'article' => 'X1', 'identification' => null]), $this->now)['verb']);
        $this->assertSame('Запросить данные у клиента', RequestNextStepRules::decide($quote(['state' => 'unmatched', 'article' => null, 'identification' => ['missing' => ['Марка лифта']]]), $this->now)['verb']);
        $this->assertSame('Запросить цену у поставщиков', RequestNextStepRules::decide($quote(['state' => 'unmatched', 'article' => 'LC1D188', 'identification' => ['missing' => ['Марка лифта']]]), $this->now)['verb']);
        $this->assertSame('Ничего не делать', RequestNextStepRules::decide($this->picture([]), $this->now)['verb']);
    }

    public function test_the_quote_waits_for_the_answer_to_our_later_question(): void
    {
        $pos = [['n' => 1, 'active' => true, 'flags' => [], 'state' => 'matched', 'article' => null, 'identification' => null]];
        $quote = $this->owed('quote', 'we', 'client', 'КП по позициям 1', '2026-11-29 08:00', ['positions' => [1]]);
        $asked = fn (string $since) => $this->owed('ai:q:7', 'client', 'we', 'ответ на наш вопрос: Пришлите фото разъёма', $since);

        // Спросили после того, как КП стало нужно, — ждём ответа, потом КП.
        $step = RequestNextStepRules::decide($this->picture([$quote, $asked('2026-11-29 09:00')], $pos), $this->now);
        $this->assertSame('Ждать клиента', $step['verb']);
        $this->assertStringContainsString('после ответа — КП по позициям 1', $step['why']);
        // Не ответил два дня — напомнить про уточнение.
        $oldQuote = ['since' => '2026-11-25 08:00'] + $quote;
        $this->assertSame('Напомнить про уточнение', RequestNextStepRules::decide($this->picture([$oldQuote, $asked('2026-11-26 09:00')], $pos), $this->now)['verb']);
        // Вопрос задан раньше, чем появилось КП (клиент потом добавил позиции), — КП за нами.
        $this->assertSame('Подготовить КП', RequestNextStepRules::decide($this->picture([$quote, $asked('2026-11-28 09:00')], $pos), $this->now)['verb']);
    }
}
