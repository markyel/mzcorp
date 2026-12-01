<?php

namespace Tests\Unit\Request;

use App\Services\Request\Picture\RequestNextStepRules;
use App\Services\Request\Picture\RequestPictureBuilder;
use App\Services\Request\Picture\RequestPictureDialog;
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

    public function test_payment_words_before_the_invoice_do_not_check_this_invoice(): void
    {
        // MZ2026-01849: «ранее оплатили поставку» 21.07 в старой заявке, счёт №12413 от 25.11 — ждём оплату, не сверяем.
        $pay = $this->owed('payment:12413', 'client', 'we', 'оплату счёта №12413', '2026-11-25 08:36', ['due' => '2026-12-02 23:59']);
        $claim = ['who' => 'клиент', 'kind' => 'оплатили', 'at' => '2026-07-21 13:12', 'text' => 'Ранее оплатили поставку до терминала'];
        $docs = [['type' => 'счёт', 'at' => '2026-11-25 08:36', 'payment' => ['state' => 'unpaid']]];

        $this->assertSame('Ждать клиента', RequestNextStepRules::decide($this->picture([$pay], [], [$claim], $docs), $this->now)['verb']);
        $this->assertSame('Сверить оплату', RequestNextStepRules::decide($this->picture([$pay], [], [['at' => '2026-11-27 10:00'] + $claim], $docs), $this->now)['verb']);
    }

    public function test_a_promise_to_pay_is_waited_and_a_resent_invoice_moves_the_payment_term(): void
    {
        // MZ2026-01201: «сейчас оплатим, пришлите 5 шт» — обещание, не оплата; счёт 11898 перевыставлен 01.12 на 11 шт.
        $letter = 'Илья, сейчас оплатим, пришлите 5 шт, что в наличии. Остальное по мере поступления.';
        $this->assertSame('обещали оплатить', RequestPictureDialog::claimKind(['kind' => 'оплатили', 'text' => 'Сейчас оплатим'], $letter));
        $this->assertSame('оплатили', RequestPictureDialog::claimKind(['kind' => 'оплатили', 'text' => 'Оплатили'], 'Добрый день, оплатили, платёжка во вложении'));
        $this->assertSame('оплатили', RequestPictureDialog::claimKind(['kind' => 'оплатили', 'text' => 'Счёт оплачен'], 'Счет оплачен, ждём отгрузку'));
        $this->assertSame('обещали оплатить', RequestPictureDialog::claimKind(['kind' => 'оплатили', 'text' => 'Счёт будет оплачен завтра']));
        foreach (['Добрый день! Сегодня доплатим.', 'Да ,сегодня будет оплата.', 'Счет запустила в оплату.', 'Счет в оплате просьба переместить к отгрузке'] as $l) {
            $this->assertSame('обещали оплатить', RequestPictureDialog::claimKind(['kind' => 'оплатили', 'text' => '—'], $l), $l);
        }
        $this->assertSame('оплатили', RequestPictureDialog::claimKind(['kind' => 'оплатили', 'text' => '—'], 'Андрей, Счёт №12470 уже оплачен. Выставьте отдельный счёт на оплату'));
        // «Согласовали» — только принятие предложения; передача, ожидание, рассмотрение — нет (проба 01.12.2026).
        $agreed = fn (string $t) => RequestPictureDialog::claimKind(['kind' => 'согласовали', 'text' => $t]);
        foreach (['КП по ключу принято, оставляем', 'Клиент подтверждает согласование предложения.', 'Клиент прислал подписанную спецификацию.',
            'По счёту всё оставляем как есть, корректировка не нужна', 'Принято предложение по поставке плат.'] as $t) {
            $this->assertSame('согласовали', $agreed($t), $t);
        }
        foreach (['Вопросов по КП нет, предложение передано заказчику', 'Получили КП, передали клиенту для выбора', 'Проставили нас поставщиками и ждем согласования.'] as $t) {
            $this->assertSame('передали на согласование', $agreed($t), $t);
        }
        foreach (['Согласовал запрос у производителя Doppler', 'Согласились рассмотреть аналоги от Tianshui', 'Принято решение работать с оригиналом, отказ от аналогов'] as $t) {
            $this->assertSame('другое', $agreed($t), $t);
        }
        $this->assertSame('согласовали', RequestPictureDialog::claimKind(['kind' => 'согласовали', 'text' => 'Заказчик согласовал, жду оплату']));

        $docs = [['type' => 'счёт', 'number' => '11898', 'at' => '2026-12-01 11:24', 'versions' => 2]];
        $this->assertSame(['2026-12-01 11:24', '2026-12-08 23:59'], RequestPictureBuilder::paymentTerm('2026-11-12 00:00', '2026-11-19 23:59', $docs, '11898'));
        $this->assertSame(['2026-11-12 00:00', '2026-11-19 23:59'], RequestPictureBuilder::paymentTerm('2026-11-12 00:00', '2026-11-19 23:59', [['versions' => 1] + $docs[0]], '11898'));

        $now = Carbon::parse('2026-12-01 12:00');
        $pay = $this->owed('payment:11898', 'client', 'we', 'оплату счёта №11898', '2026-11-12 00:00', ['due' => '2026-11-19 23:59']);
        $promise = ['who' => 'клиент', 'kind' => 'обещали оплатить', 'at' => '2026-12-01 11:21', 'text' => 'Сейчас оплатим, пришлите 5 шт из наличия.'];
        $step = RequestNextStepRules::decide($this->picture([$pay], [], [$promise], [['type' => 'счёт', 'payment' => ['state' => 'unpaid']]]), $now);
        $this->assertSame('Ждать клиента', $step['verb']);
        $this->assertStringContainsString('Сейчас оплатим', $step['why']);
        // Обещание старое — напоминаем по сроку.
        $this->assertSame('Напомнить об оплате', RequestNextStepRules::decide($this->picture([$pay], [], [$promise]), Carbon::parse('2026-12-05 12:00'))['verb']);
    }

    public function test_a_matched_position_without_an_actual_price_goes_through_price_collection_before_the_quote(): void
    {
        // MZ2026-03680: замена подобрана, цены нет — спросили 4 поставщиков, ответил 1: ждём сбора цен, КП потом.
        $pos = ['n' => 24, 'name' => 'Плата Kone LCECPU561 (G06)', 'active' => true, 'flags' => [], 'article' => null, 'identification' => null,
            'state' => 'waiting_supplier', 'state_label' => 'собираем цены: ответили 1 из 4, ждём до 03.12'];
        $collecting = $this->picture([$this->owed('price:QuoteParts [QP-URBO13]', 'supplier', 'we', 'цену: QuoteParts [QP-URBO13]', '2026-12-01 09:42')], [$pos]);

        $step = RequestNextStepRules::decide($collecting, Carbon::parse('2026-12-01 12:00'));
        $this->assertSame('Ждать поставщика', $step['verb']);
        $this->assertStringContainsString('Собираем цены: 24 — Плата Kone LCECPU561 (G06) (ответили 1 из 4, ждём до 03.12)', $step['why']);

        // Цены собраны — выбрать поставщика; ниже КП по готовой позиции, но выше запроса цены по другой.
        $owed = [
            $this->owed('price', 'we', 'client', 'запросить цену', '2026-12-01 09:00', ['positions' => [2]]),
            $this->owed('choose', 'we', 'client', 'выбрать поставщика', '2026-12-01 09:00', ['positions' => [24]]),
        ];
        $this->assertSame('Выбрать поставщика и актуализировать цену', RequestNextStepRules::decide($this->picture($owed, [$pos]), $this->now)['verb']);
        $owed[] = $this->owed('quote', 'we', 'client', 'КП по позициям 1', '2026-12-01 09:00', ['positions' => [1]]);
        $this->assertSame('Подготовить КП', RequestNextStepRules::decide($this->picture($owed, [['n' => 1, 'active' => true, 'flags' => [], 'state' => 'matched', 'article' => null, 'identification' => null]]), $this->now)['verb']);
    }

    public function test_no_price_after_the_collection_deadline_means_asking_more_suppliers(): void
    {
        // MZ2026-02155: спросили одного, срок сбора 20.11 вышел, цены нет — не «ждать поставщика», а дозапросить.
        $pos = ['n' => 1, 'name' => 'Микровыключатель Crouzet 83186657', 'active' => true, 'flags' => [], 'article' => null, 'identification' => null,
            'state' => 'ask_more', 'state_label' => 'цен нет: ответили 0 из 1, срок вышел 20.11 — дозапросить поставщиков'];
        $p = $this->picture([
            $this->owed('more', 'we', 'client', 'дозапросить поставщиков по позициям 1', '2026-11-18 10:00', ['positions' => [1]]),
            $this->owed('price:QuoteParts [QP-1]', 'supplier', 'we', 'цену: QuoteParts [QP-1]', '2026-11-18 10:00'),
        ], [$pos]);

        $step = RequestNextStepRules::decide($p, $this->now);
        $this->assertSame('Дозапросить поставщиков', $step['verb']);
        $this->assertStringContainsString('Дозапросить поставщиков: 1 — Микровыключатель Crouzet 83186657 (ответили 0 из 1, срок вышел 20.11)', $step['why']);
    }

    public function test_a_new_request_starts_with_checking_positions_and_matching(): void
    {
        // Новая заявка с M-артикулом: сначала проверить, что заведено и к чему подобрано, — потом КП и ответ про счёт.
        $pos = fn (int $n, string $name, ?string $art, ?array $catalog, string $state) => ['n' => $n, 'name' => $name, 'article' => $art, 'catalog' => $catalog,
            'active' => true, 'flags' => [], 'identification' => null, 'state' => $state, 'state_label' => $state];
        $p = $this->picture([
            $this->owed('check', 'we', 'client', 'проверить позиции и подбор: 1, 2', '2026-11-29 09:00', ['positions' => [1, 2]]),
            $this->owed('quote', 'we', 'client', 'КП по позициям 1', '2026-11-29 09:00', ['positions' => [1]]),
            $this->owed('ai:q:5', 'we', 'client', 'ответ на вопрос клиента: Выставить счёт на плату FSR2', '2026-11-29 09:00'),
        ], [$pos(1, 'Плата FSR2', 'M04489', ['sku' => 'M04489', 'name' => 'Плата FSR2 Fermator'], 'matched'), $pos(2, 'Поручень для траволатора', null, null, 'unmatched')]);

        $step = RequestNextStepRules::decide($p, $this->now);
        $this->assertSame('Проверить позиции и подбор', $step['verb']);
        $this->assertStringContainsString('1 — Плата FSR2 [M04489] → M04489 «Плата FSR2 Fermator»', $step['why']);
        $this->assertStringContainsString('2 — Поручень для траволатора → не подобрано', $step['why']);

        $none = RequestNextStepRules::decide($this->picture([$this->owed('check', 'we', 'client', 'завести позиции: из письма не заведено ни одной', '2026-11-29 09:00')]), $this->now);
        $this->assertSame('Проверить позиции и подбор', $none['verb']);
        $this->assertStringContainsString('Позиции не заведены', $none['why']);
    }

    public function test_each_of_our_actions_on_a_request_is_listed_with_its_own_basis(): void
    {
        // MZ2026-03737: КП по 1, 4, 6; цена у поставщиков по 2, 3, 5; опознать 7 — три дела, не одно.
        $pos = fn (int $n, string $name, string $state, ?string $art = null) => ['n' => $n, 'name' => $name, 'article' => $art, 'active' => true, 'flags' => [],
            'identification' => null, 'state' => $state, 'state_label' => $state];
        $p = $this->picture([
            $this->owed('quote', 'we', 'client', 'КП по позициям 1, 4, 6', '2026-12-01 12:52', ['positions' => [1, 4, 6]]),
            $this->owed('price', 'we', 'client', 'запросить цену у поставщиков по позициям 2, 3, 5', '2026-12-01 12:52', ['positions' => [2, 3, 5]]),
            $this->owed('identify', 'we', 'client', 'опознать позиции 7', '2026-12-01 12:52', ['positions' => [7]]),
        ], [$pos(1, 'Датчик MSRBI', 'matched'), $pos(2, 'Тормоз QKS9/10', 'matched_noprice'), $pos(3, 'Плата QKS 910', 'matched_noprice'),
            $pos(4, 'Микровыключатель Honeywell', 'matched'), $pos(5, 'Пружина QKS10', 'matched_noprice'), $pos(6, 'Плата SKD 105.Q', 'matched'),
            $pos(7, 'sz-15gd-b3', 'unmatched', 'sz-15gd-b3')]);

        $step = RequestNextStepRules::decide($p, $this->now);
        $this->assertSame('Подготовить КП', $step['verb']);
        $this->assertStringContainsString('Готово к КП: 1 — Датчик MSRBI; 4 — Микровыключатель Honeywell; 6 — Плата SKD 105.Q', $step['why']);
        $this->assertStringNotContainsString('Запросить цену', $step['why']);
        // Цена по 2, 3, 5 и опознание 7 по артикулу — одно действие «Запросить цену у поставщиков», основания друг под другом.
        $this->assertSame(['Запросить цену у поставщиков'], array_column($step['also'], 'verb'));
        $this->assertStringContainsString('2 — Тормоз QKS9/10', $step['also'][0]['why']);
        $this->assertStringContainsString("
Опознать: 7 — sz-15gd-b3", $step['also'][0]['why']);
    }

    public function test_quote_verb_follows_the_positions(): void
    {
        $quote = fn (array $pos) => $this->picture([$this->owed('quote', 'we', 'client', 'КП по позициям 1', '2026-11-28 10:00', ['positions' => [1]])], [$pos + ['n' => 1, 'active' => true, 'flags' => []]]);

        $this->assertSame('Подготовить КП', RequestNextStepRules::decide($quote(['state' => 'supplier_price', 'article' => 'X1', 'identification' => null]), $this->now)['verb']);
        $this->assertSame('Запросить данные у клиента', RequestNextStepRules::decide($quote(['state' => 'unmatched', 'article' => null, 'identification' => ['missing' => ['Марка лифта']]]), $this->now)['verb']);
        $this->assertSame('Запросить цену у поставщиков', RequestNextStepRules::decide($quote(['state' => 'unmatched', 'article' => 'LC1D188', 'identification' => ['missing' => ['Марка лифта']]]), $this->now)['verb']);
        $this->assertSame('Ничего не делать', RequestNextStepRules::decide($this->picture([]), $this->now)['verb']);
    }
}
