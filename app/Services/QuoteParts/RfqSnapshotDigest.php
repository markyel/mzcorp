<?php

namespace App\Services\QuoteParts;

/**
 * Снимок запроса QuoteParts без текстов — для «Актуализации цен», где в памяти сразу все запросы окна.
 *
 * Полные снимки 2 860 запросов (тексты писем, предложения, вложения) занимали в разобранном виде ~140 МБ, и
 * страница падала по памяти при открытии переписки (24.12.2026, M33034). Сводке нужны строки со статусами,
 * даты и число писем; сама переписка читается из полного снимка одного запроса.
 */
class RfqSnapshotDigest
{
    /** Поля поставщика в запросе: спросили, ответил, напоминали. */
    private const SUPPLIER = ['external_id' => 1, 'sent' => 1, 'sent_at' => 1, 'answered_at' => 1, 'last_reply_at' => 1, 'reminders_sent' => 1, 'last_reminder_at' => 1];

    /** Поля строки запроса, которые читает сводка (предложения она берёт из quoteparts_offers). */
    private const LINE = ['code' => 1, 'name' => 1, 'status' => 1, 'decline_reason' => 1, 'postponed_until' => 1, 'postpone_note' => 1, 'candidates' => 1];

    /** Письма: направление, автоответ и время — по ним считаются уточнения. */
    private const MESSAGE = ['direction' => 1, 'auto' => 1, 'at' => 1];

    /**
     * @param  array<string, mixed>|null  $snapshot
     * @return array{suppliers: list<array<string, mixed>>}
     */
    public static function of(?array $snapshot): array
    {
        $suppliers = [];
        foreach ((array) ($snapshot['suppliers'] ?? []) as $s) {
            $s['lines'] = array_map(fn ($l) => array_filter(array_intersect_key((array) $l, self::LINE), fn ($v) => $v !== null && $v !== []), array_values((array) ($s['lines'] ?? [])));
            $s['thread'] = array_map(fn ($m) => array_intersect_key((array) $m, self::MESSAGE), array_values((array) ($s['thread'] ?? [])));
            // Из наших писем нужно только их число.
            $s['letters'] = array_fill(0, count((array) ($s['letters'] ?? [])), 1);
            $suppliers[] = array_filter(array_intersect_key($s, self::SUPPLIER), fn ($v) => $v !== null)
                + ['lines' => $s['lines'], 'thread' => $s['thread'], 'letters' => $s['letters']];
        }

        return ['suppliers' => $suppliers];
    }
}
