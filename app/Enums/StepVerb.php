<?php

namespace App\Enums;

/**
 * Закрытый список шагов по заявке — таблица шагов v4 (tools/request-model/structure-v4.md, §4). Им менеджер называет
 * верный шаг вместо неверного, куратор выносит вердикт, а прогон сверяет шаги. Глаголы нынешней картины
 * (RequestNextStepRules) — fromLive().
 */
enum StepVerb: string
{
    case Reply = 'reply';
    case Invoice = 'invoice';
    case FixDocument = 'fix_document';
    case CheckItems = 'check_items';
    case Quote = 'quote';
    case ChooseSupplier = 'choose_supplier';
    case AskPrice = 'ask_price';
    case AskMore = 'ask_more';
    case Identify = 'identify';
    case AskClient = 'ask_client';
    case Promise = 'promise';
    case ReplySupplier = 'reply_supplier';
    case RemindQuote = 'remind_quote';
    case RemindClarification = 'remind_clarification';
    case RemindPayment = 'remind_payment';
    case RemindSupplier = 'remind_supplier';
    case WaitClient = 'wait_client';
    case WaitSupplier = 'wait_supplier';
    case ClosePaid = 'close_paid';
    case CloseRefused = 'close_refused';
    case CloseNoOffer = 'close_no_offer';
    case CloseSilent = 'close_silent';
    case CloseNotRequest = 'close_not_request';
    case NotVisible = 'not_visible';

    public function label(): string
    {
        return match ($this) {
            self::Reply => 'Ответить клиенту',
            self::Invoice => 'Выставить счёт',
            self::FixDocument => 'Исправить КП или счёт',
            self::CheckItems => 'Проверить позиции и подбор',
            self::Quote => 'Подготовить КП',
            self::ChooseSupplier => 'Выбрать поставщика и актуализировать цену',
            self::AskPrice => 'Запросить цену у поставщиков',
            self::AskMore => 'Дозапросить поставщиков',
            self::Identify => 'Опознать позицию',
            self::AskClient => 'Запросить данные у клиента',
            self::Promise => 'Выполнить обещание клиенту',
            self::ReplySupplier => 'Ответить поставщику',
            self::RemindQuote => 'Напомнить клиенту о КП',
            self::RemindClarification => 'Напомнить про уточнение',
            self::RemindPayment => 'Напомнить об оплате',
            self::RemindSupplier => 'Напомнить поставщику',
            self::WaitClient => 'Ждать клиента',
            self::WaitSupplier => 'Ждать поставщика',
            self::ClosePaid => 'Закрыть: оплачено',
            self::CloseRefused => 'Закрыть: клиент отказался',
            self::CloseNoOffer => 'Закрыть: не можем предложить',
            self::CloseSilent => 'Закрыть: клиент молчит',
            self::CloseNotRequest => 'Закрыть: не заявка',
            self::NotVisible => 'Проверить: не видно',
        };
    }

    /**
     * Выбор верного шага в форме, по группам. «Не видно» — ответ системы и куратора, менеджеру не предлагаем.
     *
     * @return array<string, list<self>>
     */
    public static function groups(): array
    {
        return [
            'Сделать' => [self::Reply, self::Invoice, self::FixDocument, self::CheckItems, self::Quote, self::ChooseSupplier, self::AskPrice,
                self::AskMore, self::Identify, self::AskClient, self::Promise, self::ReplySupplier],
            'Напомнить' => [self::RemindQuote, self::RemindClarification, self::RemindPayment, self::RemindSupplier],
            'Ждать' => [self::WaitClient, self::WaitSupplier],
            'Закрыть' => [self::ClosePaid, self::CloseRefused, self::CloseNoOffer, self::CloseSilent, self::CloseNotRequest],
        ];
    }

    /** Шаг нынешней картины словами — в шаг таблицы; null — в таблице такого нет (отгрузка, сверка оплаты, «ничего»). */
    public static function fromLive(?string $verb): ?self
    {
        $verb = trim((string) $verb);

        return match ($verb) {
            'Исправить счёт', 'Исправить документ' => self::FixDocument,
            'Выбрать поставщика' => self::ChooseSupplier,
            'Решить: дубли позиций' => self::CheckItems,
            'Предложить замену' => self::Reply,
            'Переслать поставщику ответ клиента' => self::ReplySupplier,
            'Спросить клиента (вопрос поставщика)' => self::AskClient,
            'Закрыть заявку' => self::CloseRefused,
            default => collect(self::cases())->first(fn (self $v) => $v->label() === $verb),
        };
    }
}
