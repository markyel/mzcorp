<?php

namespace App\Services\Request;

use Illuminate\Support\Collection;

/**
 * Запись «уточнения» позиции (Request->pending_clarifications): что в ней нового для позиции и что даст «Применить».
 *
 * Разбор 423 записей (29.11.2026): половина — пустышки (клиент процитировал позицию, нового ни артикула, ни бренда,
 * ни названия) — «Применить» не меняет ничего, их не храним. Изменённое клиентом количество («M00398 — 4 шт» при 2 в
 * заявке) раньше терялось: позиция отсеивалась как повтор того же артикула — теперь это запись с new_qty.
 */
class ClarificationEntry
{
    /** Что изменит «Применить»: name / article (новые коды) / brand / qty — пусто, если ничего. */
    public static function changes(array $entry, object $target): array
    {
        $out = [];
        $name = trim((string) ($entry['refined_name'] ?? ''));
        if ($name !== '' && self::flat($name) !== self::flat((string) ($target->parsed_name ?? ''))) {
            $out['name'] = $name;
        }
        $have = self::flat((string) ($target->parsed_article ?? ''));
        $codes = array_values(array_filter(
            array_map('trim', preg_split('/[,;]+/u', (string) ($entry['additional_article'] ?? '')) ?: []),
            fn ($c) => $c !== '' && ($have === '' || ! str_contains($have, self::flat($c))),
        ));
        if ($codes !== []) {
            $out['article'] = implode(', ', $codes);
        }
        $brand = trim((string) ($entry['additional_brand'] ?? ''));
        if ($brand !== '' && trim((string) ($target->parsed_brand ?? '')) === '') {
            $out['brand'] = $brand;
        }
        $qty = $entry['new_qty'] ?? null;
        if (is_numeric($qty) && abs((float) $qty - (float) ($target->parsed_qty ?? 0)) > 0.001) {
            $out['qty'] = (float) $qty;
        }

        return $out;
    }

    public static function isNoOp(array $entry, object $target): bool
    {
        return self::changes($entry, $target) === [];
    }

    /**
     * Позиции ответа, отсеянные как повтор имеющегося артикула, но с явно другим количеством → записи new_qty.
     * Явное — больше 1: «1» парсер ставит, когда количества в письме нет. Неоднозначно (артикул у двух позиций) или
     * другая единица — пропускаем.
     *
     * @param  list<array<string, mixed>>  $repeats
     * @return list<array<string, mixed>>
     */
    public static function qtyChanges(array $repeats, Collection $existing, int $sourceEmailMessageId): array
    {
        $out = [];
        foreach ($repeats as $item) {
            $qty = (float) ($item['qty'] ?? 1);
            if ($qty <= 1) {
                continue;
            }
            $codes = self::codes((string) ($item['article'] ?? ''));
            if ($codes === []) {
                continue;
            }
            $matches = $existing->filter(fn ($e) => $e->is_active && array_intersect($codes, self::codes((string) $e->parsed_article)) !== [])->values();
            if ($matches->count() !== 1) {
                continue;
            }
            $target = $matches->first();
            if (abs($qty - (float) $target->parsed_qty) <= 0.001 || self::unit($item['unit'] ?? null) !== self::unit($target->parsed_unit)) {
                continue;
            }
            $key = $target->position.'|'.$qty;
            $out[$key] = [
                'id' => 'clr_'.substr(bin2hex(random_bytes(8)), 0, 12),
                'source_email_message_id' => $sourceEmailMessageId,
                'target_position' => (int) $target->position,
                'additional_article' => null,
                'additional_brand' => null,
                'refined_name' => null,
                'new_qty' => $qty,
                'confidence' => 'low',
                'reasoning' => sprintf('В письме клиента — %s %s, в заявке — %s. Клиент изменил количество — примените; дозаказывает сверх — добавьте позицию вручную.',
                    self::num($qty), (string) ($target->parsed_unit ?: 'шт.'), self::num((float) $target->parsed_qty)),
                'created_at' => now()->toIso8601String(),
            ];
        }

        return array_values($out);
    }

    /** Та же запись (письмо, позиция, количество) уже ждёт решения — повторный разбор письма не плодит её. */
    public static function alreadyPending(array $entry, array $pending): bool
    {
        foreach ($pending as $p) {
            if (is_array($p) && isset($p['new_qty'], $entry['new_qty'])
                && ($p['source_email_message_id'] ?? null) === ($entry['source_email_message_id'] ?? null)
                && (int) ($p['target_position'] ?? 0) === (int) ($entry['target_position'] ?? 0)
                && abs((float) $p['new_qty'] - (float) $entry['new_qty']) <= 0.001) {
                return true;
            }
        }

        return false;
    }

    public static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
    }

    /** @return list<string> */
    private static function codes(string $article): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn ($c) => self::flat($c), preg_split('/[,;\/]+/u', $article) ?: []),
            fn ($c) => mb_strlen($c) >= 4,
        )));
    }

    private static function flat(string $s): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtoupper(trim($s)));
    }

    private static function unit(?string $u): string
    {
        $u = mb_strtolower(trim((string) $u, " .\t"));

        return $u === '' || $u === 'штук' || $u === 'pcs' ? 'шт' : $u;
    }
}
