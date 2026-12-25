<?php

namespace App\Services\CalendarGift;

use Carbon\CarbonImmutable;

/**
 * Что клиент ответил боту словами: день, когда заберёт календарь, «я приехал», номер счёта. Чистый разбор текста, без базы.
 */
class CalendarAnswerParser
{
    private const MONTHS = ['янв' => 1, 'фев' => 2, 'мар' => 3, 'апр' => 4, 'мая' => 5, 'май' => 5, 'июн' => 6, 'июл' => 7, 'авг' => 8,
        'сен' => 9, 'окт' => 10, 'ноя' => 11, 'дек' => 12];

    private const WEEKDAYS = ['понедельник' => 1, 'вторник' => 2, 'сред' => 3, 'четверг' => 4, 'пятниц' => 5, 'суббот' => 6, 'воскресень' => 7];

    /** Дальше этого срока день не принимаем: опечатка в дате. */
    private const MAX_DAYS_AHEAD = 120;

    /** «сегодня», «завтра», «28.12», «28 декабря», «в понедельник»; не день или день прошёл — null. */
    public static function day(string $text, ?CarbonImmutable $today = null): ?CarbonImmutable
    {
        $today = ($today ?? CarbonImmutable::today(config('app.timezone')))->startOfDay();
        $t = str_replace('ё', 'е', mb_strtolower(trim($text)));

        if (preg_match('/послезавтра/u', $t)) {
            return $today->addDays(2);
        }
        if (preg_match('/завтра/u', $t)) {
            return $today->addDay();
        }
        if (preg_match('/сегодня|сейчас/u', $t)) {
            return $today;
        }

        if (preg_match('/(?<!\d)(\d{1,2})[.\/](\d{1,2})(?:[.\/](\d{4}|\d{2}))?(?!\d)/u', $t, $m)) {
            return self::date((int) $m[1], (int) $m[2], isset($m[3]) ? (int) $m[3] : null, $today);
        }
        if (preg_match('/(?<!\d)(\d{1,2})\s*(?:-?го\s+)?('.implode('|', array_keys(self::MONTHS)).')/u', $t, $m)) {
            return self::date((int) $m[1], self::MONTHS[$m[2]], null, $today);
        }
        foreach (self::WEEKDAYS as $word => $iso) {
            if (str_contains($t, $word)) {
                // «в пятницу», сказанное в пятницу, — следующая: на сегодня говорят «сегодня».
                return $today->addDays((($iso - $today->dayOfWeekIso + 6) % 7) + 1);
            }
        }

        return null;
    }

    /** «Я приехал», «уже на месте», «я у вас» — но не «ещё не приехал» и не «когда приехать». */
    public static function arrived(string $text): bool
    {
        $t = str_replace('ё', 'е', mb_strtolower($text));

        return preg_match('/(?<!не )(?<!\p{L})(?:приехали?|подъехали?|пришли|пришел|пришла)(?!\p{L})|(?<!не )на месте(?!\p{L})|(?<!\p{L})я\s+(?:уже\s+)?(?:тут|здесь|у вас)(?!\p{L})/u', $t) === 1;
    }

    /** Номер счёта: «13825», «счёт 13825 от 24.12», «№ 13825». Артикул (M12345), телефон, количество — не номер. */
    public static function invoiceNumber(string $text): ?string
    {
        $t = preg_replace('/(?<!\d)\d{1,2}\.\d{1,2}(?:\.\d{2,4})?(?!\d)/u', ' ', mb_strtolower(trim($text)));
        $number = '(?<![\p{L}\d])(\d{3,6})(?![\d\p{L}])';
        if (preg_match('/^\s*'.$number.'\s*[.!]?\s*(?:от)?\s*(?:г\.?)?\s*$/u', (string) $t, $m)
            || preg_match('/(?:сч[её]т[а-яё]*|№)[^\d]{0,12}?'.$number.'/u', (string) $t, $m)) {
            return ltrim($m[1], '0') ?: null;
        }

        return null;
    }

    private static function date(int $day, int $month, ?int $year, CarbonImmutable $today): ?CarbonImmutable
    {
        $y = match (true) {
            $year === null => $today->year,
            $year < 100 => 2000 + $year,
            default => $year,
        };
        if (! checkdate($month, $day, $y)) {
            return null;
        }
        $date = $today->setDate($y, $month, $day);
        // Год не назвали, а день уже прошёл — это январь следующего.
        if ($year === null && $date->lt($today)) {
            $date = $date->addYear();
        }

        return $date->gte($today) && $date->lte($today->addDays(self::MAX_DAYS_AHEAD)) ? $date : null;
    }
}
