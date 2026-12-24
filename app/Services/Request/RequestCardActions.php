<?php

namespace App\Services\Request;

use App\Enums\RequestStatus as S;

/**
 * Смена статуса из шапки карточки заявки: какой шаг показать кнопкой, а что лежит в меню «Статус».
 * Разрешения — только из RequestStatus::allowedTransitions(); здесь порядок, названия и подтверждения.
 *
 * Действие: label, call (выражение wire:click), confirm|null, title|null, danger.
 */
class RequestCardActions
{
    /** Кнопки рядом с «Ответить»: то, что в этом статусе делают чаще всего (ручные переходы за 30 дней, 24.12.2026). */
    public function next(S $status): array
    {
        $keys = match ($status) {
            S::New => ['quoted'],
            S::Assigned, S::InProgress => ['quoted', 'ball'],
            S::AwaitingClientClarification => ['answered', 'quoted'],
            S::Quoted, S::PartiallyQuoted, S::UnderReview, S::PostponedUntil, S::AwaitingInvoice => ['invoice'],
            S::Invoiced => ['paid'],
            S::Paid => ['won'],
            S::Paused => ['resume'],
            S::ClosedLost => ['reanimate'],
            default => [],
        };

        return $this->pick($keys, $status);
    }

    /** Меню «Статус»: все переходы, которые разрешены отсюда, — и те, что уже стоят кнопками. */
    public function menu(S $status): array
    {
        return $this->pick(['work', 'ball', 'quoted', 'invoice_asked', 'invoice', 'paid', 'pause', 'won', 'lost'], $status);
    }

    private function pick(array $keys, S $status): array
    {
        $out = [];
        foreach ($keys as $key) {
            if ($this->allowed($key, $status)) {
                $out[$key] = $this->action($key, $status) + ['confirm' => null, 'title' => null, 'danger' => false];
            }
        }

        return $out;
    }

    private function allowed(string $key, S $status): bool
    {
        $to = fn (S $target) => $status !== $target && in_array($target, $status->allowedTransitions(), true);

        return match ($key) {
            // «Назначена» и «Новая» переходят в работу сами — открытием карточки.
            'work', 'answered' => $to(S::InProgress) && ! in_array($status, [S::New, S::Assigned], true),
            'ball' => in_array($status, [S::Assigned, S::InProgress], true),
            'quoted' => $to(S::Quoted),
            'invoice_asked' => $to(S::AwaitingInvoice),
            'invoice' => $to(S::Invoiced),
            'paid' => $to(S::Paid),
            'won' => $to(S::ClosedWon),
            'lost' => $to(S::ClosedLost),
            'pause' => $status->canBePaused(),
            'resume' => $status === S::Paused,
            'reanimate' => $status === S::ClosedLost,
        };
    }

    private function action(string $key, S $status): array
    {
        // Возврат из «КП/счёт отправлены» — откат, а не следующий шаг: с подтверждением (M-2026-17866).
        $rollback = in_array($status, [S::Quoted, S::PartiallyQuoted, S::AwaitingInvoice, S::Invoiced], true);

        return match ($key) {
            'work' => ['label' => 'В работе', 'call' => "transitionStatus('in_progress')",
                'confirm' => $rollback ? 'Заявка уйдёт из статуса «'.$status->label().'» в «В работе». Точно?' : null],
            'answered' => ['label' => 'Клиент ответил', 'call' => "transitionStatus('in_progress')", 'title' => 'Вернуть заявку в статус «В работе»'],
            'ball' => ['label' => 'Ждём клиента', 'call' => 'ballToClient',
                'title' => 'Ответа на вопрос, решения по КП или оплаты. Система перечитает последние письма и сама поставит нужный статус и срок'],
            'quoted' => ['label' => 'КП отправлено', 'call' => "transitionStatus('quoted')", 'title' => 'Отметить вручную, если система не заметила отправленное КП'],
            'invoice_asked' => ['label' => 'Клиент запросил счёт', 'call' => "transitionStatus('awaiting_invoice')", 'title' => 'Отметить вручную, если система не заметила просьбу о счёте'],
            'invoice' => ['label' => 'Выставить счёт', 'call' => "\$dispatch('open-issue-invoice-dialog')", 'title' => 'Номер, дата и срок действия счёта'],
            'paid' => ['label' => 'Оплачено', 'call' => "transitionStatus('paid')", 'confirm' => 'Отметить заявку оплаченной?'],
            'won' => ['label' => 'Закрыть: успех', 'call' => "transitionStatus('closed_won')", 'confirm' => 'Закрыть заявку как успешно завершённую?'],
            'lost' => ['label' => 'Закрыть: потеря', 'call' => "\$dispatch('open-close-lost-dialog')", 'title' => 'С выбором причины', 'danger' => true],
            'pause' => ['label' => 'Поставить на паузу', 'call' => "\$dispatch('open-pause-dialog')", 'title' => 'До выбранной даты, потом заявка вернётся сама'],
            'resume' => ['label' => 'Снять с паузы', 'call' => 'resumeFromPause', 'confirm' => 'Снять заявку с паузы прямо сейчас?'],
            'reanimate' => ['label' => 'Реанимировать', 'call' => 'manualReanimate',
                'confirm' => 'Вернуть заявку в работу? Статус сменится на «В работе», менеджер останется тот же.', 'title' => 'Клиент молчал, а потом попросил обновить КП или счёт'],
        };
    }
}
