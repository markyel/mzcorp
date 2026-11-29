<?php

namespace App\Services\Request\Picture;

/**
 * Что изменилось между двумя сборками картины — события истории (request_picture_events). Ловит и то, что система
 * сама не журналирует: менеджер убрал дубли, поправил количество или название, позиция дошла от «ждём цену» до КП,
 * закрылся долг «мы должны КП». Письма, документы и статусы и так есть в хронике — здесь их нет.
 */
class RequestPictureDiff
{
    /** @return list<array{kind: string, text: string, payload: array}> */
    public static function events(array $old, array $new): array
    {
        $out = [];
        $oldPos = collect($old['positions'] ?? [])->keyBy('id');
        $newPos = collect($new['positions'] ?? [])->keyBy('id');
        $label = fn (array $p) => 'позиция '.$p['n'].' «'.mb_substr((string) $p['name'], 0, 60).'»';

        // Картина собрана раньше разбора письма (заявка только создана) — одно событие «разобрано», не по строке на позицию.
        if ($oldPos->isEmpty() && $newPos->isNotEmpty()) {
            $out[] = self::event('positions_parsed', 'разобраны позиции заявки: '.$newPos->where('active', true)->count(), []);
        }
        foreach ($newPos as $id => $p) {
            $was = $oldPos[$id] ?? null;
            if ($was === null) {
                // «Добавлена позже» (письмо клиента, менеджер, чат, объединение) хроника уже показывает из базы.
                if ($oldPos->isNotEmpty() && ! $p['added_later']) {
                    $out[] = self::event('position_added', 'добавлена '.$label($p).' — '.$p['origin']['text'], ['position' => $p['n']]);
                }

                continue;
            }
            if ($was['active'] && ! $p['active']) {
                $dup = collect($was['flags'] ?? [])->first(fn ($f) => str_starts_with($f, 'похоже на дубль'));
                $out[] = self::event('position_removed', 'убрана '.$label($p).($dup ? ' ('.$dup.')' : ''), ['position' => $p['n']]);

                continue;
            }
            if (! $was['active'] && $p['active']) {
                $out[] = self::event('position_restored', 'возвращена '.$label($p), ['position' => $p['n']]);
            }
            if (! $p['active']) {
                continue;
            }
            if (abs((float) $was['qty'] - (float) $p['qty']) > 0.001) {
                $out[] = self::event('position_qty', 'поз. '.$p['n'].': количество '.self::num($was['qty']).' → '.self::num($p['qty']).' '.$p['unit'],
                    ['position' => $p['n'], 'from' => $was['qty'], 'to' => $p['qty']]);
            }
            if (trim((string) $was['name']) !== trim((string) $p['name'])) {
                $out[] = self::event('position_name', 'поз. '.$p['n'].': название «'.mb_substr((string) $was['name'], 0, 60).'» → «'.mb_substr((string) $p['name'], 0, 60).'»', ['position' => $p['n']]);
            }
            $sku = fn ($x) => $x['catalog']['sku'] ?? null;
            if ($sku($was) !== $sku($p)) {
                $out[] = self::event('position_catalog', 'поз. '.$p['n'].': '.match (true) {
                    $sku($was) === null => 'подобрана '.$sku($p),
                    $sku($p) === null => 'снята карточка '.$sku($was),
                    default => 'карточка '.$sku($was).' → '.$sku($p),
                }, ['position' => $p['n'], 'from' => $sku($was), 'to' => $sku($p)]);
            }
            if ($was['state'] !== $p['state']) {
                $out[] = self::event('position_state', 'поз. '.$p['n'].': '.$was['state_label'].' → '.$p['state_label'], ['position' => $p['n'], 'from' => $was['state'], 'to' => $p['state']]);
            }
        }
        foreach ($oldPos as $id => $p) {
            if (! $newPos->has($id)) {
                $out[] = self::event('position_deleted', 'удалена '.$label($p), ['position' => $p['n']]);
            }
        }

        $party = ['we' => 'мы должны', 'client' => 'клиент должен', 'supplier' => 'поставщик должен'];
        $owedText = fn (array $o) => ($party[$o['who']] ?? $o['who']).': '.$o['what'];
        $oldOwed = collect($old['owed'] ?? [])->keyBy('key');
        $newOwed = collect($new['owed'] ?? [])->keyBy('key');
        foreach ($newOwed as $key => $o) {
            $was = $oldOwed[$key] ?? null;
            if ($was === null) {
                $out[] = self::event('owed_opened', $owedText($o), ['key' => $key]);
            } elseif ($was['what'] !== $o['what'] && ! str_starts_with((string) $key, 'ai:')) {
                // Долги из разбора переписки: модель при новом письме пересказывает старый вопрос другими словами — не событие.
                $out[] = self::event('owed_changed', $owedText($was).' → '.$o['what'], ['key' => $key]);
            }
        }
        foreach ($oldOwed as $key => $o) {
            if (! $newOwed->has($key)) {
                $out[] = self::event('owed_closed', 'закрыто — '.$owedText($o), ['key' => $key]);
            }
        }

        $oldD = (array) ($old['discrepancies'] ?? []);
        $newD = (array) ($new['discrepancies'] ?? []);
        foreach (array_diff($newD, $oldD) as $d) {
            $out[] = self::event('discrepancy', 'расхождение: '.$d, []);
        }
        foreach (array_diff($oldD, $newD) as $d) {
            $out[] = self::event('discrepancy_resolved', 'снято расхождение: '.$d, []);
        }

        return $out;
    }

    private static function event(string $kind, string $text, array $payload): array
    {
        return ['kind' => $kind, 'text' => mb_substr($text, 0, 500), 'payload' => $payload];
    }

    private static function num(mixed $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
    }
}
