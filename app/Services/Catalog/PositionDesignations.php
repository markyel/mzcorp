<?php

namespace App\Services\Catalog;

/**
 * Разбор названия позиции или карточки на значимые обозначения — до поиска по каталогу. «Кнопка, символ 0, 24В» —
 * это тип «кнопка», надпись «0», напряжение 24 В; «Реле времени Omron H3Y-4-C 24VDC» — тип «реле», код H3Y-4-C,
 * 24 В. Общая похожесть названий такие вещи не различает: кнопки «0» и «2» для неё почти одинаковы.
 *
 * Чистый разбор текста, без базы. Одинаковый для клиента и для каталога, чтобы сравнивать одно с одним.
 */
final class PositionDesignations
{
    /** Короче — номиналы и обрывки («V3», «D56»), а не обозначения модели. */
    public const MIN_CODE = 4;

    /** Напряжения одной сети: в каталоге 230 В, клиент пишет 220 В. */
    private const VOLT_SAME = [[220, 230, 240], [380, 400, 415], [110, 115, 120, 125], [24, 25], [48, 50], [12, 13]];

    /** Число с единицей измерения, марка стандарта, резьба, размер — не код модели. */
    private const NOT_CODE = '/^(?:\d+(?:[.,]\d+)?\s*(?:ОБ|OБ|КМ|М|M)\/\S+|\d+[\/\-]\d+(?:В|V|B|А|A|Ч|VAC|VDC)?|S\d-\d+%?|\d+%|[DLHBWSVUIPNRMØ∅]?=?\d+(?:[.,]\d+)?(?:[X*Х]\d+(?:[.,]\d+)?)*(?:ММ|MM|СМ|CM|М|M|М\/С|M\/S|В|V|B|VAC|VDC|ВAC|ВDC|BAC|BDC|AC|DC|А|A|МА|MA|КВТ|KBT|KW|ВТ|BT|W|ГЦ|HZ|ОБ|НМ|NM|ОМ|КОМ|МКФ|AH|АЧ|ШТ|ЗВ|Г|КГ|KG|КН|KN|N|H|Н|°|ГР|Р|P|P\.)?|IP\d{2}|EN\d+(?:-\d+)?|DIN\d*|ГОСТ\S*|ТУ\S*|RAL\d*|\d+(?:НО|НЗ|HO|H3|NO|NC|ПК|SPDT)(?:\+\d+(?:НО|НЗ|HO|H3|NO|NC))?|\d+[- ]?(?:Й|Я|Е|ГО|ХX|ТИ|МИ|X|Х))$/u';

    /**
     * @param  list<string>  $codes  обозначения модели целиком: H3Y4C, DHG161
     * @param  list<string>  $joined  склейки соседних слов («TP1 D18 10» → TP1D1810): код, только если нашёлся в каталоге
     * @param  list<int>  $volts
     * @param  array<string, int>  $contacts  no / nc => число
     * @param  list<string>  $label  надпись или символ кнопки
     * @param  list<string>  $mm  числа с «мм» и размеры D=, L=, H=
     * @param  list<string>  $power  мощность, кВт
     * @param  list<string>  $speed  скорость, м/с
     * @param  list<string>  $direction  ВВЕРХ / ВНИЗ не у кнопок («клапан движения вниз»)
     * @param  list<string>  $numbers  все числа названия
     * @param  list<string>  $words  основы значимых слов
     * @param  ?string  $head  что это за деталь: основа первого существительного («Шкив ограничителя скорости» → шкив)
     */
    private function __construct(
        public readonly array $codes,
        public readonly array $joined,
        public readonly array $volts,
        public readonly array $contacts,
        public readonly array $label,
        public readonly array $side,
        public readonly array $color,
        public readonly array $mm,
        public readonly array $power,
        public readonly array $speed,
        public readonly array $direction,
        public readonly array $numbers,
        public readonly array $words,
        public readonly ?string $head,
    ) {}

    public static function of(string $name, ?string $article = null, bool $catalogName = false): self
    {
        $text = str_replace(['ё', 'Ё'], ['е', 'Е'], trim($name));
        $all = trim($text.' '.(string) $article);
        $features = CatalogSiblingService::features($text, $catalogName);
        [$codes, $joined] = self::codes($text, (string) $article);

        return new self(
            codes: $codes,
            joined: $joined,
            volts: self::volts($all),
            contacts: self::contacts($all),
            label: self::label($text, $features['label']['values']),
            side: $features['side']['values'],
            color: $features['color']['values'],
            mm: self::millimetres($text),
            power: self::measured($text, 'к[ВB]т|kw'),
            speed: self::measured($text, 'м\/с|m\/s'),
            direction: self::direction($text),
            numbers: self::numbers($text),
            words: LearnedAliasService::wordStems($text),
            head: self::head($text),
        );
    }

    /**
     * Обозначения для указателя каталога (CatalogTermIndex): c — код, w — слово, n — число, l — надпись, k — контакты,
     * s — сторона, o — цвет.
     *
     * @return list<string>
     */
    public function terms(): array
    {
        $out = [];
        foreach (['c' => [...$this->codes, ...$this->joined], 'w' => $this->words, 'n' => $this->numbers, 'l' => $this->label, 's' => $this->side, 'o' => $this->color] as $kind => $values) {
            foreach ($values as $v) {
                $out[] = $kind.':'.$v;
            }
        }
        foreach ($this->contacts as $kind => $n) {
            $out[] = 'k:'.$kind.$n;
        }

        return array_values(array_unique($out));
    }

    /**
     * Обозначения противоречат: оба названы и не совпадают. Молчание одной стороны — не противоречие.
     *
     * @return list<string> label | side | color | power | speed | direction | volts | contacts
     */
    public function conflicts(self $card): array
    {
        $out = [];
        foreach (['label', 'side', 'color', 'power', 'speed', 'direction'] as $k) {
            if ($this->$k !== [] && $card->$k !== [] && array_intersect($this->$k, $card->$k) === []) {
                $out[] = $k;
            }
        }
        if ($this->volts !== [] && $card->volts !== [] && ! self::voltsMeet($this->volts, $card->volts)) {
            $out[] = 'volts';
        }
        foreach (['no', 'nc'] as $k) {
            if (isset($this->contacts[$k], $card->contacts[$k]) && $this->contacts[$k] !== $card->contacts[$k]) {
                $out[] = 'contacts';
                break;
            }
        }

        return $out;
    }

    /** Размеры названы у обоих, и ни один не совпал: «канат 6,5 мм» и карточка «8,0 мм». */
    public function sizesDiffer(self $card): bool
    {
        return $this->mm !== [] && $card->mm !== [] && array_intersect($this->mm, $card->mm) === [];
    }

    /** @return list<string> что названо у обоих и совпало */
    public function agreements(self $card): array
    {
        $out = [];
        foreach (['label', 'side', 'color'] as $k) {
            if (array_intersect($this->$k, $card->$k) !== []) {
                $out[] = $k;
            }
        }
        if ($this->volts !== [] && $card->volts !== [] && self::voltsMeet($this->volts, $card->volts)) {
            $out[] = 'volts';
        }
        if ($this->contacts !== [] && $this->contacts === $card->contacts) {
            $out[] = 'contacts';
        }

        return $out;
    }

    /** Первое существительное, основа в 5 букв: «Тяговый канат» → канат, «Блок управления» → блок. */
    public static function head(string $text): ?string
    {
        preg_match_all('/(?<![\p{L}\p{N}\-])[\p{Cyrillic}]{3,}(?![\p{L}\p{N}])/u', str_replace('ё', 'е', mb_strtolower(preg_replace('/^\s*\([^)]*\)/u', '', $text) ?? $text)), $m);
        foreach ($m[0] as $w) {
            if (preg_match('/(?:ый|ий|ой|ая|яя|ое|ее|ые|ие|ого|его|ных|ной|ных)$/u', $w) === 1 && ! in_array($w, ['линия', 'устье'], true)) {
                continue; // прилагательное: «дисковый», «тяговая»
            }

            return mb_substr($w, 0, 5);
        }

        return null;
    }

    /**
     * Коды текста: слова с буквами и цифрами, не номиналы. Склейки до трёх соседних слов — отдельно.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function codes(string $name, string $article): array
    {
        $codes = $joined = [];
        foreach ([$name, $article] as $text) {
            $parts = preg_split('/[\s,;()\[\]"«»“”„=]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $parts = array_map(fn ($p) => trim($p, " .:-_/'+"), $parts);
            foreach ($parts as $i => $p) {
                if (self::isCode($p)) {
                    $codes[self::norm($p)] = true;
                }
                $glue = $p;
                for ($n = 1; $n <= 2 && isset($parts[$i + $n]); $n++) {
                    // Склеиваем только короткие куски обозначения: «KBPC 3514», «TP1 D18 10», но не «Реле 24».
                    if (! self::isPiece($parts[$i + $n - 1]) || ! self::isPiece($parts[$i + $n])) {
                        break;
                    }
                    $glue .= $parts[$i + $n];
                    $norm = self::norm($glue);
                    if (mb_strlen($norm) >= 5 && preg_match('/\d/', $norm) === 1 && preg_match('/\p{L}/u', $norm) === 1) {
                        $joined[$norm] = true;
                    }
                }
            }
        }

        return [array_map('strval', array_keys($codes)), array_map('strval', array_keys(array_diff_key($joined, $codes)))];
    }

    private static function isCode(string $p): bool
    {
        $p = mb_strtoupper($p);
        if (preg_match('/\d/', $p) !== 1 || preg_match(self::NOT_CODE, $p) === 1 || LocalSupplierCodePattern::isLocalToken($p)) {
            return false;
        }
        $norm = self::norm($p);
        if (mb_strlen($norm) < self::MIN_CODE) {
            return false;
        }

        // Одни цифры — код только длинный (6016669154) и не дробь размеров «35х15.5».
        return preg_match('/\p{L}/u', $norm) === 1 || (mb_strlen($norm) >= 6 && preg_match('/^\d+$/', $norm) === 1);
    }

    private static function isPiece(string $p): bool
    {
        return $p !== '' && mb_strlen($p) <= 14
            && preg_match('/^[\p{L}\p{N}\-.\/]+$/u', $p) === 1
            && (preg_match('/\d/', $p) === 1 || preg_match('/^(?:[A-Z]{1,6}|[А-Я]{1,4})$/u', $p) === 1) // буквы — только заглавные: «HJ 300», не «для 300»
            && preg_match('/^\d+(?:[.,]\d+)?(?:ММ|MM|В|V|VAC|VDC|А|A|КВТ|KW|ГЦ|HZ)$/ui', $p) !== 1;
    }

    private static function norm(string $p): string
    {
        return (string) CatalogImportService::normalizeArticle($p);
    }

    /** @return list<int> */
    private static function volts(string $text): array
    {
        $out = [];
        if (preg_match_all('/(?<![\d.,\p{L}])(\d{1,3})(?:\s*[\/\-…]\s*(\d{2,3}))?\s*(?:[ВB](?![\p{L}])|V(?![\p{L}\d])|[ВBV]\s?(?:AC|DC|АС)|В?\s?(?:AC|DC)(?!\p{L}))/ui', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                foreach (array_slice($hit, 1) as $v) {
                    if ($v !== '' && (int) $v >= 5) {
                        $out[] = (int) $v;
                    }
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** @param  list<int>  $a  @param  list<int>  $b */
    private static function voltsMeet(array $a, array $b): bool
    {
        foreach ($a as $x) {
            foreach ($b as $y) {
                if ($x === $y) {
                    return true;
                }
                foreach (self::VOLT_SAME as $group) {
                    if (in_array($x, $group, true) && in_array($y, $group, true)) {
                        return true;
                    }
                }
            }
            if (count($b) === 2 && $x >= min($b) && $x <= max($b)) {
                return true; // «100-250В» — диапазон
            }
        }

        return false;
    }

    /** Напряжение одной сети — одним числом: 230 и 240 В → 220. */
    public static function network(int $volts): int
    {
        foreach (self::VOLT_SAME as $group) {
            if (in_array($volts, $group, true)) {
                return $group[0];
            }
        }

        return $volts;
    }

    /** @return array<string, int> */
    private static function contacts(string $text): array
    {
        $out = [];
        if (preg_match('/(?<!\d)(\d)\s*(?:силов\p{L}*\s*)?(?:НО|HO|NO|З(?=\+))(?![\p{L}])/ui', $text, $m) === 1) {
            $out['no'] = (int) $m[1];
        }
        if (preg_match('/(?<!\d)(\d)\s*(?:НЗ|H3|NC)(?![\p{L}\d])/ui', $text, $m) === 1) {
            $out['nc'] = (int) $m[1];
        }

        return $out;
    }

    /**
     * Надпись кнопки: признаки соседей + одиночный символ у кнопки («Кнопка 0», «Кнопка вызова 5 этаж»).
     *
     * @param  list<string>  $found
     * @return list<string>
     */
    private static function label(string $text, array $found): array
    {
        if (preg_match('/кноп|нажимн|вставк|символ|пиктогр|модуль кноп/ui', $text) !== 1) {
            return [];
        }
        $up = mb_strtoupper($text);
        if (preg_match_all('/<\s*(-?\d{1,2}|\p{L}{1,2})\s*>/u', $up, $m)) {
            $found = [...$found, ...$m[1]];
        }
        // Одинокое короткое число без единицы измерения сразу после слова «кнопка …».
        if ($found === [] && preg_match('/КНОПК\p{L}*(?:\s+\p{L}+){0,3}\s+(-?\d{1,2})(?=\s*(?:,|$|ЭТАЖ|\p{L}))(?!\s*(?:ММ|MM|В|V|А|A|ШТ))/u', $up, $m) === 1) {
            $found[] = $m[1];
        }

        return array_values(array_unique(array_filter($found, fn ($l) => ! in_array($l, ['СИМВОЛ', 'СТРЕЛКА', 'СТРЕЛКИ', 'ВЫЗОВ'], true))));
    }

    /** @return list<string> */
    private static function millimetres(string $text): array
    {
        preg_match_all('/(?<![\d.,])(\d{1,5}(?:[.,]\d+)?)(?=\s*(?:мм|mm)(?!\p{L}))|(?<![\p{L}\d\-\/])[DLHBSØ∅d]\s*=?\s*(\d{1,5}(?:[.,]\d+)?)(?![\p{L}\d]*\p{Lu})/u', $text, $m);

        return array_values(array_unique(array_filter(array_map(fn ($n) => self::number($n), [...$m[1], ...$m[2]]), fn ($n) => $n !== '')));
    }

    /** @return list<string> */
    private static function measured(string $text, string $unit): array
    {
        preg_match_all('/(?<![\d.,])(\d{1,4}(?:[.,]\d+)?)\s*(?:'.$unit.')(?!\p{L})/ui', $text, $m);

        return array_values(array_unique(array_map(fn ($n) => self::number($n), $m[1])));
    }

    /** @return list<string> */
    private static function direction(string $text): array
    {
        preg_match_all('/(?<!\p{L})(вверх|вниз)(?!\p{L})/ui', $text, $m);

        return array_values(array_unique(array_map(mb_strtoupper(...), $m[1])));
    }

    /** @return list<string> */
    private static function numbers(string $text): array
    {
        preg_match_all('/(?<![\d.,])\d{1,6}(?:[.,]\d+)?/u', $text, $m);

        return array_values(array_unique(array_map(fn ($n) => self::number($n), $m[0])));
    }

    private static function number(string $n): string
    {
        $n = str_replace(',', '.', trim($n));

        return $n === '' ? '' : (string) (float) $n;
    }
}
