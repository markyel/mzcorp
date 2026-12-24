<?php

namespace App\Services\Request;

use App\Enums\RequestStatus as S;

/**
 * Смена статуса из шапки карточки заявки: частое — кнопками, остальное — в меню «Сменить статус».
 *
 * Разложено по нажатиям менеджеров за 60 дней (24.12.2026): КП отправлено 953, потеря 868, ждём клиента 176,
 * успех 43 (из них 26 — после счёта), вернуть в работу 36, пауза 3, оплачено 1. «Клиент запросил счёт» (2)
 * убрана совсем: менеджер просто присылает счёт. Счёт вручную — на вкладке «Счета».
 * Разрешения — только из RequestStatus::allowedTransitions().
 *
 * Действие: label, icon (x-action-icon), tone (ok | bad | info | calm | ''), call (выражение wire:click), confirm|null, title|null.
 */
class RequestCardActions
{
    private const ALL = ['resume', 'reanimate', 'answered', 'quoted', 'ball', 'work', 'paid', 'won', 'pause', 'lost'];

    /** Кнопки, которые видны сразу. */
    public function buttons(S $status): array
    {
        return $this->pick($this->frequent($status), $status);
    }

    /** Меню «Сменить статус»: всё разрешённое, чего нет среди кнопок. */
    public function menu(S $status): array
    {
        return $this->pick(array_diff(self::ALL, $this->frequent($status)), $status);
    }

    private function frequent(S $status): array
    {
        return match ($status) {
            // После счёта сделку закрывают в обе стороны одинаково часто.
            S::Invoiced, S::Paid => ['won', 'lost'],
            // Клиент уже согласился: «КП отправлено» здесь — откат на новое КП, а не следующий шаг.
            // Отложена — всегда после КП: за 60 дней «КП отправлено» здесь не нажали ни разу.
            S::AwaitingInvoice, S::PostponedUntil => ['lost'],
            default => ['resume', 'reanimate', 'answered', 'quoted', 'ball', 'lost'],
        };
    }

    private function pick(array $keys, S $status): array
    {
        $out = [];
        foreach ($keys as $key) {
            if ($this->allowed($key, $status)) {
                $out[$key] = $this->action($key, $status) + ['confirm' => null, 'title' => null];
            }
        }

        return $out;
    }

    private function allowed(string $key, S $status): bool
    {
        $to = fn (S $target) => $status !== $target && in_array($target, $status->allowedTransitions(), true);

        return match ($key) {
            // «Назначена» и «Новая» переходят в работу сами — открытием карточки.
            'work' => $to(S::InProgress) && ! in_array($status, [S::New, S::Assigned, S::AwaitingClientClarification, S::ClosedLost, S::Paused], true),
            'answered' => $status === S::AwaitingClientClarification,
            'ball' => in_array($status, [S::Assigned, S::InProgress], true),
            'quoted' => $to(S::Quoted),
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
            'work' => ['label' => 'Вернуть в работу', 'icon' => 'back', 'tone' => '', 'call' => "transitionStatus('in_progress')",
                'confirm' => $rollback ? 'Заявка уйдёт из статуса «'.$status->label().'» в «В работе». Точно?' : null],
            'answered' => ['label' => 'Клиент ответил', 'icon' => 'chat', 'tone' => 'info', 'call' => "transitionStatus('in_progress')", 'title' => 'Вернуть заявку в статус «В работе»'],
            'ball' => ['label' => 'Ждём клиента', 'icon' => 'hourglass', 'tone' => 'info', 'call' => 'ballToClient',
                'title' => 'Ответа на вопрос, решения по КП или оплаты. Система перечитает последние письма и сама поставит нужный статус и срок'],
            'quoted' => ['label' => 'КП отправлено', 'icon' => 'send', 'tone' => 'ok', 'call' => "transitionStatus('quoted')", 'title' => 'Отметить вручную, если система не заметила отправленное КП'],
            'paid' => ['label' => 'Оплачено', 'icon' => 'money', 'tone' => 'ok', 'call' => "transitionStatus('paid')", 'confirm' => 'Отметить заявку оплаченной?'],
            'won' => ['label' => 'Закрыть: успех', 'icon' => 'check', 'tone' => 'ok', 'call' => "transitionStatus('closed_won')", 'confirm' => 'Закрыть заявку как успешно завершённую?'],
            'lost' => ['label' => 'Закрыть: потеря', 'icon' => 'cross', 'tone' => 'bad', 'call' => "\$dispatch('open-close-lost-dialog')", 'title' => 'С выбором причины'],
            'pause' => ['label' => 'Поставить на паузу', 'icon' => 'pause', 'tone' => 'calm', 'call' => "\$dispatch('open-pause-dialog')", 'title' => 'До выбранной даты, потом заявка вернётся сама'],
            'resume' => ['label' => 'Снять с паузы', 'icon' => 'play', 'tone' => 'calm', 'call' => 'resumeFromPause', 'confirm' => 'Снять заявку с паузы прямо сейчас?'],
            'reanimate' => ['label' => 'Реанимировать', 'icon' => 'back', 'tone' => 'info', 'call' => 'manualReanimate',
                'confirm' => 'Вернуть заявку в работу? Статус сменится на «В работе», менеджер останется тот же.', 'title' => 'Клиент молчал, а потом попросил обновить КП или счёт'],
        };
    }
}
