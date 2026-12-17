<?php

namespace App\Services\Request\Reading;

/**
 * Ответы модели — списком вопросов, которые куратор подтверждает или исправляет по одному, и обратно: исправления →
 * верные ответы (эталон). Вопросы закрытые, поэтому исправление однозначно и сразу годится для проверки правок промпта.
 */
class ReadingQuestions
{
    public const ASKED = ['да' => 'просил', 'нет' => 'не просил', 'прекращена' => 'просил, но уже не нужно', 'не видно' => 'не видно'];

    public const DECISIONS = ['нет' => 'решения ещё нет', 'принял' => 'принял', 'отказался' => 'отказался', 'не видно' => 'не видно'];

    /** Вид нити → как он звучит для куратора и кто должен. */
    public const THREADS = [
        'вопрос клиента' => 'клиент ждёт ответа', 'возражение' => 'клиент возражает', 'просьба о документе' => 'клиент просит документ', 'наше обещание' => 'мы обещали клиенту',
        'вопрос поставщика' => 'поставщик ждёт ответа', 'наш вопрос' => 'ждём ответа клиента', 'обещание клиента' => 'клиент обещал', 'ожидание от поставщика' => 'ждём поставщика',
    ];

    public const DOCS = ['счёт' => 'счёт', 'КП' => 'КП', 'исправить документ' => 'исправить документ', 'другое' => 'другое'];

    /**
     * @return list<array{key: string, group: string, label: string, value: string, says: string, quote: ?string, options: array<string, string>}>
     */
    public static function list(array $answers, array $facts): array
    {
        $out = [];
        $said = [];
        foreach ((array) ($answers['positions'] ?? []) as $p) {
            $said[(int) ($p['n'] ?? 0)] = $p;
        }
        foreach ((array) ($facts['positions'] ?? []) as $p) {
            $s = $said[(int) $p['n']] ?? [];
            $value = self::askedValue($s);
            $why = $value === 'нет' && ! empty($s['why_not']) ? ' — '.$s['why_not'].(! empty($s['dup_of']) ? ' поз. '.$s['dup_of'] : '') : (! empty($s['ended']['how']) ? ' — '.$s['ended']['how'] : '');
            $out[] = ['key' => 'position:'.$p['n'], 'group' => 'Просил ли клиент', 'label' => $p['n'].'. '.$p['name'].($p['active'] ? '' : ' (в заявке неактивна)'), 'value' => $value,
                'says' => (self::ASKED[$value] ?? $value).$why, 'quote' => $s['ended']['quote'] ?? ($s['quote'] ?? null), 'options' => self::ASKED];
        }
        foreach (array_values((array) ($answers['missing'] ?? [])) as $i => $m) {
            $out[] = ['key' => 'missing:'.$i, 'group' => 'Просил ли клиент', 'label' => 'Нет в заявке: '.($m['what'] ?? ''), 'value' => 'да', 'says' => 'просил, а в заявке нет', 'quote' => $m['quote'] ?? null,
                'options' => ['да' => 'просил', 'нет' => 'не просил или уже есть']];
        }
        foreach (array_values((array) ($answers['threads'] ?? [])) as $i => $t) {
            if (! self::isOpen($t) || ! isset(self::THREADS[$t['kind'] ?? ''])) {
                continue;
            }
            $out[] = ['key' => 'thread:'.$i, 'group' => 'Что открыто', 'label' => self::THREADS[$t['kind']].': '.(! empty($t['doc']) ? $t['doc'].' — ' : '').($t['about'] ?? ''), 'value' => 'открыто', 'says' => 'открыто',
                'quote' => $t['quote'] ?? null, 'options' => ['открыто' => 'открыто', 'закрыто' => 'уже закрыто', 'не было' => 'такого не было']];
        }
        $d = (string) ($answers['decision']['value'] ?? 'нет');
        $out[] = ['key' => 'decision', 'group' => 'Решение клиента по нашему предложению', 'label' => 'Решение клиента', 'value' => $d, 'says' => self::DECISIONS[$d] ?? $d, 'quote' => $answers['decision']['quote'] ?? null, 'options' => self::DECISIONS];

        return $out;
    }

    /**
     * Исправления куратора → верные ответы.
     *
     * @param  array<string, string>  $changes  ключ вопроса => верный ответ (только исправленные)
     * @param  list<array{kind: string, doc?: ?string, about: string}>  $added  открытое, чего модель не заметила
     */
    public static function apply(array $answers, array $changes, array $added = []): array
    {
        $positions = [];
        foreach ((array) ($answers['positions'] ?? []) as $p) {
            $positions[(int) ($p['n'] ?? 0)] = $p;
        }
        $threads = array_values((array) ($answers['threads'] ?? []));
        $missing = array_values((array) ($answers['missing'] ?? []));
        foreach ($changes as $key => $value) {
            [$type, $id] = array_pad(explode(':', (string) $key, 2), 2, '');
            if ($type === 'position' && isset(self::ASKED[$value])) {
                $positions[(int) $id] = $value === 'прекращена'
                    ? ['n' => (int) $id, 'asked' => 'да', 'ended' => ['how' => 'клиент снял', 'letter' => null, 'quote' => null]]
                    : ['n' => (int) $id, 'asked' => $value, 'ended' => null];
            } elseif ($type === 'missing' && $value === 'нет') {
                unset($missing[(int) $id]);
            } elseif ($type === 'thread' && isset($threads[(int) $id])) {
                if ($value === 'не было') {
                    unset($threads[(int) $id]);
                } elseif ($value === 'закрыто') {
                    $threads[(int) $id]['closed'] = ['by' => null, 'how' => 'отвечено'];
                }
            } elseif ($type === 'decision' && isset(self::DECISIONS[$value])) {
                $answers['decision'] = ['value' => $value, 'on' => null, 'letter' => null, 'quote' => null];
            }
        }
        foreach ($added as $t) {
            if (isset(self::THREADS[$t['kind'] ?? ''])) {
                $threads[] = ['id' => 'К'.(count($threads) + 1), 'kind' => $t['kind'], 'doc' => isset(self::DOCS[$t['doc'] ?? '']) ? $t['doc'] : null, 'opened' => null,
                    'about' => mb_substr(trim((string) ($t['about'] ?? '')), 0, 300), 'positions' => [], 'quote' => null, 'closed' => null];
            }
        }
        ksort($positions);

        return ['positions' => array_values($positions), 'missing' => array_values($missing), 'threads' => array_values($threads)] + $answers;
    }

    public static function askedValue(array $p): string
    {
        return ! empty($p['ended']) && empty($p['resumed']) ? 'прекращена' : (string) ($p['asked'] ?? 'не видно');
    }

    /** Открытая нить этой заявки — та, что влияет на шаг. */
    public static function isOpen(array $t): bool
    {
        return empty($t['closed']) && empty($t['from_request']) && empty($t['foreign']);
    }

    /**
     * Насколько ответы совпали с эталоном — для проверки правок промпта. Нити сравниваются по видам: слова всегда разные.
     *
     * @return array{positions: array{int, int}, decision: array{int, int}, threads: array{int, int}}  [совпало, всего]
     */
    public static function score(array $answers, array $gold, array $facts): array
    {
        $asked = function (array $a): array {
            $out = [];
            foreach ((array) ($a['positions'] ?? []) as $p) {
                $out[(int) ($p['n'] ?? 0)] = self::askedValue($p);
            }

            return $out;
        };
        $kinds = function (array $a): array {
            $k = array_values(array_unique(array_map(fn ($t) => (string) $t['kind'], array_filter((array) ($a['threads'] ?? []), fn ($t) => self::isOpen($t) && isset(self::THREADS[$t['kind'] ?? ''])))));
            sort($k);

            return $k;
        };
        $a = $asked($answers);
        $g = $asked($gold);
        $ns = array_map(fn ($p) => (int) $p['n'], (array) ($facts['positions'] ?? []));

        return [
            'positions' => [count(array_filter($ns, fn ($n) => ($a[$n] ?? null) === ($g[$n] ?? null))), count($ns)],
            'decision' => [(int) (($answers['decision']['value'] ?? 'нет') === ($gold['decision']['value'] ?? 'нет')), 1],
            'threads' => [(int) ($kinds($answers) === $kinds($gold)), 1],
        ];
    }
}
