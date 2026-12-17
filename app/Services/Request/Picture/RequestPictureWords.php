<?php

namespace App\Services\Request\Picture;

/**
 * Слова картины для менеджера — «Сводка» и основание «Рекомендуемого шага». Без служебных ключей и стрелок: кто, что,
 * по каким позициям (номер и название), с какого момента. Внутренние формулировки картины («КП по позициям 1, 2 — 1 —
 * подобрана в каталоге, КП нет; 2 — …») ставили в ступор (30.11.2026).
 */
class RequestPictureWords
{
    private const PARTY = ['we' => 'Мы', 'client' => 'Клиент', 'supplier' => 'Поставщик'];

    /** Позиция коротко: «2 — Шкив зубчатый электродвигателя». */
    public static function position(array $picture, int $n, int $limit = 45): string
    {
        $p = collect($picture['positions'] ?? [])->firstWhere('n', $n);
        $name = trim((string) ($p['name'] ?? ''));

        return $n.($name !== '' ? ' — '.self::cut($name, $limit) : '');
    }

    /** Несколько позиций: до трёх с названиями, остальные — числом. */
    public static function positions(array $picture, array $ns, int $limit = 45): string
    {
        $ns = array_values(array_map('intval', $ns));
        $shown = array_map(fn ($n) => self::position($picture, $n, $limit), array_slice($ns, 0, 3));

        return implode('; ', $shown).(count($ns) > 3 ? ' и ещё '.self::count(count($ns) - 3) : '');
    }

    /** @return array{who: string, text: string} строка «Должны»: кто и что, простыми словами */
    public static function owed(array $o, array $picture): array
    {
        $key = (string) $o['key'];
        $what = (string) $o['what'];
        $ps = array_map('intval', (array) ($o['positions'] ?? []));
        $text = match (true) {
            $key === 'quote' => 'КП: '.self::positions($picture, $ps),
            $key === 'identify' => 'опознать: '.self::positions($picture, $ps),
            $key === 'choose' => 'выбрать поставщика и актуализировать цену: '.self::positions($picture, $ps),
            $key === 'price' => 'запросить цену у поставщиков: '.self::positions($picture, $ps),
            $key === 'more' => 'дозапросить поставщиков: '.self::positions($picture, $ps),
            $key === 'no_offer' => 'ответить «не можем предложить»: '.self::positions($picture, $ps),
            $key === 'check' => $ps === [] ? 'завести позиции: из письма не заведено ни одной' : 'проверить позиции и подбор: '.self::positions($picture, $ps),
            $key === 'reply:client' => 'ответить на письмо клиента',
            $key === 'clarification' => 'ответы на наши уточняющие вопросы',
            str_starts_with($key, 'ai:q:') && $o['who'] === 'client' => 'ответ на наш вопрос «'.self::after($what, 'ответ на наш вопрос:').'»'.($ps === [] ? '' : (count($ps) > 4 ? ' ('.self::count(count($ps)).')' : ' (поз. '.implode(', ', $ps).')')),
            str_starts_with($key, 'ai:q:') && $o['who'] === 'we' && $o['to'] === 'client' => 'ответить на вопрос клиента «'.self::after($what, 'ответ на вопрос клиента:').'»',
            str_starts_with($key, 'ai:q:') && $o['who'] === 'we' => 'ответить поставщику на «'.self::after($what, 'ответ поставщику:').'»',
            default => $what,
        };

        return ['who' => self::PARTY[$o['who']] ?? (string) $o['who'], 'text' => self::upper($text)];
    }

    /**
     * Основание шага по позициям — по этапам, строками: что готово к КП, что опознать и чего не хватает, о чём ждём
     * клиента и поставщика.
     */
    /**
     * «Проверить позиции и подбор»: по позиции — что написал клиент и к какой карточке система привязала, чтобы ошибку
     * подбора было видно сразу («1 — Плата FSR2 [M04489] → M04489 «Плата FSR2 …»», «2 — Поручень … → не подобрано»).
     */
    public static function checkBasis(array $picture): string
    {
        $active = collect($picture['positions'] ?? [])->where('active', true)->values();
        if ($active->isEmpty()) {
            return 'Позиции не заведены: проверьте письмо клиента и заведите их вручную.';
        }
        $lines = $active->take(6)->map(function ($p) {
            $client = \Illuminate\Support\Str::limit(trim((string) $p['name']), 45, '…', true).(trim((string) ($p['article'] ?? '')) !== '' ? ' ['.\Illuminate\Support\Str::limit((string) $p['article'], 25, '…', true).']' : '');
            $card = ($p['catalog']['sku'] ?? null) ? $p['catalog']['sku'].' «'.\Illuminate\Support\Str::limit((string) ($p['catalog']['name'] ?? ''), 45, '…', true).'»' : 'не подобрано';

            return $p['n'].' — '.$client.' → '.$card;
        });

        return 'Проверьте, всё ли заведено из письма и верно ли подобрано:'."\n".$lines->implode("\n")
            .($active->count() > 6 ? "\n".'и ещё '.self::count($active->count() - 6) : '');
    }

    /**
     * Основание по позициям. $only — строки одного действия (quote / identify / choose / price / more / no_offer): у каждого
     * действия заявки своё основание и своя кнопка (01.12.2026: «КП, запросить цену, опознать» были одним шагом, и
     * сделав одно, остальное упускали). Без $only — всё, и ожидание (шаг «Ждать поставщика»).
     */
    public static function positionsBasis(array $picture, ?string $only = null): string
    {
        $owed = collect($picture['owed'] ?? []);
        $lines = [];
        $want = fn (string $k) => $only === null || $only === $k;
        if ($want('quote') && $q = $owed->firstWhere('key', 'quote')) {
            $lines[] = 'Готово к КП: '.self::positions($picture, $q['positions']);
        }
        if ($want('identify') && $i = $owed->firstWhere('key', 'identify')) {
            $byN = collect($picture['positions'] ?? [])->keyBy('n');
            $lines[] = 'Опознать: '.implode('; ', array_map(fn ($n) => self::position($picture, (int) $n).' ('.self::need((array) ($byN[$n] ?? [])).')', array_slice((array) $i['positions'], 0, 3)))
                .(count((array) $i['positions']) > 3 ? ' и ещё '.self::count(count((array) $i['positions']) - 3) : '');
        }
        foreach ($only !== null ? [] : $owed->filter(fn ($o) => str_starts_with((string) $o['key'], 'ai:q:') && $o['who'] === 'client' && ! empty($o['positions'])) as $o) {
            $lines[] = 'Ждём клиента: '.self::positions($picture, $o['positions'], 35).' — «'.self::after((string) $o['what'], 'ответ на наш вопрос:').'», спросили '.RequestPictureBuilder::human($o['since']);
        }
        $byState = fn (array $states) => collect($picture['positions'] ?? [])->where('active', true)->whereIn('state', $states)->values();
        foreach ([['choose', 'Выбрать поставщика и актуализировать цену'], ['price', 'Запросить цену у поставщиков']] as [$k, $title]) {
            if ($want($k) && $x = $owed->firstWhere('key', $k)) {
                $lines[] = $title.': '.self::positions($picture, $x['positions']);
            }
        }
        // Срок сбора вышел без цены: «Дозапросить поставщиков: 1 — Микровыключатель… (ответили 0 из 1, срок вышел 20.11)».
        foreach ($want('more') ? $byState(['ask_more'])->reject(fn ($p) => $p['no_offer'] ?? false) : [] as $p) {
            $label = (string) preg_replace('/^цен нет: /u', '', (string) $p['state_label']);
            $label = (string) preg_replace('/ — дозапросить поставщиков(?: \((.+)\))?$/u', '; $1', $label);
            $lines[] = 'Дозапросить поставщиков: '.self::position($picture, (int) $p['n'], 35).' ('.rtrim($label, '; ').')';
        }
        foreach ($want('no_offer') ? $byState(['ask_more'])->filter(fn ($p) => $p['no_offer'] ?? false) : [] as $p) {
            $lines[] = 'Не можем предложить: '.self::position($picture, (int) $p['n'], 35).' ('.preg_replace('/^цен нет: | — не можем предложить$/u', '', (string) $p['state_label']).')';
        }
        $waiting = $byState(['waiting_supplier']);
        if ($only === null && $waiting->isNotEmpty()) {
            $lines[] = 'Собираем цены: '.$waiting->take(3)->map(fn ($p) => self::position($picture, (int) $p['n'], 35)
                .(str_starts_with((string) $p['state_label'], 'собираем цены: ') ? ' ('.mb_substr((string) $p['state_label'], 15).')' : ''))->implode('; ')
                .($waiting->count() > 3 ? ' и ещё '.self::count($waiting->count() - 3) : '');
        }

        return implode("\n", $lines);
    }

    /** Чего не хватает, чтобы опознать позицию. */
    private static function need(array $p): string
    {
        $missing = (array) ($p['identification']['missing'] ?? []);
        if (trim((string) ($p['article'] ?? '')) === '' && $missing !== []) {
            return 'нужны: '.mb_strtolower(implode(', ', array_slice($missing, 0, 3)));
        }

        return trim((string) ($p['article'] ?? '')) !== '' ? 'есть артикул — запросить цену у поставщиков' : 'подобрать по описанию';
    }

    /** «16 позиций». */
    private static function count(int $n): string
    {
        $w = $n % 10 === 1 && $n % 100 !== 11 ? 'позиция' : (in_array($n % 10, [2, 3, 4], true) && ! in_array($n % 100, [12, 13, 14], true) ? 'позиции' : 'позиций');

        return $n.' '.$w;
    }

    private static function after(string $s, string $prefix): string
    {
        return trim(str_starts_with($s, $prefix) ? mb_substr($s, mb_strlen($prefix)) : $s, " .\t");
    }

    private static function upper(string $s): string
    {
        return mb_strtoupper(mb_substr($s, 0, 1)).mb_substr($s, 1);
    }

    private static function cut(string $s, int $limit): string
    {
        return mb_strlen($s) > $limit ? rtrim(mb_substr($s, 0, $limit - 1)).'…' : $s;
    }
}
