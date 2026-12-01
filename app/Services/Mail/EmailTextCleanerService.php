<?php

namespace App\Services\Mail;

use App\Models\EmailMessage;

/**
 * Очистка текста inbound-письма перед AI-парсингом позиций.
 *
 * Source: LazyLift n8n workflow «Flow 1: Email Classification v9.2»,
 * узел `Code: Prepare Parse Input` (JS) — PHP-порт трёх функций:
 *   - extractForwardedContent — изоляция блока «--- Пересылаемое сообщение ---»;
 *   - dequoteText             — снимает маркеры `>` цитирования, режет служебные
 *                              строки («Отправлено из...», «01.01.2026 ... пишет:»);
 *   - removeSignature         — режет подпись после `--` / «С уважением» / «Best regards»,
 *                              но УМНО: если после `--` есть товаро-подобные строки —
 *                              это разделитель перед позициями, не подпись.
 *
 * Цель — отдать GPT только полезный текст. Без этой обвязки парсер галлюцинирует:
 *   · вылавливает фантомные позиции из подписи / реквизитов / mailto-ссылок;
 *   · дублирует позиции из forward'нутого блока поверх позиций самого reply'я.
 *
 * Foundation §«Что переиспользуется» помечает этот сервис как drop-in candidate
 * из LazyLift — здесь именно он, переписан под PHP без зависимостей от n8n.
 */
class EmailTextCleanerService
{
    /**
     * Композитная очистка: выделить forwarded-блок если есть, очистить
     * каждую часть от цитирования и подписи, склеить результат.
     *
     * Возвращает текст готовый для AI-промпта.
     */
    public function cleanInboundReferenceText(string $bodyText): string
    {
        if (trim($bodyText) === '') {
            return '';
        }

        // ВАЖНО: dequote ПЕРВЫМ. Yandex 360 оборачивает forward'ы в цитату:
        //
        //     07.05.2026 9:53, info@... пишет:
        //     > -------- Перенаправленное сообщение --------
        //     > Тема: Заявка на ...
        //     > ...
        //
        // Если применить extractForwardedContent на raw text — regex не сматчится
        // (строка начинается с `>`, не с `-`). Сначала снимаем `>`-префиксы,
        // затем ищем маркер. Это противоположно порядку n8n — там полагались
        // на промпт «игнорируй цитаты», но GPT всё равно парсит позиции из
        // forward'нутых блоков (см. parser-corpus.txt #349 — 9 позиций из
        // нашей же исходящей КП), поэтому здесь физически вырезаем.
        // Хвост с цитатой НАШЕГО ЖЕ исходящего режем ДО dequote: dequote
        // выбрасывает attribution-строки («… пишет:»), по которым мы находим
        // начало цитаты. Кейс M-2026-5848: LLM достал «новую позицию» M26966
        // из ссылки mylift.ru в нашем процитированном письме.
        $dequoted = $this->dequoteText($this->cutOwnQuotedTail($bodyText));

        ['forwarded' => $forwarded, 'original' => $original] = $this->extractForwardedContent($dequoted);

        if ($forwarded !== null) {
            // Forwarded в ОТВЕТЕ — это, как правило, наша же исходящая КП или
            // чужая старая переписка (мусор-дубль, кейс #349): отдаём только
            // преамбулу (новый текст клиента), forward-блок отбрасываем.
            $cleanOriginal = $this->removeSignature($original);
            if (mb_strlen(trim($cleanOriginal)) >= 10) {
                return $cleanOriginal;
            }

            // НО если преамбулы нет (чистый форвард без своего текста сверху) —
            // клиент переслал САМ запрос, и forward-блок = заявка, а не мусор.
            // Кейс M-2026-11504: «Fwd: (Без темы)», весь запрос («Ролик
            // направляющий башмака … 8 шт») в блоке «Пересылаемое сообщение»,
            // преамбула пуста → раньше парсер получал пустоту → 0 позиций.
            return $this->removeSignature($forwarded);
        }

        return $this->removeSignature($dequoted);
    }

    /**
     * Эвристика: body_plain «битый» — пустой, очень короткий ИЛИ выглядит
     * как CSS-мусор (HTML-письма от LazyLift / маркетинговые рассылки часто
     * не имеют plain-alternative, IMAP-парсер либо отдаёт пустоту, либо
     * вытаскивает CSS из `<style>` блока).
     *
     * В таких случаях `parseItemsFromInboundMessage` должен переключиться
     * на `htmlToText(body_html)`.
     */
    /**
     * Есть ли в HTML «структурная» таблица — минимум 2 строки <tr> с >=2
     * cells (<td>/<th>) в каждой. Маркетинговые wrapper-таблицы и
     * single-cell layout-обёртки Outlook этому условию не подходят.
     *
     * Используется парсером чтобы предпочитать htmlToText когда body_plain
     * содержит уже разложенную по столбцам версию таблицы (Outlook
     * экспортирует обычно ОБА варианта — структурный HTML + flatten-plain).
     * Кейс M-2026-1961: body_plain — последовательные строки артикул /
     * описание / qty с пустыми разделителями, body_html — корректная
     * 3×2 таблица.
     */
    public function htmlHasStructuredTable(string $html): bool
    {
        if (trim($html) === '') {
            return false;
        }
        // Самые внутренние таблицы (без вложенной <table>): нежадный «<table>…</table>» брал внешнюю таблицу-каркас до
        // первого «</table>» вложенной, и таблица позиций внутри вёрстки не находилась — у заявки Liftway с 7 позициями
        // разбор читал обрезанную текстовую часть (одна строка, MZ2026-03737, 01.12.2026). Как в htmlToText (19.11.2026).
        if (! preg_match_all('/<table\b[^>]*>((?:(?!<table\b).)*?)<\/table>/is', $html, $tables)) {
            return false;
        }
        foreach ($tables[1] as $tableHtml) {
            if (! preg_match_all('/<tr\b[^>]*>(.*?)<\/tr>/is', $tableHtml, $rows)) {
                continue;
            }
            if (count($rows[1]) < 2) {
                continue;
            }
            // Для каждой row — посчитать число cells. Принимаем таблицу,
            // если МИНИМУМ во всех row'ах >= 2 cells (т.е. это не одна
            // wrap-cell на row).
            $minCells = PHP_INT_MAX;
            foreach ($rows[1] as $rowHtml) {
                $count = preg_match_all('/<t[dh]\b/i', $rowHtml);
                $minCells = min($minCells, $count);
            }
            if ($minCells >= 2) {
                return true;
            }
        }
        return false;
    }

    public function bodyPlainLooksBroken(string $bodyPlain): bool
    {
        $trimmed = trim($bodyPlain);

        // Совсем пустой ИЛИ < 20 символов — реальный mail-клиент даже с
        // одной короткой просьбой пишет 20+ символов («Прошу счёт M03309 -
        // 3шт» — 22 chars, не считаем битым).
        if ($trimmed === '' || mb_strlen($trimmed) < 20) {
            return true;
        }

        // CSS-маркеры: `body{...}`, `.class{...}`, `@media`, `font-family:`,
        // `padding:`, `margin:`. Если такого больше 3 фрагментов в первых
        // 1000 символах — это явно CSS, не текст письма.
        $head = mb_substr($trimmed, 0, 1000);
        $cssMarkers = preg_match_all(
            '/(?:\{[^}]{0,80}\}|font-family\s*:|background\s*:|padding\s*:|margin\s*:|@media\b)/i',
            $head,
        );

        return $cssMarkers >= 3;
    }

    /**
     * Конверсия HTML → plain text с сохранением табличной структуры.
     * Source: LazyLift n8n workflow `Code: Prepare Parse Input`, функция
     * htmlToText() — PHP-порт.
     *
     * Ключевое: `</td>` → ` | `, `</tr>` → `\n` сохраняют табличный layout
     * (LazyLift и маркетинговые письма часто содержат таблицу позиций;
     * без этого преобразования AI получит сплошную строку без структуры).
     */
    /**
     * Таблица без вложенных таблиц — строками «ячейка | ячейка», помеченными $rendered (внешняя таблица с ними —
     * каркас вёрстки, см. htmlToText).
     */
    private function tableRows(string $tableHtml, string $rendered): string
    {
        $rows = [];
        if (preg_match_all('/<tr\b[^>]*>(.*?)<\/tr>/is', $tableHtml, $rs)) {
            foreach ($rs[1] as $rowHtml) {
                $cells = [];
                if (preg_match_all('/<t[dh]\b[^>]*>(.*?)<\/t[dh]>/is', $rowHtml, $cs)) {
                    foreach ($cs[1] as $cellHtml) {
                        $cell = strip_tags($cellHtml);
                        $cell = html_entity_decode($cell, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        // «<» и «>» из текста ячейки — обратно сущностями: общий strip_tags ниже принимал «<=4м/с» за
                        // незакрытый тег и выбрасывал всё письмо после него (MZ2026-03737: Liftway, 1 позиция из 7).
                        // Раскодирует их общий html_entity_decode в конце.
                        $cell = str_replace(['<', '>'], ['&lt;', '&gt;'], $cell);
                        $cell = preg_replace('/\s+/u', ' ', $cell) ?? $cell;
                        $cells[] = trim($cell);
                    }
                }
                if (count($cells) > 0) {
                    $rows[] = implode(' | ', $cells);
                }
            }
        }

        return $rows === [] ? '' : $rendered."\n".implode("\n", $rows)."\n";
    }

    /** Начало цитаты прошлого письма — сразу за текстовой частью, если она — только наш ответ без цитаты. */
    private const QUOTE_START = '/(-{3,}|_{5,}|(^|\s)(from|от|от кого|sent|date|дата|发件人|发送时间|отправлено)\s*[:：]|wrote:|написал|пишет:|original message|исходное сообщение|replied message|\d{1,2}[.\/]\d{1,2}[.\/]\d{2,4},? (в )?\d{1,2}:\d{2}|\d{1,2} (янв|фев|мар|апр|ма[йя]|июн|июл|авг|сен|окт|ноя|дек)\S* \d{4})/iu';

    /**
     * Текстовая часть письма обрезана отправителем, а всё письмо — в HTML ($fromHtml — его текст, htmlToText):
     *  — в текстовой части ни буквы, ни цифры («| |» у уведомлений bidzaar), а в HTML текст есть;
     *  — она короткая (до 300 знаков) и совпадает с началом HTML, а дальше в HTML не цитата, а ещё 300+ знаков
     *    письма. Почтовая программа JIEFENG (kid@escalatorparts.cn) оставляет в тексте одно приветствие «Hello Sergey
     *    Agryzkov», цены — только в HTML (19.11.2026). Ответ «спасибо» над цитатой не считается: за ним — цитата.
     * На 91 тыс. писем за 120 дней правило срабатывает только на этих отправителей.
     */
    public static function plainIsCut(string $plain, string $fromHtml): bool
    {
        $p = trim((string) preg_replace('/\s+/u', ' ', $plain));
        $h = trim((string) preg_replace('/\s+/u', ' ', $fromHtml));
        if ($p === '' || $h === '') {
            return false;
        }
        if (preg_match('/[\p{L}\p{N}]/u', $p) !== 1) {
            return preg_match_all('/\p{L}/u', $h) >= 20;
        }
        if (mb_strlen($p) > 300 || mb_strlen($h) < mb_strlen($p) + 300) {
            return false;
        }
        $pos = mb_stripos($h, mb_substr($p, 0, 40));
        if ($pos === false || $pos > 20) {
            return false;
        }

        return preg_match(self::QUOTE_START, mb_substr($h, $pos + mb_strlen($p), 250)) !== 1;
    }

    /** Текст письма: текстовая часть, а если её нет или она обрезана (plainIsCut) — из HTML. */
    public function bodyText(string $plain, string $html): string
    {
        if (trim($html) === '') {
            return $plain;
        }
        if (trim($plain) !== '' && ! self::plainIsCut($plain, $fromHtml = $this->htmlToText($html))) {
            return $plain;
        }

        return $fromHtml ?? $this->htmlToText($html);
    }

    public function htmlToText(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $text = $html;

        // Таблицы — ПЕРВЫМ: каждая <tr> → одна строка с pipe-разделителем
        // между cells. Делаем regex-callback'ом ДО общего strip_tags, чтобы
        // вложенные <p>/<div>/<br> внутри <td> не вставили \n которые порвут
        // row на несколько строк. Кейс M-2026-1961 (Outlook table 3×2:
        // article | description | qty — раньше выходила «article\n |
        // \ndescription\n | \nqty\n», LLM делил по cells, появлялось 4
        // позиции из 2 реальных).
        //
        // Вложенные таблицы (вёрстка рассылок: таблица в ячейке таблицы) — изнутри наружу. Нежадный «<table>…</table>»
        // закрывал внешнюю таблицу первым же «</table>» внутренней, и текст письма пропадал целиком: у уведомления bidzaar
        // выходило «| |» (19.11.2026, 31 письмо за 120 дней). Самые внутренние таблицы — строками с « | »; таблица, внутри
        // которой уже была таблица, — каркас вёрстки: её ячейки — просто блоки текста.
        $rendered = "\u{E000}";
        for ($guard = 0; $guard < 20; $guard++) {
            $next = preg_replace_callback(
                '/<table\b[^>]*>((?:(?!<table\b).)*?)<\/table>/is',
                fn ($m) => str_contains($m[1], $rendered)
                    ? "\n".(preg_replace('/<\/?(tr|td|th|tbody|thead|tfoot)\b[^>]*>/i', "\n", $m[1]) ?? $m[1])."\n"
                    : $this->tableRows($m[1], $rendered),
                $text
            );
            if ($next === null || $next === $text) {
                break;
            }
            $text = $next;
        }
        $text = str_replace($rendered, '', $text);

        // Прочие табличные/блочные разделители — на случай если таблица
        // была повреждена или используется без <table> (раньше работали
        // эти три замены). После table-callback'а они применятся только к
        // tail-фрагментам без table-обёртки.
        $text = preg_replace('/<\/th>/iu', ' | ', $text) ?? $text;
        $text = preg_replace('/<\/td>/iu', ' | ', $text) ?? $text;
        $text = preg_replace('/<\/tr>/iu', "\n", $text) ?? $text;
        $text = preg_replace('/<br\s*\/?>/iu', "\n", $text) ?? $text;
        $text = preg_replace('/<\/div>/iu', "\n", $text) ?? $text;
        $text = preg_replace('/<\/p>/iu', "\n", $text) ?? $text;
        $text = preg_replace('/<\/li>/iu', "\n", $text) ?? $text;

        // Удалить style/script/head полностью (с содержимым).
        $text = preg_replace('/<style[^>]*>[\s\S]*?<\/style>/iu', '', $text) ?? $text;
        $text = preg_replace('/<script[^>]*>[\s\S]*?<\/script>/iu', '', $text) ?? $text;
        $text = preg_replace('/<head[^>]*>[\s\S]*?<\/head>/iu', '', $text) ?? $text;

        // Все остальные тэги — strip.
        $text = strip_tags($text);

        // HTML-entities.
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Лишние пустые строки и пробелы.
        $text = preg_replace("/[ \t]+/u", ' ', $text) ?? $text;
        $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * Найти блок «--- Пересылаемое сообщение --- ... --- Конец ---»,
     * вернуть отдельно `forwarded` (тело внутри) и `original` (то что до).
     *
     * Ищем разные написания startMarker'а (Yandex шлёт «Пересылаемое сообщение»,
     * но встречаются «Forwarded message» и др.).
     *
     * @return array{forwarded: ?string, original: string}
     */
    public function extractForwardedContent(string $text): array
    {
        if ($text === '') {
            return ['forwarded' => null, 'original' => $text];
        }

        $startPattern = '/^-{4,}\s*(?:Пересылаемое сообщение|Пересланное сообщение|Forwarded message|Перенаправленное сообщение|Original Message)\s*-{0,}\s*$/imu';
        $endPattern   = '/^-{4,}\s*(?:Конец пересылаемого сообщения|End forwarded message)\s*-{0,}\s*$/imu';

        if (! preg_match($startPattern, $text, $startMatch, PREG_OFFSET_CAPTURE)) {
            return ['forwarded' => null, 'original' => $text];
        }

        $startOffset = $startMatch[0][1];
        $startLength = strlen($startMatch[0][0]);

        $afterStart = substr($text, $startOffset + $startLength);
        $lines = preg_split("/\r?\n/", $afterStart) ?: [];

        // Пропустить служебные строки header'а: «От: ...», «Кому: ...», «Subject: ...», «Дата: ...».
        // Лимит — 6 строк, чтобы не съесть тело.
        $bodyStart = 0;
        for ($i = 0, $cap = min(count($lines), 6); $i < $cap; $i++) {
            $line = trim($lines[$i]);
            if ($line === '') {
                $bodyStart = $i + 1;
                break;
            }
            if (preg_match('/^(Кому|To|Тема|Subject|От|From|Дата|Date):?\s/iu', $line)) {
                continue;
            }
            if (preg_match('/^\d{2}\.\d{2}\.\d{4}/', $line)) {
                continue;
            }
            $bodyStart = $i;
            break;
        }

        $fwdBody = implode("\n", array_slice($lines, $bodyStart));

        if (preg_match($endPattern, $fwdBody, $endMatch, PREG_OFFSET_CAPTURE)) {
            $fwdBody = substr($fwdBody, 0, $endMatch[0][1]);
        }

        $beforeFwd = trim(substr($text, 0, $startOffset));

        return [
            'forwarded' => trim($fwdBody),
            'original' => $beforeFwd,
        ];
    }

    /**
     * Срезать ЛЮБУЮ цитату ответа (не только нашу) — для ИСХОДЯЩИХ писем
     * менеджера, где ниже его текста процитировано письмо клиента. Оставляем
     * только собственный текст автора. Маркеры конца собственного текста:
     *   - атрибуция «…, X <x@y> написал(а):» / «… пишет:» / «… wrote:»;
     *   - «-----Original Message-----» / «-----Исходное сообщение-----»;
     *   - Outlook-заголовок цитаты: строка «От:/From:» и в ближайших 4 строках
     *     «Отправлено:/Sent:» или «Кому:/To:» (без «>»-префиксов);
     *   - хвостовой блок строк с «>»-префиксом до конца письма (inline-ответы
     *     между цитатами сохраняются: режем только ХВОСТ).
     *
     * Кейс M-2026-14608: LLM-классификатор исходящих читал «Прошу выставить
     * счёт» из цитаты клиента как наш счёт. dequoteText для этого не годится —
     * он сознательно СОХРАНЯЕТ содержимое цитат (нужно inbound-парсеру).
     *
     * Если собственного текста нет (весь ответ — цитата) — возвращаем ''.
     */
    public function cutQuotedReplyTail(string $text): string
    {
        if (trim($text) === '') {
            return '';
        }

        $lines = preg_split("/\r?\n/", $text) ?: [];
        $count = count($lines);
        $cutAt = $count;

        $inForward = false;
        foreach ($lines as $i => $line) {
            $t = trim($line);
            if ($t === '' || str_starts_with($t, '>')) {
                continue;
            }
            if (preg_match('/^-{4,}\s*(?:Пересылаемое сообщение|Пересланное сообщение|Forwarded message|Перенаправленное сообщение)/iu', $t) === 1) {
                $inForward = true;
            }
            // Яндекс: атрибуция без «пишет» — «10:01, 25 сентября 2026 г.,
            // "Владимир Головнёв" <v@myzip.ru>:», над ней «Кому: …;», «Тема: …;»
            // и разделитель «----------------». Цитата нашего письма считалась
            // текстом клиента: «Вы оплатили счёт № 10061… доплатите доставку?»
            // (M-2026-17264), «Мы отправляли 16-го… Счет на Родник» (M-2026-16693).
            // Внутри пересылки не режем: там так же выглядит шапка пересланной
            // заявки коллеги клиента, а её позиции нужны.
            if (! $inForward && mb_strlen($t) <= 300
                && preg_match('/<[^<>\s@]+@[^<>\s]+>\s*:\s*$/u', $t) === 1
                && preg_match('/\d{1,2}[.:]\d{2}/u', $t) === 1) {
                $cutAt = $i;
                while ($cutAt > 0) {
                    $prev = trim($lines[$cutAt - 1]);
                    if ($prev === '' || preg_match('/^(Кому|To|Копия|Cc|Тема|Subject)\s*:|^-{4,}$/iu', $prev) === 1) {
                        $cutAt--;

                        continue;
                    }
                    break;
                }
                break;
            }
            if (mb_strlen($t) <= 300
                && preg_match('/(пишет|написал\(а\)|написал[аи]?|wrote|writes)\s*:?\s*$/iu', $t) === 1
                && preg_match('/@|\d{1,2}[.:]\d{2}|\d{4}/u', $t) === 1) {
                $cutAt = $i;
                break;
            }
            // mail.ru: «Понедельник, 24 августа 2026, 00:01 +03:00 от X <x@y>:»
            if (mb_strlen($t) <= 300
                && preg_match('/^\p{L}+,\s*\d{1,2}\s+\p{L}+\s+\d{4}.*\bот\b.*:\s*$/iu', $t) === 1) {
                $cutAt = $i;
                break;
            }
            if (preg_match('/^-{2,}\s*(Original Message|Исходное сообщение|Первоначальное сообщение)\s*-{2,}\s*$/iu', $t) === 1) {
                $cutAt = $i;
                break;
            }
            if (preg_match('/^(От|From)\s*:/iu', $t) === 1) {
                for ($j = $i + 1, $cap = min($count, $i + 5); $j < $cap; $j++) {
                    if (preg_match('/^(Отправлено|Sent|Кому|To)\s*:/iu', trim($lines[$j])) === 1) {
                        $cutAt = $i;
                        break 2;
                    }
                }
            }
        }

        // «>»-блок цитаты. Сначала — с первой цитированной строки, если после
        // неё цитата преобладает (≥ 60% непустых строк): так режется и цитата,
        // под которой клиент/почтовик дописал подпись или футер без «>»
        // (кейс M-2026-12166: mail.ru, цитата в середине). Inline-ответы между
        // цитатами (редкость в деловой переписке) при этом теряются осознанно.
        $firstQuoted = null;
        for ($k = 0; $k < $cutAt; $k++) {
            if (str_starts_with(trim($lines[$k]), '>')) {
                $firstQuoted = $k;
                break;
            }
        }
        if ($firstQuoted !== null) {
            $quoted = 0;
            $plain = 0;
            for ($k = $firstQuoted; $k < $cutAt; $k++) {
                $t = trim($lines[$k]);
                if ($t === '') {
                    continue;
                }
                str_starts_with($t, '>') ? $quoted++ : $plain++;
            }
            if ($quoted >= 2 && $quoted >= 0.6 * ($quoted + $plain)) {
                return trim(implode("\n", array_slice($lines, 0, $firstQuoted)));
            }
        }

        // Иначе — только хвостовой «>»-блок: идём с конца, пока строки пустые
        // или цитированные (inline-ответы сохраняются).
        $tailStart = $cutAt;
        for ($k = $cutAt - 1; $k >= 0; $k--) {
            $t = trim($lines[$k]);
            if ($t === '' || str_starts_with($t, '>')) {
                if (str_starts_with($t, '>')) {
                    $tailStart = $k;
                }

                continue;
            }

            break;
        }

        return trim(implode("\n", array_slice($lines, 0, $tailStart)));
    }

    /**
     * Обрезать хвост письма, начиная со строки-атрибуции цитаты НАШЕГО ЖЕ
     * исходящего («понедельник, 29 июня 2026 г. в 15:28 от manager@myzip.ru:»,
     * «29.06.2026 8:55, manager@myzip.ru пишет:», «From: manager@myzip.ru …»).
     *
     * Содержимое такой цитаты — наш собственный текст (КП, ссылки на каталог
     * вида mylift.ru/…code=M26966, вопросы менеджера) плюс более старая
     * переписка. Для парсера позиций это источник ложных «новых позиций»:
     * dequoteText сознательно сохраняет содержимое цитат (клиент может
     * дописать позиции под цитатой), но всё, что ниже цитаты нашего письма,
     * клиентского текста уже не содержит. Домены — services.mail.internal_domains.
     *
     * Если до атрибуции текста нет (весь ответ — одна цитата) — не режем.
     */
    public function cutOwnQuotedTail(string $text): string
    {
        if (trim($text) === '') {
            return $text;
        }
        $domains = array_filter(array_map('trim', (array) config('services.mail.internal_domains', [])));
        if ($domains === []) {
            return $text;
        }
        $domainRe = implode('|', array_map(fn ($d) => preg_quote($d, '/'), $domains));

        $lines = preg_split("/\r?\n/", $text) ?: [];
        foreach ($lines as $i => $line) {
            // Возможный `>`-префикс (наша цитата может быть уже внутри чужой).
            $t = trim((string) preg_replace('/^(\s*>)+\s?/u', '', $line));
            if ($t === '' || mb_strlen($t) > 300) {
                continue;
            }
            if (preg_match('/@(' . $domainRe . ')\b/iu', $t) !== 1) {
                continue;
            }
            $isAttribution =
                preg_match('/(пишет|написал\(а\)|написал[аи]?|wrote|writes)\s*:?\s*$/iu', $t) === 1
                || preg_match('/\bот\b[^:]*@(' . $domainRe . ')[^:]*:\s*$/iu', $t) === 1
                || preg_match('/^(From|От)\s*:\s*.*@(' . $domainRe . ')/iu', $t) === 1;
            if (! $isAttribution) {
                continue;
            }
            $head = trim(implode("\n", array_slice($lines, 0, $i)));

            return $head !== '' ? $head : $text;
        }

        return $text;
    }

    /**
     * СОБСТВЕННЫЙ текст клиента в письме — единственная точка для всех
     * детекторов намерения (просьба о счёте, статус заказа, цитата нашего КП,
     * интент ответа). До 2026-09-09 это понятие считалось в трёх местах по-разному
     * (CitedOutboundQuoteRouter, PostSaleFulfillmentDetector, InboundIntentClassifier)
     * и одно письмо получало разные вердикты.
     *
     * Правила:
     *  - тело — body_plain, при «битом» plain (пусто/CSS-мусор) — текст из body_html;
     *  - срезается любая цитата (наша и чужая): атрибуция «пишет/wrote», Outlook-
     *    шапка, «-----Original Message-----», «>»-блок — cutQuotedReplyTail;
     *  - пересланное письмо: если у клиента есть своя преамбула — она + блок
     *    пересылки (номер КП/счёта часто только в нём), иначе сам блок.
     */
    /**
     * Письмо — ответ в существующий тред: есть In-Reply-To либо тема начинается
     * с Re/Fwd/Fw/Ответ. Единый владелец понятия (раньше та же regex жила в
     * трёх местах). InboundReplyLinker::subjectLooksLikeReply намеренно строже
     * (только «Re:»/«Fwd:» с двоеточием) — это гейт линковки по адресу, не трогаем.
     */
    public function isReply(EmailMessage $message): bool
    {
        return ! empty($message->in_reply_to)
            || preg_match('/^\s*(re|fwd|fw|ответ)\b/iu', (string) $message->subject) === 1;
    }

    public function clientOwnText(EmailMessage $message): string
    {
        $raw = (string) ($message->body_plain ?? '');
        if ($this->bodyPlainLooksBroken($raw) && trim((string) $message->body_html) !== '') {
            $raw = $this->htmlToText((string) $message->body_html);
        }
        if (trim($raw) === '') {
            return '';
        }
        $own = $this->cutQuotedReplyTail($raw);

        $base = $own !== '' ? $own : $raw;
        ['forwarded' => $fwd, 'original' => $orig] = $this->extractForwardedContent($base);
        if ($fwd !== null) {
            // Клиент переслал НАШЕ письмо со своим вопросом: в пересылке наши
            // слова («Высылаем счёт на оплату № 7182») и его старая просьба
            // («Просим выставить счет»), а сегодня он спрашивает только срок
            // поставки. Намерение — из его преамбулы. Номер документа для
            // привязки ищется по всему письму (CitedOutboundQuoteRouter::detect).
            // Кейс M-2026-17327: вопрос о поставке родил дочернюю «Новый счёт».
            if (trim($orig) !== '' && $this->forwardedFromUs($base)) {
                return $orig;
            }

            return trim($orig) !== '' ? $orig . "\n" . $fwd : $fwd;
        }

        return $own;
    }

    /**
     * Пересланное письмо написано нами: в шапке пересылки отправитель — адрес
     * нашего домена (services.mail.internal_domains). Строки «Кому/Копия/Тема»
     * не в счёт — там адрес клиента или наш как получатель.
     *
     *   09.07.2026, 14:48, Владимир Головнёв (vladimir.golovnev@myzip.ru):
     *   От: Владимир Головнёв <vladimir.golovnev@myzip.ru>
     */
    private function forwardedFromUs(string $text): bool
    {
        $startPattern = '/^-{4,}\s*(?:Пересылаемое сообщение|Пересланное сообщение|Forwarded message|Перенаправленное сообщение|Original Message)\s*-{0,}\s*$/imu';
        if (! preg_match($startPattern, $text, $m, PREG_OFFSET_CAPTURE)) {
            return false;
        }
        try {
            $configured = (array) config('services.mail.internal_domains', []);
        } catch (\Throwable) {
            $configured = []; // без приложения (чистые unit-тесты) — своих доменов не знаем
        }
        $domains = array_filter(array_map(fn ($d) => mb_strtolower(trim((string) $d)), $configured));
        if ($domains === []) {
            return false;
        }

        $header = array_slice(preg_split("/\r?\n/", substr($text, $m[0][1] + strlen($m[0][0]))) ?: [], 0, 6);
        foreach ($header as $line) {
            $line = trim($line);
            if ($line === '' || preg_match('/^(Кому|To|Копия|Cc|Тема|Subject)\s*:/iu', $line)) {
                continue;
            }
            if (preg_match_all('/[\w.+-]+@([\w-]+(?:\.[\w-]+)+)/u', $line, $mm)) {
                foreach ($mm[1] as $domain) {
                    if (in_array(mb_strtolower($domain), $domains, true)) {
                        return true;
                    }
                }

                return false; // первый же адрес отправителя — чужой
            }
        }

        return false;
    }

    /**
     * Снять маркеры цитирования `>` со строк, но СОХРАНИТЬ содержимое.
     * AI сам разбирёт что в цитате — позиция или старый текст диалога.
     *
     * Дополнительно режем строки-шум:
     *   - «01.01.2026 12:34, Иван пишет:»
     *   - «Отправлено из ...»
     *   - mailto:/compose-ссылки.
     */
    public function dequoteText(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $lines = preg_split("/\r?\n/", $text) ?: [];
        $result = [];

        foreach ($lines as $line) {
            // Снять `>`/`> >`/`> > >` префикс (с возможными пробелами).
            $dequoted = preg_replace('/^(\s*>)+\s?/u', '', $line) ?? $line;
            $trimmed = trim($dequoted);

            // Атрибуции «12.05.2026 14:32, Иван Иванов <ivan@...> пишет:»
            if ($trimmed !== '' && preg_match('/\d{2}\.\d{2}\.\d{4}.*пишет:\s*$/iu', $trimmed)) {
                continue;
            }
            if ($trimmed !== '' && preg_match('/^\d{2}\.\d{2}\.\d{4}.*от\s+.*:$/iu', $trimmed)) {
                continue;
            }
            // mail.ru: «понедельник, 29 июня 2026 г. в 15:28 +08:00 от X <x@y>:»
            if ($trimmed !== '' && preg_match('/^\p{L}+,\s*\d{1,2}\s+\p{L}+\s+\d{4}\s*г?\.?.*\bот\b.*:$/iu', $trimmed)) {
                continue;
            }
            if ($trimmed !== '' && preg_match('/отправлено из/iu', $trimmed)) {
                continue;
            }
            if ($trimmed !== '' && preg_match('/\/\/e\.mail\.ru\/compose/iu', $trimmed)) {
                continue;
            }
            if ($trimmed !== '' && preg_match('/^mailto:/iu', $trimmed)) {
                continue;
            }

            $result[] = $dequoted;
        }

        return trim(implode("\n", $result));
    }

    /**
     * Срезать подпись. Маркеры:
     *   - строка ровно `--` или `-- ` (RFC 3676 sig delimiter), но НЕ в первых
     *     3 строках (там это артефакт пересылки/forward'а);
     *   - «С уважением...» (start of line, не в первых 3 строках);
     *   - «Best regards...».
     *
     * Умная защита: если после `--` идёт текст с товарными признаками
     * («5 шт», «10 м», «ARTI-001» и т.п.) — это НЕ подпись, а разделитель
     * перед позициями. В этом случае строку `--` пропускаем, обработку
     * продолжаем.
     */
    public function removeSignature(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $lines = preg_split("/\r?\n/", $text) ?: [];
        $result = [];
        $count = count($lines);

        for ($i = 0; $i < $count; $i++) {
            $line = trim($lines[$i]);

            if (($line === '--' || $line === '-- ') && $i > 2) {
                $remaining = implode("\n", array_slice($lines, $i + 1));
                $hasProductLines = preg_match(
                    '/\d+\s*(шт|компл|м\.|п\.м|кг)|[A-Z0-9]{3,}[-][A-Z0-9]+|\bшт\b/iu',
                    $remaining,
                ) === 1;

                if ($hasProductLines) {
                    // Это разделитель перед позициями — пропускаем строку, продолжаем.
                    continue;
                }

                break; // Настоящая подпись — обрезаем.
            }

            if ($i > 2 && preg_match('/^с уважением/iu', $line)) {
                break;
            }
            if ($i > 2 && preg_match('/^best regards/iu', $line)) {
                break;
            }

            $result[] = $lines[$i];
        }

        return trim(implode("\n", $result));
    }
}
