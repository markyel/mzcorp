<?php

namespace App\Enums;

/** Почему шаг неверный — закрытый выбор менеджера и куратора. У причины есть слой по умолчанию, куратор может уточнить. */
enum StepWrongReason: string
{
    case ItemExtra = 'item_extra';
    case AlreadyAnswered = 'already_answered';
    case ClientAskedOther = 'client_asked_other';
    case OutsideMail = 'outside_mail';
    case AlreadyDone = 'already_done';
    case DataWrong = 'data_wrong';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::ItemExtra => 'позиция лишняя или дубль',
            self::AlreadyAnswered => 'вопрос уже отвечен',
            self::ClientAskedOther => 'клиент просил другое',
            self::OutsideMail => 'было по телефону или в мессенджере',
            self::AlreadyDone => 'это уже сделано',
            self::DataWrong => 'статус, сумма или письмо неверные',
            self::Other => 'другое',
        };
    }

    public function layer(): ?StepLayer
    {
        return match ($this) {
            self::ItemExtra, self::AlreadyAnswered, self::ClientAskedOther => StepLayer::Reading,
            self::OutsideMail, self::AlreadyDone, self::DataWrong => StepLayer::Fact,
            self::Other => null,
        };
    }
}
