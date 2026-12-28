<?php

namespace App\Services;

use App\Models\InboundUrlFetch;
use App\Models\RequestItem;
use App\Prompts\Mail\ClassifyAttachmentRelevancePrompt;
use App\Prompts\Mail\ConsolidateParsedItemsPrompt;
use App\Prompts\Mail\DecideClarificationsPrompt;
use App\Prompts\Mail\ParseItemsPrompt;
use App\Prompts\Mail\ParseItemsUnifiedPrompt;
use App\Services\AI\OpenAIChatService;
use App\Services\AI\VisionImageDownscaler;
use App\Services\Mail\EmailTextCleanerService;
use App\Services\Web\InboundUrlFetcherService;
use App\Services\Web\UrlExtractor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\IOFactory as SpreadsheetIOFactory;
use PhpOffice\PhpWord\IOFactory as WordIOFactory;
use Smalot\PdfParser\Parser as PdfParser;

class RequestItemParsingService
{
    /**
     * Максимум фото для unified-вызова (ОДИН Vision видит текст+все фото сразу).
     * Совпадает с лимитом photo-парсера (parseItemsFromPhotoMarkings → 8), чтобы
     * многокадровые письма (клиент снимает один шильдик с 4-8 ракурсов — типичный
     * кейс) шли через unified, а не падали в split-путь с дублями text/photo
     * (M-2026-2147: 6 фото энкодера → split → «Энкодер»+артикул vs «Энкодер (Лифт
     * OTIS…)»+null, дедуп не склеил из-за разных name).
     */
    private const MAX_UNIFIED_IMAGES = 8;

    /** Фото в одном запросе к модели и пачек на письмо; больше — не разбираем, в журнал. */
    private const PHOTO_BATCH = 8;

    private const MAX_PHOTO_BATCHES = 5;

    /** Новую пачку фото после этого времени не начинаем: разбор письма живёт 900 с (ParseRequestItemsJob). */
    private const PHOTO_BATCHES_SECONDS = 420;

    public function __construct(
        private OpenAIChatService $openai,
        private EmailTextCleanerService $cleaner = new EmailTextCleanerService(),
        private ?UrlExtractor $urlExtractor = null,
        private ?InboundUrlFetcherService $urlFetcher = null,
    ) {}

    /**
     * Единая точка входа: получить список позиций из файла.
     *
     * Для docx/pdf с таблицами внутри фреймов/текстбоксов любой текстовый
     * экстрактор ломает колоночное выравнивание (qty уезжает в отдельный блок,
     * GPT теряет привязку). Поэтому для docx и pdf пробуем Vision-путь —
     * рендерим страницы в PNG и отдаём GPT-4o Vision, он читает таблицу визуально.
     *
     * Для xlsx — сразу текстовый путь (нет фреймов).
     * Если Vision не сработал (нет бинарей, GPT вернул пусто) — fallback на текст.
     *
     * @return array<array{name: string, brand: ?string, article: ?string, qty: float, unit: string, note: ?string}>
     */
    public function parseItemsFromFile(UploadedFile $file): array
    {
        $ext = strtolower($file->getClientOriginalExtension());

        if (in_array($ext, ['docx', 'pdf'], true)) {
            // Эталонный текст: GPT-Vision путает мелкие символы в артикулах
            // (B↔0, *↔x, ASA↔A5A), а текстовый экстрактор их читает правильно —
            // просто теряет колоночное выравнивание. Передадим Vision и картинку
            // (для структуры qty↔строка), и текст (как словарь точных артикулов/названий).
            $referenceText = null;
            try {
                $referenceText = $this->extractTextFromFile($file);
            } catch (\Throwable $e) {
                Log::info('parseItemsFromFile: no reference text', [
                    'file' => $file->getClientOriginalName(),
                    'error' => $e->getMessage(),
                ]);
            }

            try {
                $images = $ext === 'pdf'
                    ? $this->pdfToImages($file->getRealPath())
                    : $this->docxToImagesViaAbiword($file);

                if (!empty($images)) {
                    $items = $this->parseItemsFromImages($images, $referenceText);
                    if (!empty($items)) {
                        Log::info('Items parsed via Vision', [
                            'file' => $file->getClientOriginalName(),
                            'ext' => $ext,
                            'pages' => count($images),
                            'items_count' => count($items),
                            'has_reference_text' => $referenceText !== null,
                        ]);
                        return $items;
                    }
                }
                Log::info('Vision path returned empty, falling back to text', [
                    'file' => $file->getClientOriginalName(),
                    'ext' => $ext,
                ]);
            } catch (\Throwable $e) {
                Log::warning('Vision path failed, falling back to text', [
                    'file' => $file->getClientOriginalName(),
                    'ext' => $ext,
                    'error' => $e->getMessage(),
                ]);
            }

            // Fallback: если эталонный текст у нас уже есть — используем его напрямую
            if ($referenceText !== null && mb_strlen(trim($referenceText)) >= 10) {
                return $this->parseFileTextInChunks($referenceText, $file->getClientOriginalName());
            }
        }

        $text = $this->extractTextFromFile($file);
        return $this->parseFileTextInChunks($text, $file->getClientOriginalName());
    }

    /** Строк таблицы на один вызов модели и потолок символов части. */
    private const FILE_CHUNK_LINES = 30;

    private const FILE_CHUNK_CHARS = 18000;

    /**
     * Текст файла (таблица/ТЗ) — частями по FILE_CHUNK_LINES строк с первой строкой (шапкой)
     * в каждой части. Одним вызовом длинный перечень модель обрывает: ТЗ ДМА на 190 строк
     * (MZ2026-00483, 09.11.2026) давало 60 позиций из xlsx и 56 из docx. Короткий текст —
     * одним вызовом, как раньше.
     *
     * @return array<array{name: string, brand: ?string, article: ?string, qty: float, unit: string, note: ?string}>
     */
    private function parseFileTextInChunks(string $text, string $fileName = ''): array
    {
        $lines = array_values(array_filter(explode("\n", $text), fn ($l) => trim($l) !== ''));
        if (count($lines) <= self::FILE_CHUNK_LINES + 1 && mb_strlen($text) <= self::FILE_CHUNK_CHARS) {
            return $this->parseItemsWithGPT($text);
        }

        // Разделы «Приложение №N»: реестр лифтов / адресный перечень — оборудование заказчика, не заказ
        // (MZ2026-00989: «Плата DCD-23» 9 шт по числу лифтов). Повтор перечня в нескольких приложениях
        // (MZ2026-02949) ловит dropRepeatedDocumentLists по номеру раздела.
        $docHead = array_shift($lines);
        $sections = self::documentSections($lines);
        $chunks = [];
        $skipped = [];
        foreach ($sections as $si => $sec) {
            if (count($sections) > 1 && self::isRegistrySection($sec['title'])) {
                $skipped[] = mb_substr($sec['title'], 0, 80);

                continue;
            }
            // Шапка части — последняя шапка таблицы ДО первой строки части (если часть сама с неё начинается — не нужна).
            $tableHead = null;
            $chunkHead = null;
            $current = [];
            $length = 0;
            foreach ($sec['lines'] as $line) {
                if ($current !== [] && (count($current) >= self::FILE_CHUNK_LINES || $length + mb_strlen($line) > self::FILE_CHUNK_CHARS)) {
                    $chunks[] = ['section' => $si, 'title' => $sec['title'], 'head' => $chunkHead, 'lines' => $current];
                    $current = [];
                    $length = 0;
                }
                if ($current === []) {
                    $chunkHead = self::looksLikeTableHeader($line) ? null : $tableHead;
                }
                if (self::looksLikeTableHeader($line)) {
                    $tableHead = $line;
                }
                $current[] = $line;
                $length += mb_strlen($line) + 1;
            }
            if ($current !== []) {
                $chunks[] = ['section' => $si, 'title' => $sec['title'], 'head' => $chunkHead, 'lines' => $current];
            }
        }

        $items = [];
        $total = count($chunks);
        foreach ($chunks as $i => $c) {
            $part = "(Фрагмент ".($i + 1)." из {$total} длинного документа"
                .($c['title'] !== '' ? "; раздел: «".mb_substr($c['title'], 0, 120)."»" : '')
                ."; извлеки позиции только из строк этого фрагмента)\n".$docHead."\n"
                .($c['head'] ? "Шапка таблицы: ".$c['head']."\n" : '').implode("\n", $c['lines']);
            foreach ($this->parseItemsWithGPT($part) as $it) {
                $it['__section'] = $c['section'];
                $items[] = $it;
            }
        }

        Log::info('parseItemsFromFile: parsed in chunks', [
            'file' => $fileName,
            'lines' => count($lines) + 1,
            'sections' => count($sections),
            'skipped_sections' => $skipped,
            'chunks' => $total,
            'items' => count($items),
        ]);

        return $items;
    }

    /**
     * Разделы документа по заголовкам «Приложение №N» (первый раздел — всё до первого приложения).
     *
     * @param  list<string>  $lines
     * @return list<array{title: string, lines: list<string>}>
     */
    public static function documentSections(array $lines): array
    {
        $sections = [['title' => '', 'lines' => []]];
        foreach ($lines as $line) {
            if (preg_match('/^\s*Приложени[ея]\s*№?\s*\d+/iu', $line)) {
                $sections[] = ['title' => trim($line), 'lines' => []];
            }
            $last = array_key_last($sections);
            $sections[$last]['lines'][] = $line;
            // Название раздела — заголовок и следующая строка («Приложение №1» / «Реестр лифтов»).
            if (count($sections[$last]['lines']) === 2 && $sections[$last]['title'] !== '') {
                $sections[$last]['title'] .= ' '.trim($line);
            }
        }

        return array_values(array_filter($sections, fn ($s) => $s['lines'] !== []));
    }

    /** Раздел-реестр оборудования заказчика (не заказ): «Реестр лифтов», «Адресный перечень», «Список объектов». */
    public static function isRegistrySection(string $title): bool
    {
        // «Перечень объектов закупки» — это и есть заказ (MZ2026-02949), не реестр.
        if (preg_match('/закупк|поставк|товар|запасн|зап\.\s*част|спецификац/iu', $title)) {
            return false;
        }

        return (bool) preg_match('/реестр|адресн\p{L}*\s+(?:перечень|список)|(?:перечень|список)\s+(?:лифтов|объектов|адресов|оборудования\s+заказчика)/iu', $title);
    }

    /** Строка-шапка таблицы: «Наименование … Кол-во / Ед. изм.». */
    public static function looksLikeTableHeader(string $line): bool
    {
        return (bool) preg_match('/наименовани/iu', $line) && (bool) preg_match('/кол(?:-?во|ичеств)|ед\.?\s*изм/iu', $line);
    }
    /**
     * Извлечь текст из загруженного файла.
     */
    public function extractTextFromFile(UploadedFile $file): string
    {
        $ext = strtolower($file->getClientOriginalExtension());

        $text = match ($ext) {
            'pdf' => $this->extractFromPdf($file),
            'docx' => $this->extractFromDocx($file),
            'doc' => $this->extractFromDoc($file),
            'xlsx', 'xls' => $this->extractFromExcel($file),
            default => throw new \RuntimeException("Неподдерживаемый формат: {$ext}"),
        };

        if (mb_strlen(trim($text)) < 10) {
            throw new \RuntimeException('Не удалось извлечь текст из файла');
        }

        return $text;
    }

    /**
     * GPT-парсинг: извлечь список позиций из текста.
     *
     * Текст должен быть УЖЕ очищен через `EmailTextCleanerService` (для inbound)
     * или из структурного файла (для PDF/DOCX/XLSX). System-message содержит
     * полный набор правил v5 (см. App\Prompts\Mail\ParseItemsPrompt).
     *
     * Опциональные subject и fromEmail отдаются OTDЕЛЬНЫМИ секциями user-prompt'а,
     * чтобы GPT не путал «Тему» с источником позиций (см. правило subject в промпте).
     *
     * @return array<array{name: string, brand: ?string, article: ?string, qty: float, unit: string, note: ?string}>
     */
    public function parseItemsWithGPT(
        string $text,
        ?string $subject = null,
        ?string $fromEmail = null,
        ?string $fromName = null,
        ?string $linkedUrlsText = null,
    ): array {
        $userPrompt = $this->buildInboundUserPrompt($text, $subject, $fromEmail, $fromName, $linkedUrlsText);

        $result = $this->openai->chat(
            [
                ['role' => 'system', 'content' => ParseItemsPrompt::systemMessage()],
                ['role' => 'user', 'content' => $userPrompt],
            ],
            config('services.openai.parsing_model'),
            ['response_format' => ['type' => 'json_object'], 'temperature' => 0],
        );

        $parsed = json_decode($result['content'], true);
        $items = $parsed['items'] ?? [];
        $ia = $parsed['invoice_analysis'] ?? null;

        // Полная диагностика raw LLM-ответа парсера: всегда логируем, чтобы
        // отслеживать multi-invoice кейсы и schema compliance промпта.
        // items_brief — article+qty+invoice_index по каждой позиции, этого
        // достаточно чтобы понять что вернул LLM до пост-обработки.
        $itemsBrief = array_map(function ($it) {
            return [
                'article' => $it['article'] ?? null,
                'qty' => $it['qty'] ?? null,
                'invoice_index' => $it['invoice_index'] ?? null,
            ];
        }, $items);
        // warning, а не info — на проде LOG_LEVEL может быть выше info
        // (warning/error), и info-сообщения теряются. Это временная
        // диагностика multi-invoice парсинга, потом можно вернуть на info.
        Log::warning('parseItemsFromInbound: LLM response', [
            'subject_preview' => mb_substr((string) $subject, 0, 60),
            'invoice_analysis' => $ia,
            'items_count' => count($items),
            'items_brief' => $itemsBrief,
        ]);

        return array_values(array_filter(
            array_map(fn(array $item) => $this->normalizeParsedItem($item), self::splitMultiArticleItems($items)),
            fn ($i) => $i !== null,
        ));
    }

    /**
     * Собрать user-prompt секциями: ## ОТПРАВИТЕЛЬ / ## ТЕМА / ## ТЕКСТ
     * / ## ИЗВЛЕЧЁННЫЙ ТЕКСТ ИЗ ССЫЛОК (опционально).
     */
    private function buildInboundUserPrompt(
        string $text,
        ?string $subject,
        ?string $fromEmail,
        ?string $fromName,
        ?string $linkedUrlsText = null,
    ): string {
        $parts = [];

        if ($fromEmail || $fromName) {
            $sender = trim(($fromName ?: '') . ' <' . ($fromEmail ?: '') . '>');
            $parts[] = '## ОТПРАВИТЕЛЬ';
            $parts[] = $sender;
            $parts[] = '';
        }

        if ($subject !== null && trim($subject) !== '') {
            $parts[] = '## ТЕМА';
            $parts[] = trim($subject);
            $parts[] = '';
        }

        $parts[] = '## ТЕКСТ';
        $cleanText = trim($text);
        $parts[] = $cleanText !== '' ? $cleanText : '(тело письма пустое)';

        if ($linkedUrlsText !== null && trim($linkedUrlsText) !== '') {
            $parts[] = '';
            $parts[] = '## ИЗВЛЕЧЁННЫЙ ТЕКСТ ИЗ ССЫЛОК';
            $parts[] = trim($linkedUrlsText);
        }

        return implode("\n", $parts);
    }

    /**
     * Vision-парсинг: GPT-4o смотрит на изображения страниц и извлекает позиции.
     * Используется для docx/pdf с фреймовыми таблицами, которые разваливаются
     * при любом текстовом извлечении.
     *
     * Собираем payload вручную чтобы передать detail:high — без этого OpenAI
     * downscale-ит картинки, мелкий шрифт артикулов становится нечитаемым.
     *
     * Если $referenceText передан — кладём его в промпт как "словарь" точных
     * артикулов/названий (их читает текстовый парсер, но колонки qty сломаны).
     *
     * @param array<string> $images — data:image/png;base64,...
     * @return array<array{name: string, brand: ?string, article: ?string, qty: float, unit: string, note: ?string}>
     */
    private function parseItemsFromImages(array $images, ?string $referenceText = null): array
    {
        $images = array_slice($images, 0, 6); // cap 6 страниц
        $prompt = $this->buildItemsParsingPrompt(null, $referenceText);

        $content = [
            ['type' => 'text', 'text' => $prompt],
        ];
        foreach ($images as $img) {
            $content[] = [
                'type' => 'image_url',
                'image_url' => [
                    'url' => $img,
                    'detail' => 'high', // OpenAI не downscale-ит картинку
                ],
            ];
        }

        $result = $this->openai->chat(
            [['role' => 'user', 'content' => $content]],
            config('services.openai.vision_model'),
            [
                'temperature' => 0,
                'max_tokens' => 8192,
                'response_format' => ['type' => 'json_object'],
            ],
        );

        Log::info('parseItemsFromImages: GPT responded', [
            'pages' => count($images),
            'reference_text_chars' => $referenceText !== null ? mb_strlen($referenceText) : 0,
            'finish_reason' => $result['raw']['choices'][0]['finish_reason'] ?? null,
            'usage' => $result['usage'] ?? null,
        ]);

        $raw = $result['content'] ?? '';
        $parsed = json_decode($raw, true);
        $items = $parsed['items'] ?? [];

        // Diagnostic: что вернул Vision LLM ДО нормализации/фильтра.
        Log::info('parseItemsFromImages: LLM raw items', [
            'count' => count($items),
            'names' => array_map(fn ($it) => mb_substr((string) ($it['name'] ?? ''), 0, 80), $items),
        ]);

        return array_values(array_filter(
            array_map(fn(array $item) => $this->normalizeParsedItem($item), self::splitMultiArticleItems($items)),
            fn ($i) => $i !== null,
        ));
    }

    /**
     * Список prefix-patterns для определения услуг (доставка, монтаж, и т.п.).
     * Регистро-независимо, по началу name. Negative-exclusions («комплект»,
     * «материал») обрабатываются отдельно — это ТМЦ даже если в названии
     * есть service-слово.
     *
     * Используется в isServiceItem() для жёсткой код-side фильтрации
     * позиций-услуг, которые LLM иногда извлекает несмотря на промпт-правило.
     */
    private const SERVICE_PREFIX_PATTERNS = [
        '/^доставк/u',
        '/^транспортир/u',
        '/^экспедир/u',
        '/^логист/u',
        '/^самовывоз/u',
        '/^курьер/u',
        '/^погруз(к|ч)/u',
        '/^разгруз/u',
        '/^упаковк/u',
        '/^жёстк(ая|их|ой) упаковк/u',
        '/^обрешётк/u',
        // Только транспортный поддон: «Паллета B=1000мм … XOP-NC» — деталь траволатора (MZ2026-01167).
        '/^паллет\p{L}*\s*(?:$|поддон|транспортн|евро|деревян|для\s+(?:груз|отправк|упаковк))/u',
        '/^палетир/u',
        '/^маркировк[ао] груза/u',
        '/^страхован/u',
        '/^страховк/u',
        '/^каско /u',
        '/^оформлени/u',
        '/^сертификаци/u',
        '/^таможен/u',
        '/^монтаж\b/u',
        '/^демонтаж\b/u',
        '/^пусконаладк/u',
        '/^установк[ао]\b/u',
        '/^шефмонтаж/u',
        '/^техобслуж/u',
        '/^то\b/u',
        // «Сервисный прибор Orona», «Сервистул» — товар (MZ2026-01896, MZ2026-01518); услуга — обслуживание/работы.
        '/^сервисн\p{L}*\s+(?:обслуживан|работ|выезд|ремонт|услуг)/u',
        '/^диагностик/u',
        '/^освидетельствован/u',
        '/^экспертиз/u',
        '/^замер/u',
        '/^подъ[её]м (на|до) этаж/u',
        '/^забор груза/u',
        '/^терминал (отправит|получат)/u',
    ];

    /**
     * Определить, является ли позиция услугой (не-ТМЦ).
     *
     * LLM иногда извлекает строки «Доставка», «Монтаж», «Упаковка» из
     * счёта/КП как товарные позиции, несмотря на промпт-правило. Жёсткий
     * regex-фильтр надёжнее.
     *
     * Negative-exclusions (ТМЦ даже если в названии service-слово):
     *   - «комплект» / «ремкомплект» — это набор крепежа/деталей;
     *   - «материал» / «материалы» — клиент покупает материал, не услугу;
     *   - доменные слова лифтового/эскалаторного оборудования — это деталь,
     *     даже если первое слово name'а совпадает с услугой. Кейс
     *     M-2026-2102 «Паллета траволатора Doppler» (2026-05-28): паттерн
     *     `^паллет` ловил позицию как транспортный поддон, хотя «паллета
     *     траволатора» — это плоская несущая пластина дорожки.
     */
    /** Бонусная карта клиента: «Бонусная карта №20006176», «Б.карта 10000519», «Карта 20001012». */
    public static function isBonusCard(?string $name): bool
    {
        // «Карта ЩЛЗ 10000036» — допускаем одно короткое слово перед номером.
        return (bool) preg_match('/^(?:бонусн\p{L}*\s+|б\.\s*)?карт[аы]\b(?:\s+\p{L}{1,4})?[^\p{L}]*(?:№\s*)?\d{6,}|^(?:бонусн\p{L}*\s+карт|б\.\s*карт)/iu', trim((string) $name));
    }

    public static function isServiceItem(?string $name): bool
    {
        $name = mb_strtolower(trim((string) $name));
        if ($name === '') {
            return false;
        }
        if (preg_match('/\b(комплект|ремкомплект|материал)\b/u', $name)) {
            return false;
        }
        // Однозначные услуги — до лифтового whitelist: «Модернизация лифтов» (MZ2026-02184) проходила как деталь.
        if (preg_match('/^(?:модернизац|капремонт|капитальн\p{L}*\s+ремонт|техническ\p{L}*\s+обслуживан)/u', $name)) {
            return true;
        }
        // Код детали в названии (наш M-артикул, OEM-код из букв и цифр) — товар, не услуга.
        if (preg_match('/(?<![\p{L}\p{N}])(?:m\d{4,6}|[a-z]{2,}[-\s]?\d{3,}[a-z0-9-]*)(?![\p{L}\p{N}])/u', $name)) {
            return false;
        }
        if (preg_match('/\b(прибор|инструмент|тестер|пульт|tool)\b|сервистул/u', $name)) {
            return false;
        }
        // Доменный whitelist: если в name'е есть слово из лифтово-эскалаторной
        // лексики — это деталь оборудования. Зеркалит whitelist в
        // ParseItemsUnifiedPrompt; держим оба слоя синхронно.
        if (preg_match('/\b(траволатор|травалатор|травелатор|эскалатор|лифт|лебёдк|кабин|шахт|противовес|подъёмник|ступен|поручен|гребёнк|канат\s*тягов)/u', $name)) {
            return false;
        }
        foreach (self::SERVICE_PREFIX_PATTERNS as $p) {
            if (preg_match($p, $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Вложение — НАШ ЖЕ исходящий документ (КП/счёт), приложенный клиентом?
     * Клиент часто прикладывает наш КП обратно (пост-продажа: «пришлите
     * договор»), и парсер извлекал его позиции как новую заявку (M-2026-11637).
     * По имени файла: «Предложение МЗ-362628 …», «Счёт … МЗ-…», «МЗ-NNNNN».
     */
    private function isOwnOutboundDocument(?string $filename): bool
    {
        $f = mb_strtolower(trim((string) $filename));
        if ($f === '') {
            return false;
        }

        return preg_match('/предложение\s*мз[-\s№]*\d{3,}/u', $f) === 1
            || preg_match('/(сч[её]т|инвойс)\b.*мз[-\s№]*\d{3,}/u', $f) === 1
            || preg_match('/\bмз-\d{5,}\b/u', $f) === 1;
    }

    /**
     * Нормализация одной позиции перед возвратом в UI/БД.
     * name ≤ 250 символов — ограничение varchar(255) в БД.
     * Возвращает null если позиция — услуга (доставка/монтаж/упаковка) —
     * такие отфильтровываются на стороне caller'а (см. callers
     * array_map → array_filter null).
     */
    /**
     * Разрезать позицию, в которую попало несколько НАШИХ артикулов.
     *
     * Клиент пишет «M00839, M00840 Цепь привода поручня 103 зв+замок», и
     * парсер иногда отдаёт это одной строкой. Заявка выглядит однострочной,
     * менеджер видит одну позицию вместо двух, а в КП уезжает половина
     * запроса (кейсы M-2026-15853, M-2026-16171).
     *
     * Режем только по НАШИМ M-кодам: они однозначны и ведут ровно к одной
     * позиции каталога. OEM-коды в одной строке трогать нельзя — «FAA24350BL2»
     * рядом с M-кодом это тот же товар, а не второй.
     *
     * Количество копируем в каждую строку: сколько чего именно, знает только
     * автор письма, и додумывать здесь нельзя. Зато количество по фразам
     * вроде «103 зв» теперь разбирает сама модель (см. ParseItemsPrompt).
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    /**
     * Запрос с фото позиций — двум моделям (services.routerai.vision_cross_check, первая — основная).
     * Возвращает ответ основной, позиции второй и нужна ли сверка (нет — настроена одна модель или RouterAI выключен).
     * Сверка нужна, а позиций null — второй проверки не было: вторая не ответила или на оба запроса ответила одна модель.
     *
     * @param  list<array<string, mixed>>  $messages
     * @param  array<string, mixed>  $options
     * @return array{0: array{content: string, usage: array, raw: array}, 1: ?list<array<string, mixed>>, 2: bool}
     */
    private function visionChat(array $messages, array $options): array
    {
        $model = (string) config('services.openai.vision_model');
        $pair = array_values(array_filter(array_map('trim', explode(',', (string) config('services.routerai.vision_cross_check', '')))));
        if (count($pair) < 2 || ! app(\App\Services\AI\RouterAiGateway::class)->enabled()) {
            return [$this->openai->chat($messages, $model, $options), null, false];
        }

        $primary = $this->openai->chat($messages, $model, $options + ['routerai_model' => $pair[0]]);
        try {
            $check = $this->openai->chat($messages, $model, $options + ['routerai_model' => $pair[1]]);
            $items = json_decode((string) ($check['content'] ?? ''), true)['items'] ?? null;
            $answered = (string) ($primary['raw']['model'] ?? $pair[0]);
            if (\App\Services\AI\RouterAiGateway::sameModel($answered, (string) ($check['raw']['model'] ?? $pair[1]))) {
                Log::warning('visionChat: both answers are from one model — articles not cross-checked', ['model' => $answered]);
                $items = null;
            }
        } catch (\Throwable $e) {
            Log::warning('visionChat: second model failed — articles not cross-checked', ['model' => $pair[1], 'error' => mb_substr($e->getMessage(), 0, 300)]);
            $items = null;
        }

        return [$primary, is_array($items) ? array_values(array_filter($items, 'is_array')) : null, true];
    }

    /**
     * Артикул, прочитанный с фото, — только если вторая модель прочитала его так же (MZ2026-03100:
     * DeepSeek выдумал KONE-код KM8534910, на этикетке FCU0735FI10). Код, который есть в тексте письма
     * ($text), проверять не нужно. Не совпало — артикула нет, оба прочтения — в заметке позиции, чтобы
     * менеджер посмотрел фото сам. Второй проверки не было ($verifierItems = null) — артикул остаётся, но с заметкой:
     * менеджер сверит, а автоматическое КП с непроверенным артикулом не уйдёт (AutoQuoteRuleService).
     *
     * @param  list<array<string, mixed>>  $items  позиции основной модели (сырые, с image_index)
     * @param  list<array<string, mixed>>|null  $verifierItems  позиции второй модели; null — проверки не было
     * @return list<array<string, mixed>>
     */
    public static function keepAgreedArticles(array $items, ?array $verifierItems, string $text = ''): array
    {
        $norm = fn (string $s): string => (string) preg_replace('/[^A-Z0-9]/', '', strtr(mb_strtoupper($s), [
            'А' => 'A', 'В' => 'B', 'Е' => 'E', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O', 'Р' => 'P', 'С' => 'C', 'Т' => 'T', 'Х' => 'X', 'У' => 'Y',
        ]));
        $split = fn ($article): array => array_values(array_filter(array_map('trim', preg_split('/[,;]+/u', (string) $article) ?: [])));
        $haystack = $norm($text);
        $theirs = [];
        foreach ($verifierItems ?? [] as $v) {
            foreach ($split($v['article'] ?? '') as $code) {
                $n = $norm($code);
                if ($n !== '') {
                    $theirs[$n] = true;
                }
            }
        }
        $agreed = function (string $code) use ($norm, $haystack, $theirs): bool {
            $n = $norm($code);
            if ($n === '' || (strlen($n) >= 4 && str_contains($haystack, $n)) || isset($theirs[$n])) {
                return true;
            }
            foreach (array_keys($theirs) as $t) {
                $short = strlen($t) < strlen($n) ? $t : $n;
                if (strlen($short) >= 6 && (str_contains($t, $n) || str_contains($n, $t))) {
                    return true;
                }
            }

            return false;
        };

        foreach ($items as $i => $item) {
            $codes = $split($item['article'] ?? '');
            if ($codes === []) {
                continue;
            }
            $kept = array_values(array_filter($codes, $agreed));
            if (count($kept) === count($codes)) {
                continue;
            }
            $dropped = array_values(array_diff($codes, $kept));
            if ($verifierItems === null) {
                $items[$i]['note'] = trim(((string) ($item['note'] ?? '')).' Маркировка «'.implode(', ', $dropped).'» прочитана с фото без второй проверки — сверьте с фото.');

                continue;
            }
            $other = collect($verifierItems)
                ->filter(fn ($v) => ($v['image_index'] ?? null) === ($item['image_index'] ?? null))
                ->pluck('article')->filter()->implode(', ');
            $items[$i]['article'] = $kept !== [] ? implode(', ', $kept) : null;
            $items[$i]['note'] = trim(((string) ($item['note'] ?? '')).' Маркировка с фото не подтверждена: «'.implode(', ', $dropped).'»'
                .($other !== '' ? ', вторая модель прочитала «'.$other.'»' : '').' — сверьте с фото.');
            Log::info('keepAgreedArticles: photo article not confirmed by the second model', [
                'name' => mb_substr((string) ($item['name'] ?? ''), 0, 80),
                'dropped' => $dropped,
                'second_model' => $other,
            ]);
        }

        return $items;
    }

    public static function splitMultiArticleItems(array $items): array
    {
        $out = [];

        foreach ($items as $item) {
            $codes = self::ownSkusIn((string) ($item['article'] ?? ''));
            if (count($codes) < 2) {
                $out[] = $item;

                continue;
            }
            // «Ролик M06097 или поддерживающий ролик M00055 — 6 шт» — варианты одной потребности, не две позиции
            // по 6 шт (MZ2026-03291, MZ2026-03324): первый код — артикул, остальные — в примечание.
            if (preg_match('/(?<!\p{L})(?:или|либо|or)(?!\p{L})/iu', ($item['name'] ?? '').' '.($item['article'] ?? '').' '.($item['note'] ?? ''))) {
                $item['article'] = $codes[0];
                $item['note'] = trim((string) ($item['note'] ?? '').' Альтернатива: '.implode(', ', array_slice($codes, 1)).'.');
                $out[] = $item;

                continue;
            }

            Log::info('splitMultiArticleItems: одна строка на несколько артикулов', [
                'article' => mb_substr((string) $item['article'], 0, 80),
                'codes' => $codes,
            ]);

            foreach ($codes as $code) {
                $copy = $item;
                $copy['article'] = $code;
                // Помечаем происхождение: позиция получена резкой, и если
                // количество у строк разное, менеджер увидит это в заметке.
                $copy['note'] = trim((string) ($item['note'] ?? '').' Из строки «'.mb_substr((string) $item['article'], 0, 60).'»');
                $out[] = $copy;
            }
        }

        return $out;
    }

    /**
     * Наши артикулы в строке: M + 4–6 цифр, без повторов и в порядке текста.
     *
     * @return array<int, string>
     */
    public static function ownSkusIn(string $text): array
    {
        if (! preg_match_all('/\bM\d{4,6}\b/iu', $text, $m)) {
            return [];
        }

        return array_values(array_unique(array_map('mb_strtoupper', $m[0])));
    }

    private function normalizeParsedItem(array $item): ?array
    {
        $rawName = trim((string) ($item['name'] ?? ''));
        if ($this->isServiceItem($rawName)) {
            Log::info('normalizeParsedItem: service item filtered', [
                'name' => mb_substr($rawName, 0, 100),
            ]);
            return null;
        }
        // Явный ноль — строку не заказывают (столбец «КП 1: 0», MZ2026-02496); количество не указано — промпт ставит 1.
        if (array_key_exists('qty', $item) && is_numeric($item['qty']) && (float) $item['qty'] <= 0) {
            Log::info('normalizeParsedItem: zero quantity line skipped', ['name' => mb_substr($rawName, 0, 100)]);

            return null;
        }
        // Бонусная карта клиента — не товар («Б.карта 10000519», MZ2026-03428). Если к ней прилип наш артикул
        // (MZ2026-02429: «Карта 20001012» с артикулом «M20684, 20001012») — это товар без названия.
        if (self::isBonusCard($rawName)) {
            $skus = self::ownSkusIn((string) ($item['article'] ?? ''));
            if ($skus === []) {
                Log::info('normalizeParsedItem: bonus card skipped', ['name' => mb_substr($rawName, 0, 100)]);

                return null;
            }
            $item['name'] = 'Позиция '.implode(', ', $skus);
            $item['article'] = implode(', ', $skus);
        }

        // Phase 2.0+ : `category` (coarse, 19 значений) идёт от ParseItemsPrompt.
        // Валидируем против CoarseCategories::ALL — мусорные / новые значения
        // ставим в null, чтобы CategoryRefinementService уехал в fallback,
        // а не упал на whereHas с неизвестным coarse.
        $category = !empty($item['category']) ? trim($item['category']) : null;
        if ($category !== null && ! \App\Constants\CoarseCategories::isValid($category)) {
            $category = null;
        }

        // invoice_index — 1-based индекс счёта/КП к которому относится позиция,
        // когда клиент в одном письме просит несколько счетов (см. multi-invoice
        // секцию в ParseItemsPrompt). LLM проставляет 1/2/3... для каждой
        // позиции внутри своего блока. Default = 1 (один счёт).
        // Используется в dedupeWithinList: дубль article+qty с разным
        // invoice_index сохраняется, с одинаковым — режется.
        $invoiceIndex = isset($item['invoice_index']) && is_numeric($item['invoice_index'])
            ? max(1, (int) $item['invoice_index'])
            : 1;

        // Мерные позиции: length / length_unit от LLM-парсера приходят
        // структурированно (ParseItemsPrompt v6). Раньше вторая размерность
        // лежала текстом в note → supplier_note. Теперь:
        //   length      → parsed_length (decimal:3)
        //   length_unit → parsed_length_unit (string)
        // Защита от мусора: length должен быть положительное число, иначе null.
        $rawLength = $item['length'] ?? null;
        $length = (is_numeric($rawLength) && (float) $rawLength > 0)
            ? (float) $rawLength
            : null;
        $rawLengthUnit = $item['length_unit'] ?? null;
        $lengthUnit = ($length !== null && is_string($rawLengthUnit) && trim($rawLengthUnit) !== '')
            ? trim($rawLengthUnit)
            : null;
        // Если length есть, но length_unit пустой — сбрасываем length тоже,
        // не сохраняем «43.56» без единицы измерения.
        if ($lengthUnit === null) {
            $length = null;
        }

        return [
            'name' => mb_substr(trim($item['name'] ?? ''), 0, 250),
            'brand' => !empty($item['brand']) ? trim($item['brand']) : null,
            'article' => !empty($item['article']) ? trim($item['article']) : null,
            'qty' => max(0.01, (float) ($item['qty'] ?? 1)),
            'unit' => trim($item['unit'] ?? 'шт.'),
            'length' => $length,
            'length_unit' => $lengthUnit,
            'category' => $category,
            'note' => !empty($item['note']) ? trim($item['note']) : null,
            'invoice_index' => $invoiceIndex,
            // Phase 2: для не-vision источников (text/документ) остаётся null;
            // parseItemsFromPhotoMarkings выставит позже через mapping
            // image_index → email_attachments.id.
            'email_attachment_id' => isset($item['email_attachment_id']) && is_int($item['email_attachment_id'])
                ? $item['email_attachment_id']
                : null,
            // Все фото позиции (ракурсы, замеры, шильдик), главное первым — RequestItemPersister привяжет их.
            'email_attachment_ids' => self::photoIds($item),
        ];
    }

    /**
     * Фото позиции: главное первым, затем остальные (из image_indexes) — без повторов. Несколько позиций-
     * источников (дедуп, сведение) — фото всех.
     *
     * @param  array<string, mixed>  ...$items
     * @return list<int>
     */
    public static function photoIds(array ...$items): array
    {
        $ids = [];
        foreach ($items as $item) {
            foreach (array_merge([$item['email_attachment_id'] ?? null], (array) ($item['email_attachment_ids'] ?? [])) as $id) {
                if (is_int($id) && $id > 0 && ! in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }

    /**
     * image_index (главное) + image_indexes (все фото позиции) → id вложений, главное первым.
     *
     * @param  array<string, mixed>  $item
     * @param  list<int|null>  $attachmentIds
     * @return array{0: ?int, 1: list<int>}
     */
    public static function photoAttachments(array $item, array $attachmentIds): array
    {
        $at = fn ($idx) => is_int($idx) && $idx >= 0 && $idx < count($attachmentIds) ? ($attachmentIds[$idx] ?? null) : null;
        $main = $at($item['image_index'] ?? null);
        $all = array_map($at, array_merge([$item['image_index'] ?? null], array_values((array) ($item['image_indexes'] ?? []))));
        $all = array_values(array_unique(array_filter($all, fn ($id) => is_int($id))));
        if ($main === null && $all !== []) {
            $main = $all[0]; // главное не названо, а фото позиции есть — первое из них
        }

        return [$main, $all];
    }

    /**
     * Общий промпт парсинга позиций. Если $text передан — работаем с текстом
     * (text-chat), иначе режим Vision — GPT сам смотрит на таблицу на изображении.
     * $referenceText (только для Vision) — сырой текст документа как словарь
     * точных артикулов/названий (Vision читает мелкий шрифт ненадёжно).
     */
    private function buildItemsParsingPrompt(?string $text = null, ?string $referenceText = null): string
    {
        if ($text !== null) {
            return "Ты — парсер заявок на запасные части лифтового и эскалаторного оборудования.\n"
                . "Извлеки все товарные позиции из текста документа.\n\n"
                . "ТЕКСТ:\n{$text}\n\n"
                . $this->promptFieldsAndRules();
        }

        $intro = "Ты — парсер заявок на запасные части лифтового и эскалаторного оборудования.\n"
            . "На изображении (1 или несколько страниц) — таблица заявки с колонками\n"
            . "«№», «Наименование», «Кол-во», «Ед. изм.». Колонка «Кол-во» обычно справа,\n"
            . "часто с серой/цветной заливкой — это НЕ артикул, а количество штук.\n"
            . "Извлеки ВСЕ строки таблицы как отдельные позиции (не пропускай ни одной).\n\n";

        if ($referenceText !== null && mb_strlen(trim($referenceText)) >= 10) {
            // Обрезаем, чтобы не раздувать токены (типичная заявка 5-8 кБ).
            $ref = mb_substr(trim($referenceText), 0, 12000);
            $intro .= "ОПОРНЫЙ ТЕКСТ (извлечён из исходного файла программно; названия и\n"
                . "артикулы в нём ТОЧНЫЕ посимвольно, но колонки qty/ед. могут быть\n"
                . "перемешаны — не опирайся на порядок qty, бери его с изображения):\n"
                . "```\n{$ref}\n```\n\n"
                . "Правила: названия и артикулы копируй ДОСЛОВНО из опорного текста.\n"
                . "Если на изображении видишь слово или артикул, которого нет в опорном\n"
                . "тексте — это ошибка визуального распознавания, используй вариант из текста.\n"
                . "Количество (qty), единицу измерения и порядок строк бери с изображения.\n\n";
        } else {
            $intro .= "Названия и артикулы копируй ПОСИМВОЛЬНО с изображения:\n"
                . "• не додумывай буквы/цифры; если символ не читается — оставь как видишь\n"
                . "• не путай похожие символы: B↔8↔0, O↔0, I↔1, латиницу и кириллицу\n"
                . "  (С/C, А/A, В/B, О/O, Р/P, Н/H, Х/X, М/M, Т/T, К/K, Е/E)\n"
                . "• не заменяй '*' на 'x', 'X' на '×', дефис на тире\n"
                . "• если артикул разорван переносом строки — склей без пробелов\n\n";
        }

        $intro .= "КОЛОНКА «Кол-во» на таблицах с многострочными названиями:\n"
            . "• для каждой позиции qty — это число, стоящее напротив её ПЕРВОЙ строки названия\n"
            . "  (на уровне начала строки «№» в первой колонке)\n"
            . "• если qty выглядит смещённым вверх/вниз относительно названия — проверь,\n"
            . "  не относится ли оно к соседней позиции\n"
            . "• номер позиции в первой колонке — это НЕ qty\n\n";

        return $intro . $this->promptFieldsAndRules();
    }

    private function promptFieldsAndRules(): string
    {
        return <<<'PROMPT'
═══ ПОЛЯ ═══

- name: ПОЛНОЕ и САМОДОСТАТОЧНОЕ название — тип + бренд + ключевые параметры,
  без которых нельзя подобрать товар (размеры, мощность, серия, модель и т.п.).
  ✅ "Порог ДШ Sigma 1600×105×25мм телескопический"
  ✅ "Двигатель Dunkermotoren GR 63X55 24В 70Вт"
  ✅ "Шкив канатоведущий 550х4х12 для лебедки Montanari (КМЗ), конус 82х72 мм"
  ❌ "Порог ДШ Sigma" (нет размеров)
  ❌ "Шкив (наружный диаметр.../число канатов.../...)" (дубли пояснений)
  Максимум 200 символов. БЕЗ дублирования. БЕЗ пояснений в скобках к числовым параметрам.
- brand: марка лифта/эскалатора или производитель детали (Siemens, Otis, Sigma, Donghua...). Если нет — null.
- article: артикул/код товара ДОСЛОВНО (иначе null). Альтернативные артикулы в одном поле через ", ".
- qty: количество — ЧИСЛО из колонки «Кол-во». Если в документе явно число — бери его. qty=1 только если в документе явно стоит 1 или количество не указано вообще.
- unit: единица измерения (шт., компл., м., п.м., кг, л). Если в заявке указано "компл.", "м", "кг" — используй, НЕ заменяй на "шт.".
- note: СТРОГО вторая физическая размерность на единицу, когда qty ≠ физическая длина/масса.
  Формат: "X [единица] каждый/каждая" или "на X [единица]".
  ✅ "25.2 м каждый", "113 м каждый", "на 67 ступеней", "по 10кг"
  ❌ артикулы, серии (ARES, SCE, FBA24350AM2), бренды, модели — это в article/brand/name
  ❌ требования совместимости, уточнения — если нет размерности, note=null
  Если второй размерности нет — null.

═══ ПРАВИЛА ПАРСИНГА ═══

1. Каждая строка таблицы / пункт списка = отдельная позиция. НЕ объединяй похожие.
2. Сохраняй оригинальные названия и артикулы ДОСЛОВНО.
3. Пропускай заголовки таблиц, итоги, пустые строки, реквизиты.
4. Если бренд упомянут в названии — вынеси в brand.
5. Если артикул и название в одной ячейке — раздели.

6. ПОВТОРЯЮЩИЕСЯ ПОЗИЦИИ — не дублируй, определи правильное количество:
   а) ОДИНАКОВОЕ количество при каждом повторении → qty = число повторений,
      длина/вес → в note. Пример: "Ремень 113м" × 3 → qty=3 шт., note="113 м каждый".
      ❌ qty=339 (не суммируй).
   б) РАЗНОЕ количество → бери последнее (клиент исправил).
   в) Товар с двумя размерностями (канат/ремень/поручень/цепь/труба/кабель/профиль
      × число штук по X м) → qty=штуки, unit="шт.", note="X м каждый".

7. ПЕРЕЧИСЛЕНИЕ ВАРИАНТОВ через "каждого"/"каждый"/"по X шт." — отдельная позиция
   на каждый вариант. Технические параметры, общие для всех — в name каждой.
   Пример: «чиклет с цифрами 1, 2, 3, каждого по 1 шт» → 3 позиции.
   Исключение: перечисление ПАРАМЕТРОВ одного товара («ремень длиной 100м и шириной 25мм») → 1 позиция.

═══ ФОРМАТ ОТВЕТА ═══

Строго JSON без markdown:
{"items": [{"name": "...", "brand": "...", "article": "...", "qty": 1, "unit": "шт.", "note": null}]}
PROMPT;
    }

    /**
     * docx → abiword PDF → pdftoppm PNG → массив base64 изображений.
     * null/[] если abiword/pdftoppm недоступны или конвертация провалилась.
     *
     * @return array<string> data:image/png;base64,... (или пустой массив)
     */
    private function docxToImagesViaAbiword(UploadedFile $file): array
    {
        if (!function_exists('exec')
            || in_array('exec', array_map('trim', explode(',', ini_get('disable_functions'))))) {
            return [];
        }

        $abiword = $this->findBinary('abiword', ['/usr/bin/abiword', '/usr/local/bin/abiword']);
        if (!$abiword) {
            return [];
        }
        $verify = [];
        $vCode = -1;
        @exec(escapeshellcmd($abiword) . ' --version 2>&1', $verify, $vCode);
        if ($vCode !== 0) {
            return [];
        }

        $tmpDir = sys_get_temp_dir() . '/docx_vision_' . uniqid();
        if (!@mkdir($tmpDir, 0755, true)) {
            return [];
        }

        $cleanup = function () use ($tmpDir) {
            foreach (@glob($tmpDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        };

        try {
            $pdfPath = $tmpDir . '/out.pdf';
            $cmd = sprintf(
                'HOME=%s %s --to=pdf --to-name=%s %s 2>&1',
                escapeshellarg($tmpDir),
                escapeshellarg($abiword),
                escapeshellarg($pdfPath),
                escapeshellarg($file->getRealPath()),
            );
            $out = [];
            $exit = -1;
            exec($cmd, $out, $exit);

            if ($exit !== 0 || !file_exists($pdfPath) || filesize($pdfPath) < 100) {
                Log::info('docxToImagesViaAbiword: abiword failed', [
                    'exit' => $exit,
                    'stdout_tail' => implode("\n", array_slice($out, -5)),
                    'pdf_exists' => file_exists($pdfPath),
                ]);
                return [];
            }

            return $this->pdfToImages($pdfPath);
        } finally {
            $cleanup();
        }
    }

    /**
     * PDF → PNG-страницы (pdftoppm 150 dpi) → base64 data-URLs.
     *
     * @return array<string>
     */
    private function pdfToImages(string $pdfPath): array
    {
        if (!function_exists('exec')
            || in_array('exec', array_map('trim', explode(',', ini_get('disable_functions'))))) {
            return [];
        }

        $pdftoppm = $this->findBinary('pdftoppm', ['/usr/bin/pdftoppm', '/usr/local/bin/pdftoppm']);
        if (!$pdftoppm) {
            return [];
        }

        $tmpDir = sys_get_temp_dir() . '/pdf_png_' . uniqid();
        if (!@mkdir($tmpDir, 0755, true)) {
            return [];
        }

        $cleanup = function () use ($tmpDir) {
            foreach (@glob($tmpDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        };

        try {
            $prefix = $tmpDir . '/page';
            // 200 DPI + detail:high в OpenAI image_url. OpenAI всё равно ресайзит
            // картинку до 2048 по длинной стороне, тайлы 512×512. A4@200 ≈ 1654×2338,
            // укладывается без потерь. 250+ DPI не даёт преимуществ — лишь раздувает
            // base64 и задержку.
            $cmd = sprintf(
                '%s -png -r 200 %s %s 2>&1',
                escapeshellarg($pdftoppm),
                escapeshellarg($pdfPath),
                escapeshellarg($prefix),
            );
            $out = [];
            $exit = -1;
            exec($cmd, $out, $exit);

            if ($exit !== 0) {
                Log::info('pdfToImages: pdftoppm failed', [
                    'exit' => $exit,
                    'stdout_tail' => implode("\n", array_slice($out, -5)),
                ]);
                return [];
            }

            $files = glob($tmpDir . '/page-*.png') ?: [];
            sort($files);

            $images = [];
            foreach ($files as $png) {
                $data = @file_get_contents($png);
                if ($data === false) {
                    continue;
                }
                $images[] = 'data:image/png;base64,' . base64_encode($data);
            }
            return $images;
        } finally {
            $cleanup();
        }
    }

    /**
     * Распарсить позиции из inbound-письма заказчика (фото на шильдике, pdf,
     * docx/xlsx, либо просто текст в теле). Используется ручной кнопкой
     * «Найти позиции в письме» на вкладке «Письмо» — fallback когда n8n
     * по своему промпту не извлёк позиции автоматически.
     *
     * Стратегия:
     *  1) Изображения (jpg/png) → один Vision-call с opting текстом
     *     (subject + body_plain) и ПРОМПТОМ ДЛЯ ШИЛЬДИКОВ (НЕ табличный).
     *  2) Структурные файлы (pdf/docx/xlsx) → каждый через parseItemsFromFile.
     *  3) Если из аттачментов ничего не извлекли — пробуем тело письма.
     *  4) Дедуп внутри объединённого списка по артикулу/имени.
     *
     * @return array<array{name: string, brand: ?string, article: ?string, qty: float, unit: string, note: ?string}>
     */
    public function parseItemsFromInboundMessage(\App\Models\EmailMessage $message): array
    {
        // EmailMessage->attachments() — HasMany, см. App\Models\EmailMessage.
        // Вложенное письмо и архив раскрыты: фото и документы внутри — обычные
        // вложения, текст пересланного письма — к телу (кейс MZ2026-00205).
        $nested = ['attachments' => $message->attachments, 'text' => ''];
        try {
            $nested = app(\App\Services\Mail\NestedAttachmentUnpacker::class)->expand($message);
        } catch (\Throwable $e) {
            Log::warning('parseItemsFromInboundMessage: nested attachments unpack failed', [
                'email_message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);
        }
        // Файлы, где менеджер отметил «не искать позиции» (клиент просит счёт по одной служебной записке, остальные
        // приложенные документы — не заявка; MZ2026-02199, 20.11.2026).
        $attachments = $nested['attachments']->reject(fn ($a) => ($a->items_ignored_at ?? null) !== null)->values();

        // Выбор источника тела письма:
        //   - Обычно body_plain содержит plain-text alternative и его
        //     достаточно (после dequote / removeSignature).
        //   - НО HTML-only письма (LazyLift `order@liftway.store`,
        //     маркетинговые рассылки, корп-уведомления) часто не имеют
        //     plain-alternative — IMAP-парсер либо отдаёт пустоту, либо
        //     вытаскивает CSS из `<style>` блока. В этом случае реальные
        //     позиции лежат в body_html (table > tr > td) и нужен
        //     htmlToText с сохранением табличной структуры.
        //   - Или body_plain содержит «развёрнутую по столбцам» таблицу
        //     Outlook (article\n\ndescription\n\nqty\n\n× N строк),
        //     а body_html имеет настоящую table-структуру — тоже идём
        //     через htmlToText. Кейс M-2026-1961.
        $plain = (string) ($message->body_plain ?? '');
        $html  = (string) ($message->body_html ?? '');

        $rawBody = $plain;
        $useHtml = trim($html) !== '' && (
            // HTML-only письмо: text/plain части нет вовсе, body_plain пуст, а
            // весь запрос («Прошу КП: 1. M00613 - 2 шт») лежит в body_html.
            // Без этого парсер читал пустоту → 0 позиций → заявка навсегда
            // в pending и не назначалась. Кейс M-2026-9508.
            trim($plain) === ''
            || $this->cleaner->bodyPlainLooksBroken($plain)
            || $this->cleaner->htmlHasStructuredTable($html)
        );
        if ($useHtml) {
            $rawBody = $this->cleaner->htmlToText($html);
        }

        // Чистим body перед AI: режем подпись, снимаем маркеры цитирования,
        // изолируем блок «--- Пересланное сообщение ---». Без этого парсер
        // вылавливал фантомные позиции из forward'нутых блоков и подписей
        // (см. parser-corpus.txt, кейсы #349, #357).
        $cleanedBody = $this->cleaner->cleanInboundReferenceText($rawBody);
        if ($nested['text'] !== '') {
            $cleanedBody = trim($cleanedBody."\n\n".$nested['text']);
        }

        // Шаг 0: вытащить URL'ы из тела (cleaned plain + raw html) и
        // синхронно сходить за их выжимками. Cache в `inbound_url_fetches`
        // делает повторные письма с тем же URL бесплатными.
        $linkedUrlsText = $this->fetchLinkedUrlsForPrompt($cleanedBody, $html, "msg#{$message->id}");

        return $this->parseItemsFromInboundContent(
            $cleanedBody,
            $attachments,
            "msg#{$message->id}",
            (string) ($message->subject ?? ''),
            (string) ($message->from_email ?? ''),
            (string) ($message->from_name ?? ''),
            $linkedUrlsText,
        );
    }

    /**
     * Извлечь URL'ы из тела письма и сфетчить их выжимки. Результат —
     * строка-секция для промпта (или null если ничего полезного не нашли).
     *
     * Fail-soft: любая ошибка фетчера логируется и возвращает null —
     * text-only парсер всё равно отработает по основному телу.
     */
    private function fetchLinkedUrlsForPrompt(?string $cleanedPlain, ?string $rawHtml, string $sourceTag): ?string
    {
        // НАШИ собственные storefront-ссылки (mylift.ru/myzip.ru/?code=MXXXXX):
        // не парсим свой же сайт (живой фетч бывает пуст/медленный → LLM
        // выдумывает имя на голый код). Берём товар ПРЯМО из каталога по SKU из
        // URL — детерминированно и точно. Кейс M-2026-12580: пустой фетч →
        // «Масленка для башмака» на код M00152 (реально Контактный мост 505404).
        // Работает независимо от web_fetch.enabled — это не фетч, а lookup в БД.
        $storefrontBlocks = $this->ownStorefrontCatalogBlocks($cleanedPlain, $rawHtml);

        $fetchedBlocks = [];
        if (config('services.web_fetch.enabled', true)
            && $this->urlExtractor !== null && $this->urlFetcher !== null) {
            $maxUrls = (int) config('services.web_fetch.max_urls_per_email', 10);
            $urls = $this->urlExtractor->extract($cleanedPlain, $rawHtml, $maxUrls);
            if (! empty($urls)) {
                try {
                    $results = $this->urlFetcher->fetchMany($urls);
                    foreach ($results as $row) {
                        /** @var InboundUrlFetch $row */
                        if (! $row->isSuccessful() || $row->extracted_text === null || trim($row->extracted_text) === '') {
                            continue;
                        }
                        // Нашу storefront-страницу уже покрыли каталогом — не дублируем.
                        if ($this->isOwnStorefrontUrl((string) $row->url)) {
                            continue;
                        }
                        $fetchedBlocks[] = "### {$row->url}\n" . trim($row->extracted_text);
                    }
                } catch (\Throwable $e) {
                    Log::warning('parseItemsFromInboundMessage: url fetch failed', [
                        'source' => $sourceTag,
                        'urls' => count($urls),
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        $all = array_merge($storefrontBlocks, $fetchedBlocks);
        if ($all === []) {
            return null;
        }

        Log::info('parseItemsFromInboundMessage: linked urls — ok', [
            'source' => $sourceTag,
            'storefront_catalog' => count($storefrontBlocks),
            'fetched' => count($fetchedBlocks),
        ]);

        return implode("\n\n", $all);
    }

    /** Наш storefront-хост со схемой ?code=SKU (наш каталог). */
    private const OWN_STOREFRONT_RE = '~https?://(?:www\.)?(?:mylift\.ru|myzip\.ru)/[^\s"\'<>]*[?&]code=(M\d{3,})~i';

    private function isOwnStorefrontUrl(string $url): bool
    {
        return preg_match(self::OWN_STOREFRONT_RE, $url) === 1;
    }

    /**
     * Блоки-описания товаров ИЗ КАТАЛОГА по нашим storefront-ссылкам
     * (mylift.ru/?code=MXXXXX). Авторитетный источник имени/артикула/бренда для
     * LLM — вместо парсинга собственного сайта. Возвращает [] если ссылок нет.
     *
     * @return array<int, string>
     */
    private function ownStorefrontCatalogBlocks(?string $plain, ?string $rawHtml): array
    {
        $hay = trim((string) $plain) . "\n" . trim((string) $rawHtml);
        if ($hay === '' || preg_match_all(self::OWN_STOREFRONT_RE, $hay, $m) === 0) {
            return [];
        }
        $skus = array_values(array_unique(array_map('mb_strtoupper', $m[1])));
        if ($skus === []) {
            return [];
        }

        $blocks = [];
        foreach (\App\Models\CatalogItem::query()
            ->whereIn('sku', $skus)
            ->where('is_active', true)
            ->get(['sku', 'name', 'brand', 'brand_article']) as $c) {
            $parts = ['Товар из нашего каталога: ' . $c->name, 'Артикул: ' . $c->sku];
            if (! empty($c->brand)) {
                $parts[] = 'Бренд: ' . $c->brand;
            }
            if (! empty($c->brand_article)) {
                $parts[] = 'OEM/модель: ' . $c->brand_article;
            }
            $blocks[] = "### https://mylift.ru/?code={$c->sku}\n" . implode(' · ', $parts);
        }

        return $blocks;
    }

    /**
     * Общая логика для inbound EmailMessage.
     *  1) Фото → Vision с photo-marking промптом и опорным текстом.
     *  2) Структурные (pdf/docx/xlsx) → parseItemsFromFile поштучно.
     *  3) Если из вложений пусто — текст письма через parseItemsWithGPT.
     *  4) Дедуп.
     *
     * @param \Illuminate\Support\Collection<\App\Models\EmailAttachment> $attachments
     * @return array<array{name: string, brand: ?string, article: ?string, qty: float, unit: string, note: ?string}>
     */
    private function parseItemsFromInboundContent(
        string $rawReferenceText,
        \Illuminate\Support\Collection $attachments,
        string $sourceTag,
        string $subject = '',
        string $fromEmail = '',
        string $fromName = '',
        ?string $linkedUrlsText = null,
    ): array {
        $referenceText = trim($rawReferenceText);
        if (mb_strlen($referenceText) < 10) {
            $referenceText = null;
        }

        $items = [];

        // 1) Изображения — Vision с photo-marking промптом.
        // OpenAI vision не поддерживает HEIC/HEIF — пропускаем.
        $imageAttachments = $attachments->filter(function ($a) {
            $mime = strtolower((string) $a->mime_type);
            return str_starts_with($mime, 'image/')
                && !in_array($mime, ['image/heic', 'image/heif'], true)
                && ! self::isOwnEmbeddedImage($a);
        });

        // Фото больше, чем помещается в один запрос, — картинки подписи не в счёт: логотип занимал место фото детали
        // (MZ2026-05923: 13 фото и логотип, разобраны 7).
        if ($imageAttachments->count() > self::MAX_UNIFIED_IMAGES) {
            $imageAttachments = $imageAttachments->reject(fn ($a) => \App\Models\EmailAttachment::isSignatureImage($a));
        }

        // 1a) Unified path для лёгких писем (≤8 фото, без heavy structured-вложений).
        // ОДИН Vision-вызов видит subject + body + linked URLs + все фото
        // сразу — снимает проблему дублей между photo-parser и text-parser
        // (артикул с шильдика сам приклеивается к позиции из текста). См.
        // ParseItemsUnifiedPrompt + M-2026-1495.
        //
        // Разделяем structured-вложения на:
        //   - lightweight (.doc/.docx) — текстовый контент, может быть
        //     extract'нут и подмешан в body перед unified-call. Это покрывает
        //     M-2026-1953/msg#5469 «Цикин Василий, плата VQC»: фото+doc дали
        //     дубль (vision видит OA8522.5A с шильдика, text — M22198 в .doc),
        //     unified-call с обогащённым body даст одну позицию с M-SKU.
        //   - heavy (.pdf/.xls/.xlsx) — обычно табличные данные / большие
        //     счета, идут через document-extraction (split path), Vision их
        //     не парсит надёжно. Heavy не позволяет включить unified.
        $structuredAttachments = $attachments->filter(function ($a) {
            return preg_match('/\.(pdf|docx|xlsx|xls|doc)$/i', (string) $a->filename) === 1;
        });

        // Отсечь НАШИ ЖЕ исходящие документы (КП/счёт), которые клиент приложил
        // обратно. Пост-продажа: «пришлите договор» + приложен наш «Предложение
        // МЗ-362628.pdf» → парсер извлекал ЕГО позиции как НОВУЮ заявку (кейс
        // M-2026-11637: 4 фейковые позиции из нашего же КП). Их номенклатура —
        // не запрос клиента.
        $ownDocs = $structuredAttachments->filter(fn ($a) => $this->isOwnOutboundDocument($a->filename));
        if ($ownDocs->isNotEmpty()) {
            $ownIds = $ownDocs->pluck('id')->all();
            $structuredAttachments = $structuredAttachments->reject(fn ($a) => in_array($a->id, $ownIds, true));
            Log::info('parseItemsFromInboundContent: dropped OWN outbound documents (КП/счёт)', [
                'source' => $sourceTag,
                'dropped' => $ownDocs->map(fn ($a) => $a->filename)->values()->all(),
            ]);

            // Раз в письме присутствует НАШЕ ЖЕ КП/счёт (ownDocs) — оно источник
            // истины по позициям. Инлайн-картинки такого письма (is_inline) — это
            // картинки ПРОЦИТИРОВАННОГО КП-треда (спеки производителя, логотипы,
            // подписи), а НЕ новый фото-запрос клиента. Их Vision-разбор вытаскивает
            // неверные позиции (OEM-компоненты вместо нашего товара из КП). Кейс
            // M-2026-12063: клиент прислал наше «Предложение МЗ-344330» со словами
            // «обновите КП», а парсер разобрал инлайн-спеки Torin Drive в 2
            // несматченные позиции вместо товара M33232 из самого КП. Отбрасываем
            // ТОЛЬКО inline-картинки; не-inline фото (клиент реально приложил новое
            // фото отдельным файлом) остаются — там может быть настоящий запрос.
            $inlineImgs = $imageAttachments->filter(fn ($a) => (bool) $a->is_inline);
            if ($inlineImgs->isNotEmpty()) {
                $inlineIds = $inlineImgs->pluck('id')->all();
                $imageAttachments = $imageAttachments->reject(fn ($a) => in_array($a->id, $inlineIds, true));
                Log::info('parseItemsFromInboundContent: dropped INLINE images (own КП present → source is КП, not quoted-thread images)', [
                    'source' => $sourceTag,
                    'dropped' => $inlineImgs->map(fn ($a) => $a->filename)->values()->all(),
                    'kept_non_inline_images' => $imageAttachments->count(),
                ]);
            }
        }

        // Отсечь НЕ-номенклатурные структурные вложения (банковские реквизиты,
        // счета на оплату, договоры, сертификаты, КАРТОЧКИ ПРЕДПРИЯТИЯ). Раньше
        // гейт применялся только к heavy (pdf/xls) → docx-карточка предприятия
        // его минула, и Vision ВЫДУМЫВАЛ позиции из реквизитов (кейс
        // M-2026-11637: «Карточка предприятия АРИТ.docx» → 3 фейковые позиции;
        // + M-2026-4011: «реквизиты АЛЬФА-БАНК.pdf»). Теперь ко ВСЕМ структурным,
        // ДО split на lightweight/heavy. Fail-soft внутри classify…: при
        // ошибке/неуверенности файл считается номенклатурным (не теряем позиции).
        if ($structuredAttachments->isNotEmpty()) {
            $droppedIrrelevant = $structuredAttachments->reject(
                fn ($a) => $this->classifyHeavyAttachmentRelevance($a, $sourceTag)
            );
            if ($droppedIrrelevant->isNotEmpty()) {
                $ids = $droppedIrrelevant->pluck('id')->all();
                $structuredAttachments = $structuredAttachments->reject(fn ($a) => in_array($a->id, $ids, true));
                Log::info('parseItemsFromInboundContent: dropped non-nomenclature structured attachments', [
                    'source' => $sourceTag,
                    'dropped' => $droppedIrrelevant->map(fn ($a) => $a->filename)->values()->all(),
                ]);
            }
        }

        $lightweightStructured = $structuredAttachments->filter(function ($a) {
            return preg_match('/\.(doc|docx)$/i', (string) $a->filename) === 1;
        });
        $heavyStructured = $structuredAttachments->filter(function ($a) {
            return preg_match('/\.(pdf|xls|xlsx)$/i', (string) $a->filename) === 1;
        });

        $canUseUnified = $imageAttachments->count() > 0
            && $imageAttachments->count() <= self::MAX_UNIFIED_IMAGES
            && $heavyStructured->isEmpty();

        if ($canUseUnified) {
            // Extract'им текст из лёгких .doc/.docx и подмешиваем в body.
            // Этот текст пойдёт ВНУТРЬ unified-вызова вместе с фото, поэтому
            // отдельный parseItemsFromFile для них НЕ вызываем (см. logика
            // ниже — после unified мы возвращаемся, split-блок не работает).
            $extendedBody = $referenceText ?? '';
            $lightweightExtractedNote = [];
            foreach ($lightweightStructured as $lightAtt) {
                try {
                    $absolutePath = \Illuminate\Support\Facades\Storage::disk($lightAtt->disk)
                        ->path($lightAtt->file_path);
                    if (! file_exists($absolutePath)) {
                        continue;
                    }
                    $upload = new UploadedFile(
                        $absolutePath,
                        $lightAtt->filename ?? basename($absolutePath),
                        $lightAtt->mime_type,
                        null,
                        true,
                    );
                    $extracted = trim($this->extractTextFromFile($upload));
                    if ($extracted !== '') {
                        $extendedBody = ($extendedBody !== '' ? $extendedBody . "\n\n" : '')
                            . "--- Содержимое вложения «" . ($lightAtt->filename ?? '') . "» ---\n"
                            . $extracted;
                        $lightweightExtractedNote[] = $lightAtt->filename;
                    }
                } catch (\Throwable $e) {
                    Log::warning('parseItemsFromInboundContent: lightweight structured extract failed', [
                        'source' => $sourceTag,
                        'attachment_id' => $lightAtt->id,
                        'filename' => $lightAtt->filename,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            try {
                [$images, $attachmentIds] = $this->loadImageDataUris($imageAttachments, $sourceTag);
                if (!empty($images)) {
                    $unifiedItems = $this->parseItemsUnified(
                        images: $images,
                        attachmentIds: $attachmentIds,
                        subject: $subject,
                        body: $extendedBody,
                        fromEmail: $fromEmail,
                        fromName: $fromName,
                        linkedUrlsText: $linkedUrlsText,
                    );
                    foreach ($unifiedItems as &$ui) {
                        $ui['__source'] = $ui['__source'] ?? 'unified';
                    }
                    unset($ui);

                    Log::warning('parseItemsFromInboundContent: pipeline summary', [
                        'source' => $sourceTag,
                        'path' => 'unified',
                        'subject_preview' => mb_substr($subject, 0, 60),
                        'images_count' => $imageAttachments->count(),
                        'structured_count' => 0,
                        'lightweight_doc_count' => count($lightweightExtractedNote),
                        'lightweight_doc_filenames' => $lightweightExtractedNote,
                        'extended_body_chars' => mb_strlen($extendedBody),
                        'items_before_dedup' => count($unifiedItems),
                        'items_breakdown' => array_map(
                            fn ($it) => [
                                'src' => $it['__source'] ?? '?',
                                'name' => mb_substr((string) ($it['name'] ?? ''), 0, 70),
                                'art' => $it['article'] ?? null,
                                'qty' => $it['qty'] ?? null,
                                'inv' => $it['invoice_index'] ?? null,
                            ],
                            $unifiedItems,
                        ),
                    ]);

                    if (! empty($unifiedItems)) {
                        return $this->dropStorefrontEcho($this->dedupeWithinList($unifiedItems), $linkedUrlsText);
                    }

                    // unified-vision вернул 0 позиций — НЕ сдаёмся: проваливаемся
                    // в split-путь ниже, где текст парсится отдельным вызовом.
                    // Кейс M-2026-9794: явная текстовая позиция «Защелка
                    // аварийного тормоза GO509 P2 шт 5», но приложенное фото
                    // детали увело unified в пустую выдачу. Дублей text-vs-photo
                    // тут не будет — раз unified пуст, дублировать нечего.
                    Log::warning('parseItemsFromInboundContent: unified empty → split fallback', [
                        'source' => $sourceTag,
                        'images_count' => $imageAttachments->count(),
                        'extended_body_chars' => mb_strlen($extendedBody),
                    ]);
                }
            } catch (\Throwable $e) {
                // Не валим парсинг: fallback на split pipeline (он сам обработает
                // images + text). Логируем, чтобы видеть частоту фоллбэков.
                Log::error('parseItemsFromInboundContent: unified parse failed, falling back to split', [
                    'source' => $sourceTag,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($imageAttachments->isNotEmpty()) {
            [$images, $attachmentIds] = $this->loadImageDataUris($imageAttachments, $sourceTag);
            if (!empty($images)) {
                try {
                    $visionItems = $this->parseItemsFromAllPhotos($images, $referenceText, $attachmentIds, $sourceTag);
                    foreach ($visionItems as &$vi) {
                        $vi['__source'] = $vi['__source'] ?? 'vision_photo';
                    }
                    unset($vi);
                    $items = array_merge($items, $visionItems);
                } catch (\Throwable $e) {
                    Log::error('parseItemsFromInboundContent: vision parse failed', [
                        'source' => $sourceTag,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        // 2) Структурные файлы — каждый отдельно через parseItemsFromFile.
        //    $structuredAttachments уже отфильтрован выше (в unified-гарде).
        foreach ($structuredAttachments as $att) {
            try {
                $absolutePath = \Illuminate\Support\Facades\Storage::disk($att->disk)->path($att->file_path);
                if (!file_exists($absolutePath)) {
                    continue;
                }
                // test=true разрешает обернуть произвольный файл в UploadedFile —
                // обходит is_uploaded_file проверку.
                $upload = new UploadedFile(
                    $absolutePath,
                    $att->filename ?? basename($absolutePath),
                    $att->mime_type,
                    null,
                    true,
                );
                $structuredItems = $this->parseItemsFromFile($upload);
                $ext = strtolower(pathinfo((string) ($att->filename ?? ''), PATHINFO_EXTENSION));
                $srcTag = "{$ext}_attachment_{$att->id}";
                foreach ($structuredItems as &$si) {
                    $si['__source'] = $si['__source'] ?? $srcTag;
                }
                unset($si);
                $items = array_merge($items, $structuredItems);
            } catch (\Throwable $e) {
                Log::error('parseItemsFromInboundContent: structured parse failed', [
                    'source' => $sourceTag,
                    'attachment_id' => $att->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // 3) Тело письма парсим ВСЕГДА (если есть что парсить), независимо
        // от того, нашли ли позиции в attachments. Раньше условие было
        // «парсить body только если attachments пусты» — но клиент часто
        // в теле ДОПОЛНЯЕТ позиции к PDF/КП («помимо того что в счёте,
        // добавьте позицию ABC»). Без body-парсинга такие добавления
        // терялись. Дубликаты потом снимет RequestItemPersister по
        // (article+name).
        //
        // Кейс M-2026-1493 (Зудин): прикреплены наш счёт + КП с 5
        // позициями, в теле «прошу выставить счёт на поставку позиции
        // из предыдущего счёта, добавить позицию Алюминиевая направляющая
        // поручня нижняя площадка эскалатора L=2299,5мм Н=930мм 506NCE
        // DAA402NVB5 GAA27078K14 Otis». 6-я позиция (из тела) терялась
        // потому что Vision уже извлёк 5 из PDF.
        $shouldTryText = $referenceText !== null
            || trim($subject) !== ''
            || $linkedUrlsText !== null;
        if ($shouldTryText) {
            try {
                $textItems = $this->parseItemsWithGPT(
                    $referenceText ?? '',
                    $subject !== '' ? $subject : null,
                    $fromEmail !== '' ? $fromEmail : null,
                    $fromName !== '' ? $fromName : null,
                    $linkedUrlsText,
                );
                foreach ($textItems as &$ti) {
                    $ti['__source'] = $ti['__source'] ?? 'email_body';
                }
                unset($ti);
                $items = array_merge($items, $textItems);
            } catch (\Throwable $e) {
                Log::warning('parseItemsFromInboundContent: text-only parse failed', [
                    'source' => $sourceTag,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Диагностика для multi-invoice кейсов: какой путь набрал какие items.
        Log::warning('parseItemsFromInboundContent: pipeline summary', [
            'source' => $sourceTag,
            'path' => 'split',
            'subject_preview' => mb_substr($subject, 0, 60),
            'images_count' => $imageAttachments->count(),
            'structured_count' => $structuredAttachments->count(),
            'tried_text' => $shouldTryText,
            'items_before_dedup' => count($items),
            'items_breakdown' => array_map(
                fn ($it) => [
                    'src' => $it['__source'] ?? '?',
                    'name' => mb_substr((string) ($it['name'] ?? ''), 0, 70),
                    'art' => $it['article'] ?? null,
                    'qty' => $it['qty'] ?? null,
                    'inv' => $it['invoice_index'] ?? null,
                ],
                $items,
            ),
        ]);

        // 4) Дедуп + консолидация. Базовый dedupeWithinList суммирует точные
        //    дубли (article+qty+invoice_index) и мерджит cross-article M-SKU.
        //    Поверх него — Часть B: если позиции пришли из ≥2 разных источников
        //    (photo / email_body / документ), финальную выдачу собирает
        //    LLM-консолидатор: один и тот же товар, описанный по-разному в
        //    фото и в тексте, склеивается в одну позицию, а глобальные
        //    атрибуты («подсветка красная») переносятся на весь набор.
        //    Fail-soft: при выключенном killswitch / одном источнике / ошибке
        //    возвращается результат dedupeWithinList.
        return $this->dropStorefrontEcho(
            $this->consolidateSplitItems($items, $subject, $referenceText ?? '', $linkedUrlsText),
            $linkedUrlsText,
        );
    }

    /**
     * Убрать из примечаний позиций то, что модель переписала из справки нашего
     * каталога (ownStorefrontCatalogBlocks), а не из слов клиента. M-2026-17627:
     * клиент прислал ссылку mylift.ru/?code=M08156 и «12 шт.», а в примечании
     * оказалось «OEM/модель: 4R09654*A» — и авто-КП остановилось на «есть
     * уточнение». Выкидываем только фрагменты, дословно стоящие в справке.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function dropStorefrontEcho(array $items, ?string $linkedUrlsText): array
    {
        if ($linkedUrlsText === null
            || preg_match_all('~^### https://mylift\.ru/\?code=M\d+\n(.+)$~mu', $linkedUrlsText, $m) === 0) {
            return $items;
        }
        $catalogText = mb_strtolower(implode("\n", $m[1]));

        foreach ($items as $k => $item) {
            $note = trim((string) ($item['note'] ?? ''));
            if ($note === '') {
                continue;
            }
            $keep = array_values(array_filter(
                preg_split('~\s*(?:·|;|\n)\s*~u', $note) ?: [],
                fn ($part) => ($part = trim($part)) !== ''
                    && (mb_strlen($part) < 4 || ! str_contains($catalogText, mb_strtolower($part))),
            ));
            if (count($keep) !== count(preg_split('~\s*(?:·|;|\n)\s*~u', $note) ?: [])) {
                Log::info('parseItems: storefront echo dropped from note', ['note' => $note, 'kept' => $keep]);
                $items[$k]['note'] = $keep !== [] ? implode('; ', $keep) : null;
            }
        }

        return $items;
    }

    /**
     * Прочитать вложения-картинки из storage в data:URI'ы (base64), синхронно
     * собрать список id'ов в том же порядке. Если какой-то аттачмент не
     * прочитался — пропускается в ОБА массива, чтобы маппинг image_index не съехал.
     *
     * @param \Illuminate\Support\Collection<\App\Models\EmailAttachment> $imageAttachments
     * @return array{0: array<string>, 1: array<int>} [$imagesDataUris, $attachmentIds]
     */
    private function loadImageDataUris(\Illuminate\Support\Collection $imageAttachments, string $sourceTag): array
    {
        $images = [];
        $attachmentIds = [];
        foreach ($imageAttachments as $att) {
            try {
                $content = \Illuminate\Support\Facades\Storage::disk($att->disk)->get($att->file_path);
                if ($content === null) {
                    continue;
                }
                // Пустые/однотонные картинки (белые листы, битые Outlook-встройки
                // image00N.jpg) НЕ отдаём Vision — он по ним ГАЛЛЮЦИНИРУЕТ позиции
                // (кейс M-2026-9943: 6 пустых jpg → 6 выдуманных «плат»
                // KONE/OTIS/… с фейковым артикулом WL.12345).
                if ($this->isNearBlankImage($content)) {
                    Log::info('loadImageDataUris: skip near-blank image (vision hallucination guard)', [
                        'source' => $sourceTag,
                        'attachment_id' => $att->id,
                        'filename' => $att->filename,
                        'bytes' => strlen($content),
                    ]);
                    continue;
                }
                $mime = $att->mime_type ?: 'image/jpeg';
                // Фото-вложения ужимаем до 2048px/JPEG перед Vision (гард 413).
                $images[] = VisionImageDownscaler::dataUri($content, $mime, (int) $att->id);
                $attachmentIds[] = (int) $att->id;
            } catch (\Throwable $e) {
                Log::warning('loadImageDataUris: image read failed', [
                    'source' => $sourceTag,
                    'attachment_id' => $att->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
        return [$images, $attachmentIds];
    }

    /**
     * Все фото письма пачками по PHOTO_BATCH. До 17.12.2026 смотрели только первые восемь: в MZ2026-05923 остались
     * незамеченными колесо и профиль с маркировкой DAA402NQC1. Следующая пачка знает, какие детали уже записаны: другой
     * ракурс той же детали дополняет позицию, а не создаёт новую.
     *
     * @param  list<string>  $images  data:URI
     * @param  list<int|null>  $attachmentIds
     * @return list<array<string, mixed>>
     */
    private function parseItemsFromAllPhotos(array $images, ?string $referenceText, array $attachmentIds, string $sourceTag): array
    {
        $started = microtime(true);
        $batches = array_chunk($images, self::PHOTO_BATCH);
        $idBatches = array_chunk($attachmentIds, self::PHOTO_BATCH);
        $items = [];
        $done = 0;
        $failed = null;
        foreach (array_slice($batches, 0, self::MAX_PHOTO_BATCHES) as $i => $batch) {
            if ($i > 0 && microtime(true) - $started > self::PHOTO_BATCHES_SECONDS) {
                break;
            }
            try {
                $items = $this->mergePhotoBatch($items, $this->parseItemsFromPhotoMarkings($batch, $referenceText, $idBatches[$i], $items));
                $done++;
            } catch (\Throwable $e) {
                // Сбой одной пачки не теряет позиции остальных.
                $failed = $e;
                Log::error('parseItemsFromAllPhotos: batch failed', ['source' => $sourceTag, 'batch' => $i, 'error' => $e->getMessage()]);
            }
        }
        if ($done === 0 && $failed !== null) {
            throw $failed;
        }
        if (count($batches) > 1) {
            Log::log($done < count($batches) ? 'warning' : 'info', 'parseItemsFromAllPhotos: photos parsed in batches', [
                'source' => $sourceTag, 'photos' => count($images), 'batches' => count($batches), 'done' => $done,
                'items' => count($items), 'seconds' => round(microtime(true) - $started, 1),
            ]);
        }

        return $items;
    }

    /**
     * Позиции очередной пачки фото к уже записанным: та же деталь (модель назвала её номер — known, либо совпал артикул
     * или название) дополняет позицию фотографиями, артикулом, брендом и заметкой; количество — большее, не сумма.
     * Разные артикулы — разные детали, что бы модель ни сказала.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<array<string, mixed>>  $batch
     * @return list<array<string, mixed>>
     */
    public function mergePhotoBatch(array $items, array $batch): array
    {
        $before = count($items);
        foreach ($batch as $new) {
            $known = isset($items[$new['__known'] ?? -1]) ? $new['__known'] : null;
            unset($new['__known']);
            $article = $this->normalizeArticle($new['article'] ?? null);
            $name = mb_strtolower(trim((string) ($new['name'] ?? '')));
            $invoice = (int) ($new['invoice_index'] ?? 1);
            $at = null;
            // Сравниваем только с прошлыми пачками: внутри одной пачки модель сама решает, что разные детали.
            for ($i = 0; $i < $before && $at === null; $i++) {
                $old = $this->normalizeArticle($items[$i]['article'] ?? null);
                if ((int) ($items[$i]['invoice_index'] ?? 1) !== $invoice || ($old !== '' && $article !== '' && $old !== $article)) {
                    continue;
                }
                $same = ($old !== '' && $old === $article)
                    || ($name !== '' && $name === mb_strtolower(trim((string) ($items[$i]['name'] ?? ''))));
                if ($known === $i || ($known === null && $same)) {
                    $at = $i;
                }
            }
            if ($at === null) {
                $items[] = $new;

                continue;
            }
            $item = $items[$at];
            $item['email_attachment_ids'] = self::photoIds($item, $new);
            foreach (['email_attachment_id', 'article', 'brand', 'category', 'length', 'length_unit'] as $field) {
                $item[$field] = ($item[$field] ?? null) ?: ($new[$field] ?? null);
            }
            $item['qty'] = max((float) ($item['qty'] ?? 1), (float) ($new['qty'] ?? 1));
            $note = trim((string) ($new['note'] ?? ''));
            if ($note !== '' && ! str_contains((string) ($item['note'] ?? ''), $note)) {
                $item['note'] = trim(rtrim((string) ($item['note'] ?? ''), '; ').'; '.$note, '; ');
            }
            $items[$at] = $item;
        }

        return $items;
    }

    /** std яркости ниже этого — картинка почти однотонная (пустой/белый лист). */
    private const VISION_BLANK_STDDEV_MAX = 4.0;

    /**
     * Почти пустая/однотонная картинка (белый лист, битая Outlook-встройка)?
     * Такие НЕЛЬЗЯ отдавать Vision — он галлюцинирует по ним позиции
     * (кейс M-2026-9943). Детект: сэмплим сетку 6×6, если разброс яркости
     * near-zero — считаем пустой. Порог низкий (std<4) — реальное фото детали
     * даёт разброс в десятки, так что ложных срабатываний по фото нет.
     * GD недоступен / не декодировалось → false (не рискуем, пропускаем дальше).
     */
    private function isNearBlankImage(string $content): bool
    {
        if (! function_exists('imagecreatefromstring')) {
            return false;
        }
        $img = @imagecreatefromstring($content);
        if ($img === false) {
            return false;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        if ($w < 3 || $h < 3) {
            imagedestroy($img);

            return true; // микро-иконка — точно не фото товара
        }

        $lum = [];
        for ($i = 1; $i <= 6; $i++) {
            for ($j = 1; $j <= 6; $j++) {
                $c = imagecolorsforindex($img, imagecolorat($img, (int) ($w * $i / 7), (int) ($h * $j / 7)));
                $lum[] = ($c['red'] + $c['green'] + $c['blue']) / 3;
            }
        }
        imagedestroy($img);

        $mean = array_sum($lum) / count($lum);
        $var = array_sum(array_map(static fn ($v) => ($v - $mean) ** 2, $lum)) / count($lum);

        return sqrt($var) < self::VISION_BLANK_STDDEV_MAX;
    }

    /**
     * Часть A: содержит ли тяжёлое вложение (pdf/xls/xlsx) товарную
     * номенклатуру (перечень позiций к подбору) — или это служебный документ
     * (реквизиты, счёт на оплату, договор, сертификат), который не должен
     * рубить unified-путь и засорять разбор.
     *
     * @return bool true — номенклатура (оставить в обработке);
     *              false — служебный, отбросить.
     *
     * Fail-soft: killswitch off / не прочитался текст / ошибка LLM →
     * возвращаем true (лучше лишний раз разобрать, чем потерять позиции).
     */
    private function classifyHeavyAttachmentRelevance(\App\Models\EmailAttachment $att, string $sourceTag): bool
    {
        if (! config('services.openai.attachment_relevance_enabled', true)) {
            return true;
        }

        try {
            $absolutePath = \Illuminate\Support\Facades\Storage::disk($att->disk)->path($att->file_path);
            if (! file_exists($absolutePath)) {
                return true;
            }
            $upload = new UploadedFile(
                $absolutePath,
                $att->filename ?? basename($absolutePath),
                $att->mime_type,
                null,
                true,
            );
            // Полный текст нужен для поиска номера счёта в платёжке (в
            // назначении платежа он лежит глубже 1500 символов), LLM же
            // достаточно головы файла.
            $fullText = trim($this->extractTextFromFile($upload));
            $textHead = mb_substr($fullText, 0, 1500);
            if ($textHead === '') {
                return true;
            }
        } catch (\Throwable $e) {
            Log::warning('classifyHeavyAttachmentRelevance: extract failed (treat as nomenclature)', [
                'source' => $sourceTag,
                'attachment_id' => $att->id,
                'filename' => $att->filename,
                'error' => $e->getMessage(),
            ]);

            return true;
        }

        try {
            $result = $this->openai->chat(
                [
                    ['role' => 'system', 'content' => ClassifyAttachmentRelevancePrompt::systemMessage()],
                    ['role' => 'user', 'content' => ClassifyAttachmentRelevancePrompt::userMessage((string) ($att->filename ?? ''), $textHead)],
                ],
                config('services.openai.attachment_relevance_model', 'gpt-4o-mini'),
                ['response_format' => ['type' => 'json_object'], 'temperature' => 0],
            );

            $parsed = json_decode($result['content'] ?? '', true);
            if (! is_array($parsed) || ! array_key_exists('is_nomenclature', $parsed)) {
                return true;
            }
            $isNomenclature = filter_var($parsed['is_nomenclature'], FILTER_VALIDATE_BOOLEAN);
            $docType = is_string($parsed['doc_type'] ?? null) ? $parsed['doc_type'] : null;

            Log::info('classifyHeavyAttachmentRelevance: classified', [
                'source' => $sourceTag,
                'attachment_id' => $att->id,
                'filename' => $att->filename,
                'is_nomenclature' => $isNomenclature,
                'doc_type' => $docType,
                'reason' => $parsed['reason'] ?? null,
            ]);

            // Вердикт «платёжное поручение» раньше уходил только в лог, и письмо
            // с голой платёжкой без тредовых заголовков порождало заявку-фантом
            // (M-2026-14395). Сохраняем его в detected_artifacts — ParseRequestItemsJob
            // на пустых позициях по нему свернёт фантом в постпродажу.
            // NB: делаем это независимо от is_nomenclature — модель на платёжке
            // отвечает то false, то true («документ содержит информацию о
            // товаре, который оплачивается», msg #82705).
            app(\App\Services\Mail\PaymentDocumentDetector::class)->record($att, $docType, $fullText);

            return $isNomenclature;
        } catch (\Throwable $e) {
            Log::warning('classifyHeavyAttachmentRelevance: LLM failed (treat as nomenclature)', [
                'source' => $sourceTag,
                'attachment_id' => $att->id,
                'error' => $e->getMessage(),
            ]);

            return true;
        }
    }

    private const CONSOLIDATION_MAX_ITEMS = 40;

    /**
     * Один и тот же перечень в двух файлах (ДМА, MZ2026-00483: ТЗ в xlsx и в docx, 190 строк):
     * без этого позиции задваивались, а слитые по артикулу — суммировали количество (1+1=2).
     * Если позиции меньшего файла на ≥60% совпадают с большим (по артикулу, иначе по имени),
     * меньший файл отбрасывается целиком. Разные файлы с разными позициями не трогаются.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function dropRepeatedDocumentLists(array $items): array
    {
        // Группа — вложение, раздел вложения («Приложение №N», MZ2026-02949: те же 39 кнопок в трёх приложениях)
        // или текст письма (MZ2026-00992: список в теле и тот же список в DOCX).
        $groupOf = function (array $it): ?string {
            $src = (string) ($it['__source'] ?? '');
            if (preg_match('/^(pdf|docx?|xlsx?)_attachment_\d+$/', $src) !== 1 && $src !== 'email_body') {
                return null;
            }

            return isset($it['__section']) ? $src.'#'.$it['__section'] : $src;
        };
        $groups = [];
        foreach ($items as $i => $it) {
            if (($g = $groupOf($it)) !== null) {
                $groups[$g][] = $i;
            }
        }
        // Повтор перечня ВНУТРИ одного документа без заголовков разделов (MZ2026-02949: 39 кнопок трижды подряд):
        // ≥5 строк подряд, каждая из которых уже была выше, — повторённый блок, отбрасываем без суммирования.
        // Одиночная повторная строка (та же деталь для другого лифта) остаётся и суммируется как раньше.
        $blockDrop = [];
        foreach ($groups as $idx) {
            $run = [];
            $flush = function () use (&$run, &$blockDrop) {
                if (count($run) >= 5) {
                    foreach ($run as $r) {
                        $blockDrop[$r] = true;
                    }
                }
                $run = [];
            };
            foreach ($idx as $n => $i) {
                $seen = false;
                for ($k = 0; $k < $n && ! $seen; $k++) {
                    $seen = self::sameListedItem($items[$i], $items[$idx[$k]]);
                }
                if ($seen) {
                    $run[] = $i;
                } else {
                    $flush();
                }
            }
            $flush();
        }
        if ($blockDrop !== []) {
            Log::info('parseItems: list repeated inside one document — repeated block dropped', ['rows' => count($blockDrop)]);
            $items = array_values(array_filter($items, fn ($it, $i) => ! isset($blockDrop[$i]), ARRAY_FILTER_USE_BOTH));
            $groups = [];
            foreach ($items as $i => $it) {
                if (($g = $groupOf($it)) !== null) {
                    $groups[$g][] = $i;
                }
            }
        }
        if (count($groups) < 2) {
            return $items;
        }
        uasort($groups, fn ($a, $b) => count($b) <=> count($a));

        // Повтор строки — по смыслу, а не по точной записи: в разных приложениях одна кнопка записана то с
        // артикулом, то без, «62×40×11» и «62х40х11», «1x4R52366A+2x4R52367A» и «4R52366A, 4R52367A».
        $kept = [];
        $drop = [];
        $log = [];
        foreach ($groups as $g => $idx) {
            $rep = [];
            foreach ($idx as $i) {
                foreach ($kept as $k) {
                    if (self::sameListedItem($items[$i], $items[$k])) {
                        $rep[] = $i;

                        break;
                    }
                }
            }
            // Перечень на ≥60% повторяет уже взятый — его повторы отбрасываем (без суммирования),
            // уникальные строки оставляем. Разные перечни не трогаем.
            if ($kept !== [] && count($rep) / max(1, count($idx)) >= 0.6) {
                foreach ($rep as $i) {
                    $drop[$i] = true;
                }
                $log[$g] = ['items' => count($idx), 'repeated' => count($rep)];
            }
            foreach ($idx as $i) {
                if (! isset($drop[$i])) {
                    $kept[] = $i;
                }
            }
        }
        if ($drop === []) {
            return $items;
        }
        Log::info('parseItems: same list repeated (attachments / sections / email body) — repeats dropped', ['groups' => $log]);

        return array_values(array_filter($items, fn ($it, $i) => ! isset($drop[$i]), ARRAY_FILTER_USE_BOTH));
    }
    /**
     * Одна и та же строка перечня, записанная по-разному: общий код (буквы+цифры) или ≥60% общих значащих слов при
     * тех же числах (у короткой записи — подмножество чисел длинной) и тех же словах варианта (верх/низ, НО/НЗ…).
     */
    public static function sameListedItem(array $a, array $b): bool
    {
        $norm = fn ($s) => (string) preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtoupper(str_replace('×', 'X', (string) $s)));
        // Артикулы строки: «1x4R52366A+2x4R52367A» → 4R52366A, 4R52367A.
        $arts = fn (array $it) => array_values(array_filter(array_map(
            fn ($p) => (string) preg_replace('/^\d{1,2}X(?=[\p{L}\p{N}]{4})/u', '', $norm($p)),
            preg_split('/[,;+]|\s+(?:или|либо)\s+/u', (string) ($it['article'] ?? '')) ?: []
        ), fn ($c) => mb_strlen($c) >= 4));
        // Маркировка в кавычках: «1», «P», «Двери открыть» — разная маркировка — разные товары.
        $marks = fn (array $it) => preg_match_all('/[«"„]([^»"“]{1,40})[»"“]/u', (string) ($it['name'] ?? ''), $m) ? array_map('mb_strtolower', $m[1]) : [];
        $qa = $marks($a);
        $qb = $marks($b);
        if ($qa !== [] && $qb !== [] && $qa !== $qb) {
            return false;
        }
        if (self::variantConflict((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''))) {
            return false;
        }
        $aa = $arts($a);
        $ab = $arts($b);
        if ($aa !== [] && $ab !== []) {
            return array_intersect($aa, $ab) !== []; // артикулы есть у обеих — решают они (серия BBP-R430 у всех кнопок не довод)
        }
        if ($aa !== [] || $ab !== []) {
            $other = $norm(($aa !== [] ? $b : $a)['name'] ?? '');
            foreach ($aa !== [] ? $aa : $ab as $c) {
                if (str_contains($other, $c)) {
                    return true;
                }
            }
        }
        $words = function (string $s): array {
            preg_match_all('/\p{L}{3,}/u', mb_strtolower(str_replace('×', 'х', $s)), $m);

            return array_values(array_unique(array_map(fn ($w) => mb_substr($w, 0, 5), array_diff($m[0], ['для', 'лифта', 'лифт', 'шт', 'мм']))));
        };
        $wa = $words((string) ($a['name'] ?? ''));
        $wb = $words((string) ($b['name'] ?? ''));
        if ($wa === [] || $wb === []) {
            return false;
        }

        return count(array_intersect($wa, $wb)) / min(count($wa), count($wb)) >= 0.6
            && self::sameNumbers((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
    }
    /**
     * Разные значения ОДНОГО признака (левый ≠ правый, белый ≠ красный, круглый ≠ квадратный). Признак, названный
     * только в одной записи, не различие: «кнопка круглая» и «кнопка» в разных приложениях ТЗ — одна кнопка.
     */
    public static function variantConflict(string $a, string $b): bool
    {
        $dims = [['лев', 'прав'], ['верх', 'низ'], ['откр', 'закр'], ['no', 'nc'], ['красн', 'син', 'зел', 'бел', 'черн', 'желт', 'сер', 'янтар'],
            ['спар', 'одиноч'], ['кабин', 'противовес'], ['кругл', 'квадр'], ['наруж', 'внутр'], ['больш', 'мал', 'средн']];
        $ma = self::variantMarks($a);
        $mb = self::variantMarks($b);
        foreach ($dims as $dim) {
            $da = array_values(array_intersect($dim, $ma));
            $db = array_values(array_intersect($dim, $mb));
            if ($da !== [] && $db !== [] && $da !== $db) {
                return true;
            }
        }

        return false;
    }
    /** Числа короткой записи — среди чисел длинной («62х40х11» ⊆ «62×40×11 мм»; «1» ≠ «10», «-1» ≠ «1»). */
    private static function sameNumbers(string $a, string $b): bool
    {
        $na = self::nameNumbers(str_replace('×', 'х', $a));
        $nb = self::nameNumbers(str_replace('×', 'х', $b));

        return array_diff($na, $nb) === [] || array_diff($nb, $na) === [];
    }
    /**
     * Часть B: финальная консолидация позиций split-пути одним LLM-агентом.
     *
     * Базовый детерминированный дедуп (`dedupeWithinList`) применяется всегда.
     * Поверх него: если позиции собраны из ≥2 различных источников (`__source`),
     * один и тот же товар мог попасть несколько раз с разными формулировками
     * (фото без атрибута + текст с атрибутом). LLM-агент видит ВСЕ кандидаты +
     * контекст письма и собирает единый список: дубли склеивает, глобальные
     * атрибуты переносит на весь набор, явно разные товары сохраняет.
     *
     * Fail-soft: killswitch off / один источник / <2 позиций / ошибка / пустой
     * ответ → возвращаем результат `dedupeWithinList`.
     *
     * @param array<int,array> $items позиции с метками `__source`
     * @return array<int,array>
     */
    private function consolidateSplitItems(array $items, string $subject, string $body, ?string $linkedUrlsText): array
    {
        $items = $this->dropRepeatedDocumentLists($items);
        $deduped = $this->dedupeWithinList($items);

        if (! config('services.openai.consolidation_enabled', true)) {
            return $deduped;
        }

        // Гейт: консолидируем только мульти-источниковый split.
        $sources = [];
        foreach ($items as $it) {
            $sources[$it['__source'] ?? 'unknown'] = true;
        }
        if (count($deduped) < 2 || count($sources) < 2) {
            return $deduped;
        }
        // Длинный перечень одним вызовом модель обрывает (ДМА: 360 кандидатов → 167 позиций).
        // Консолидатор нужен для «фото + текст про одну позицию» — короткие заявки.
        if (count($deduped) > self::CONSOLIDATION_MAX_ITEMS) {
            Log::info('consolidateSplitItems: too many items for one LLM pass — dedupe only', ['items' => count($deduped)]);

            return $deduped;
        }

        $candidates = array_values($deduped);

        try {
            $payload = array_map(function (array $it, int $idx) {
                return [
                    'index' => $idx,
                    'source' => $it['__source'] ?? 'unknown',
                    'name' => (string) ($it['name'] ?? ''),
                    'brand' => $it['brand'] ?? null,
                    'article' => $it['article'] ?? null,
                    'qty' => (float) ($it['__qty_summed'] ?? $it['qty'] ?? 1),
                    'unit' => (string) ($it['unit'] ?? 'шт.'),
                    'invoice_index' => (int) ($it['invoice_index'] ?? 1),
                    'note' => $it['note'] ?? null,
                    'length' => $it['length'] ?? null,
                    'length_unit' => $it['length_unit'] ?? null,
                    'category' => $it['category'] ?? null,
                ];
            }, $candidates, array_keys($candidates));

            $result = $this->openai->chat(
                [
                    ['role' => 'system', 'content' => ConsolidateParsedItemsPrompt::systemMessage()],
                    ['role' => 'user', 'content' => ConsolidateParsedItemsPrompt::userMessage($subject, $body, $linkedUrlsText, $payload)],
                ],
                config('services.openai.parsing_model', 'gpt-4.1'),
                ['response_format' => ['type' => 'json_object'], 'temperature' => 0],
            );

            $parsed = json_decode($result['content'] ?? '', true);
            $out = is_array($parsed) ? ($parsed['items'] ?? null) : null;
            if (! is_array($out) || empty($out)) {
                Log::warning('consolidateSplitItems: empty/malformed output — fallback to dedupe', [
                    'candidates' => count($candidates),
                ]);

                return $deduped;
            }

            $consolidated = [];
            foreach ($out as $row) {
                if (! is_array($row)) {
                    continue;
                }
                // email_attachment_id наследуем от первого исходного кандидата,
                // у которого он был (обычно vision_photo) — чтобы не потерять
                // привязку позиции к фото.
                $srcIdx = $row['source_indexes'] ?? [];
                if (is_array($srcIdx)) {
                    foreach ($srcIdx as $si) {
                        if (is_int($si) && isset($candidates[$si]) && ! empty($candidates[$si]['email_attachment_id'])) {
                            $row['email_attachment_id'] = (int) $candidates[$si]['email_attachment_id'];
                            break;
                        }
                    }
                }
                // Все фото сведённых кандидатов — к позиции.
                $row['email_attachment_ids'] = self::photoIds(...array_values(array_map(fn ($si) => $candidates[$si], array_filter(is_array($srcIdx) ? $srcIdx : [], fn ($si) => is_int($si) && isset($candidates[$si])))));
                $normalized = $this->normalizeParsedItem($row);
                if ($normalized !== null) {
                    $consolidated[] = $normalized;
                }
            }

            if (empty($consolidated)) {
                return $deduped;
            }

            Log::warning('consolidateSplitItems: consolidated multi-source split', [
                'sources' => array_keys($sources),
                'candidates' => count($candidates),
                'result' => count($consolidated),
                'usage' => $result['usage'] ?? null,
            ]);

            return $consolidated;
        } catch (\Throwable $e) {
            Log::warning('consolidateSplitItems: failed — fallback to dedupe', [
                'candidates' => count($candidates),
                'error' => $e->getMessage(),
            ]);

            return $deduped;
        }
    }

    /**
     * Unified Vision-парсинг: ОДИН вызов LLM видит ВСЮ заявку (subject + body +
     * linked URLs + до 8 фото) и возвращает консолидированный items[].
     *
     * Снимает проблему дублей split-pipeline (photo-parser и text-parser
     * возвращали отдельные item'ы для одной позиции, потому что в дедупе
     * ключ был article+qty+invoice_index — но photo читал article с шильдика,
     * а text оставлял null → разные ключи). См. M-2026-1495.
     *
     * Применяется к письмам без heavy structured-вложений (≤8 фото) — для
     * тяжёлых (PDF/XLS/XLSX) остаётся split pipeline (он лучше масштабируется
     * на PDF-таблицы и multi-invoice screenshot'ы).
     *
     * @param array<string> $images data:image/...;base64,... в том же порядке, что $attachmentIds
     * @param array<int> $attachmentIds id email_attachments в порядке $images
     * @return array<array{name: string, brand: ?string, article: ?string, qty: float, unit: string, note: ?string, email_attachment_id: ?int}>
     */
    private function parseItemsUnified(
        array $images,
        array $attachmentIds,
        string $subject,
        string $body,
        string $fromEmail,
        string $fromName,
        ?string $linkedUrlsText,
    ): array {
        // Симметричный cap (как в parseItemsFromPhotoMarkings).
        $images = array_slice($images, 0, self::MAX_UNIFIED_IMAGES);
        $attachmentIds = array_slice($attachmentIds, 0, self::MAX_UNIFIED_IMAGES);

        $userPromptText = $this->buildInboundUserPrompt(
            text: $body,
            subject: $subject !== '' ? $subject : null,
            fromEmail: $fromEmail !== '' ? $fromEmail : null,
            fromName: $fromName !== '' ? $fromName : null,
            linkedUrlsText: $linkedUrlsText,
        );

        $content = [['type' => 'text', 'text' => $userPromptText]];
        foreach ($images as $img) {
            $content[] = [
                'type' => 'image_url',
                'image_url' => ['url' => $img, 'detail' => 'high'],
            ];
        }

        [$result, $verifierItems, $crossCheck] = $this->visionChat(
            [
                ['role' => 'system', 'content' => ParseItemsUnifiedPrompt::systemMessage()],
                ['role' => 'user', 'content' => $content],
            ],
            [
                'temperature' => 0,
                // photo_descriptions[] CoT + items[]: запас на ≤8 фото + ~10 items.
                'max_tokens' => 8192,
                'response_format' => ['type' => 'json_object'],
            ],
        );

        $parsed = json_decode($result['content'] ?? '', true);
        $items = $parsed['items'] ?? [];
        if ($crossCheck && is_array($items)) {
            $items = self::keepAgreedArticles($items, $verifierItems, $userPromptText);
        }
        $invoiceAnalysis = $parsed['invoice_analysis'] ?? null;
        $photoDescriptions = is_array($parsed['photo_descriptions'] ?? null)
            ? $parsed['photo_descriptions']
            : [];

        Log::warning('parseItemsUnified: GPT responded', [
            'images' => count($images),
            'subject_preview' => mb_substr($subject, 0, 60),
            'body_chars' => mb_strlen($body),
            'linked_urls_chars' => $linkedUrlsText !== null ? mb_strlen($linkedUrlsText) : 0,
            'finish_reason' => $result['raw']['choices'][0]['finish_reason'] ?? null,
            'usage' => $result['usage'] ?? null,
            'invoice_analysis' => $invoiceAnalysis,
            'items_count' => count($items),
            'photo_descriptions' => $photoDescriptions,
            'image_index_distribution' => array_count_values(array_filter(array_map(
                fn ($it) => $it['image_index'] ?? null,
                $items,
            ), fn ($v) => $v !== null)),
        ]);

        $normalizedItems = array_values(array_filter(
            array_map(function (array $item) use ($attachmentIds) {
                $normalized = $this->normalizeParsedItem($item);
                if ($normalized === null) {
                    return null;
                }
                // image_index → email_attachments.id (та же логика, что в
                // parseItemsFromPhotoMarkings).
                [$normalized['email_attachment_id'], $normalized['email_attachment_ids']] = self::photoAttachments($item, $attachmentIds);

                return $normalized;
            }, self::splitMultiArticleItems($items)),
            fn ($i) => $i !== null,
        ));

        // Phase 2.4b fallback: 1×1 trivial bind (см. parseItemsFromPhotoMarkings).
        $itemsWithoutAtt = array_keys(array_filter(
            $normalizedItems,
            fn ($it) => empty($it['email_attachment_id']),
        ));
        $usedAttIds = array_filter(array_map(
            fn ($it) => $it['email_attachment_id'] ?? null,
            $normalizedItems,
        ));
        $unusedAttIds = array_values(array_diff(
            array_filter($attachmentIds, fn ($id) => $id !== null),
            $usedAttIds,
        ));
        if (count($itemsWithoutAtt) === 1 && count($unusedAttIds) === 1) {
            $itemIdx = $itemsWithoutAtt[0];
            $normalizedItems[$itemIdx]['email_attachment_id'] = $unusedAttIds[0];
            Log::info('parseItemsUnified: trivial 1×1 photo fallback applied', [
                'item_index' => $itemIdx,
                'email_attachment_id' => $unusedAttIds[0],
            ]);
        }

        return $normalizedItems;
    }

    /**
     * Vision-парсинг ФОТО маркировки/шильдика товара (НЕ табличного документа).
     * Промпт другой: ожидаем фото детали в руке/на полке/в коробке/инфо-табличку
     * с артикулом и брендом. qty обычно не виден на фото — берём из reference text
     * (тело письма «нужны 3 комплекта») или null.
     *
     * Phase 2: дополнительно резолвим `image_attachment_id` — Vision возвращает
     * `image_index` (0..N-1), мапим в id переданных EmailAttachment в том же
     * порядке, что и data:URI'ы. Если index out-of-range / null — оставляем
     * email_attachment_id = null (UI покажет дефолтную заглушку).
     *
     * @param array<string> $images data:image/...;base64,...
     * @param list<int|null> $attachmentIds id из email_attachments в порядке $images
     * @return array<array{name: string, brand: ?string, article: ?string, qty: float, unit: string, note: ?string, email_attachment_id: ?int}>
     */
    private function parseItemsFromPhotoMarkings(
        array $images,
        ?string $referenceText = null,
        array $attachmentIds = [],
        array $known = [],
    ): array {
        // Срезаем оба массива симметрично, чтобы маппинг index→id не съехал.
        $images = array_slice($images, 0, self::PHOTO_BATCH);
        $attachmentIds = array_slice($attachmentIds, 0, self::PHOTO_BATCH);

        $intro = "Ты — парсер заявок на запчасти лифтового оборудования.\n"
            . "На изображениях — ФОТО товара (шильдик, маркировка, бирка, упаковка,\n"
            . "распечатка с артикулом). Это НЕ таблица заявки. Извлеки позиции,\n"
            . "которые заказчик хочет купить.\n\n";

        if ($referenceText !== null && mb_strlen(trim($referenceText)) >= 5) {
            $ref = mb_substr(trim($referenceText), 0, 4000);
            $intro .= "ТЕКСТ ПИСЬМА ЗАКАЗЧИКА (subject + body):\n```\n{$ref}\n```\n\n"
                . "В тексте может быть указано количество («нужно 3 комплекта», «5 шт»).\n"
                . "Если qty явно указан в тексте — используй его. Если в тексте нет —\n"
                . "qty=1 (одна штука по умолчанию для фото шильдика).\n\n"
                . "═══ ПРИОРИТЕТ ТЕКСТА НАД ФОТО ═══\n"
                . "Если в тексте письма ЕСТЬ НУМЕРОВАННЫЙ список позиций (строки\n"
                . "начинаются с «1.», «2.», «1)», «- » с номерами и т.п.) — этот\n"
                . "список AUTHORITATIVE: он определяет СКОЛЬКО позиций и КАКИЕ.\n\n"
                . "ОБЯЗАТЕЛЬНО:\n"
                . "  • Верни ОТДЕЛЬНУЮ позицию на КАЖДЫЙ пункт текстового списка,\n"
                . "    даже если на фото для неё нет соответствия (тогда article=null,\n"
                . "    brand=null, name из текста, qty из текста).\n"
                . "  • НЕ объединяй два пункта текста в одну позицию только потому,\n"
                . "    что их фото похожи. Пример: «1. Отводка Левая» + «2. Отводка\n"
                . "    Правая» — это РАЗНЫЕ позиции, даже если фото одинаковы. То же\n"
                . "    с парами «Верхний/Нижний», «Внутренний/Внешний», «M/F»,\n"
                . "    «Серый/Чёрный», «без подсветки/с подсветкой».\n"
                . "  • НЕ создавай позиции, которых нет в тексте, на основании\n"
                . "    «лишних» фото (пакетный снимок, логотип, упаковка).\n"
                . "  • Подбирай каждому пункту текста ОДНО фото (то, на котором видна\n"
                . "    подходящая маркировка). Остальные фото к этой позиции\n"
                . "    игнорируй для image_index.\n\n"
                . "Если в тексте нумерованного списка нет — работаем по фото,\n"
                . "количество позиций = количеству уникальных товаров на фото.\n\n";
        } else {
            $intro .= "Текст письма пустой/недоступен. qty=1 по умолчанию для каждого\n"
                . "уникального товара на фото.\n\n";
        }

        $intro .= "ПРАВИЛА ИЗВЛЕЧЕНИЯ:\n"
            . "• артикул — это ЛЮБОЙ уникальный буквенно-цифровой код товара на\n"
            . "  шильдике/маркировке/штрих-коде/наклейке. Активно ищи его в полях\n"
            . "  с подписями: PRODUCT CODE / CODE / ART / ARTICLE / артикул / арт. /\n"
            . "  PART NO / P/N / TYPE / TYP / Modell / Model / REF / ITEM / № п/п /\n"
            . "  S/N (только если нет других кодов) и т.п. Если подписи нет, но\n"
            . "  возле логотипа бренда / на основной строке шильдика есть компактный\n"
            . "  буквенно-цифровой код 5-20 символов — это тоже артикул.\n"
            // Примеры кодов по брендам (KONE — KM897294…) убраны 25.11.2026: по ним модель
            // выдавала «код как у KONE», которого на фото нет (MZ2026-03100, KM8534910).
            . "• артикул — ТОЛЬКО символы, которые реально напечатаны и видны на ЭТОМ\n"
            . "  фото. НЕ восстанавливай и НЕ дописывай код по известному формату\n"
            . "  бренда (KM… у KONE, GAA…/ZAA… у OTIS и т.п.) или по своим знаниям о\n"
            . "  детали. Если хоть один символ не читается уверенно — article: null,\n"
            . "  а то, что видно, напиши в note («на этикетке: FCU07?5…»).\n"
            . "• артикул копируй ПОСИМВОЛЬНО как видишь (не путай B↔8↔0, O↔0, I↔1,\n"
            . "  кириллицу/латиницу С/C, А/A, В/B, Х/X, Р/P, Н/H). Включай точки,\n"
            . "  дефисы, слэши если они часть кода.\n"
            . "• Если на шильдике несколько кодов (PRODUCT CODE и BATCH/SERIAL/DATE)\n"
            . "  — артикул это тот код, что под подписью PRODUCT CODE / ART / TYPE.\n"
            . "  S/N и серийники — НЕ артикул (они уникальны для каждой единицы).\n"
            . "• бренд (поле `brand`) — производитель ИМЕННО ЭТОЙ ДЕТАЛИ.\n"
            . "  Источники по приоритету (НЕ ВЫДУМЫВАЙ):\n"
            . "    1) Логотип/надпись на самом шильдике детали (бренд возле\n"
            . "       логотипа, в углу шильдика, под подписью MAKER/MFR/Made by).\n"
            . "    2) OEM-fallback от ШАПКИ ГРУППЫ в тексте письма. Если в\n"
            . "       тексте есть преамбула «для Лифт пассажирский Schindler\n"
            . "       №7909814 — кнопка вызова, масленка...» — это шапка, и\n"
            . "       для каждой позиции под ней brand=марка лифта (Schindler)\n"
            . "       если на её шильдике явного бренда нет. Шапки бывают:\n"
            . "       «для Лифт … KONE 4000R», «1. Лифт OTIS 2000R, зав. № X:»,\n"
            . "       «по 2-му лифту Sigma», «эскалатор OTIS NCE 9500, секция 2».\n"
            . "       Шапка действует на ВСЕ позиции под ней до следующей шапки/\n"
            . "       конца письма.\n"
            . "    3) Если ни на шильдике, ни в шапке группы нет — brand=null.\n"
            . "  Категорически ЗАПРЕЩЕНО:\n"
            . "    - подставлять бренд на основе своих общих знаний о том, какой\n"
            . "      производитель типичен для этой категории детали, региона или\n"
            . "      типа клиента. Любой бренд должен иметь явный источник:\n"
            . "      логотип/надпись на шильдике, текст позиции, или шапку группы;\n"
            . "    - использовать как brand клиента/отправителя/домен email;\n"
            . "    - дописывать к бренду расшифровку (полное наименование, страну).\n"
            . "  null ВСЕГДА лучше, чем выдуманное значение.\n"
            . "• name — самодостаточное описание (тип + бренд + ключевые параметры).\n"
            . "  Если на шильдике нет описания типа («плата управления», «датчик»,\n"
            . "  «реле») — используй артикул + бренд («Плата OTIS GBA26800S2»).\n"
            . "• если несколько разных шильдиков → отдельная позиция на каждый\n"
            . "• если один и тот же товар сфотографирован с РАЗНЫХ ракурсов — это\n"
            . "  ОДНА позиция, не дублируй; ИСКЛЮЧЕНИЕ: текст явно перечисляет\n"
            . "  эти варианты как разные позиции (см. правило приоритета текста)\n"
            . "• надпись может быть снята повёрнутой или вверх ногами (торец подшипника,\n"
            . "  корпус детали) — читай её в правильной ориентации, а не задом наперёд.\n"
            // Замеры штангенциркулем (MZ2026-03414): раньше терялись, и подсказка просила размеры, уже присланные.
            . "• ЗАМЕРЫ: если на фото деталь измеряют (штангенциркуль, линейка, рулетка) —\n"
            . "  запиши в note позиции, ЧТО измеряют: «на фото замеры штангенциркулем:\n"
            . "  наружный диаметр, ширина, диаметр оси — показания см. на фото». Сами\n"
            . "  показания НЕ переписывай: шкалу на фото надёжно не прочитать.\n"
            . "  Замеры со всех фото этой детали — в одну позицию.\n"
            . "• если на фото видна посторонняя инфо (логотип компании БЕЗ артикула,\n"
            . "  реклама, чек, штрих-код БЕЗ читаемых цифр) — игнорируй.\n"
            . "  НО: если штрих-код подписан цифрами/буквами под линиями — это\n"
            . "  валидный артикул, бери его.\n\n"
            . "═══ M-SKU ВНУТРЕННИЙ КОД РЯДОМ С OEM ═══\n"
            . "Если в таблице/тексте рядом с OEM-артикулом (XAA332DS2, RUS0538154,\n"
            . "GBA21230F10 и т.п.) В ПЛОТНОЙ близости (соседняя строка, соседняя\n"
            . "ячейка таблицы) виден код вида M\\d{4,6} (M00482, M13799, M33374,\n"
            . "M06476 — внутренний SKU MyZip) — это НЕ отдельный товар. Это\n"
            . "ВТОРОЙ артикул той же позиции. Складывай ОБА артикула в поле\n"
            . "`article` через запятую: «XAA332DS2, M06476».\n"
            . "M-SKU критичен для матчинга, поэтому НИКОГДА не выкидывай его\n"
            . "и не теряй, даже если он стоит ниже OEM в отдельной ячейке таблицы.\n\n";

        // Phase 2.4a: двухшаговый Chain-of-Thought:
        //  1) описать каждое фото отдельно — главный объект и побочные товары
        //     в кадре (`photo_descriptions[]`);
        //  2) только потом подбирать image_index для каждой позиции, выбирая
        //     фото где товар *главный* объект (closeup label), а не где он
        //     просто виден в кадре.
        //
        // Это лечит Vision dup-mapping (один общий план «прилипает» к двум
        // позициям) и cases когда модель угадывает фото для item'а без
        // подходящего closeup'а.
        // Multi-invoice case — на фото / в reference text может быть несколько
        // блоков-счетов (например клиент шлёт screenshot Outlook'а с таблицей
        // «1 счет:» и «2 счет:» подряд). Каждая позиция должна нести invoice_index,
        // иначе backend-dedupe схлопнет одинаковые article+qty между счетами.
        $intro .= "═══ ТЕКСТ И ФОТО ДОПОЛНЯЮТ ДРУГ ДРУГА ═══\n"
            . "Текст письма и фото — ДВА ИСТОЧНИКА. Они НЕ конкурируют, а\n"
            . "ДОПОЛНЯЮТ друг друга. Извлекай всю информацию из обоих.\n\n"
            . "Текст обычно даёт: name (полное описание), qty, unit, иногда article.\n"
            . "Фото-шильдик даёт: article, brand, иногда уточнение типа.\n\n"
            . "ПРИОРИТЕТ ИСТОЧНИКОВ ПО ПОЛЯМ:\n"
            . "  • `name` — берётся из текста, если в тексте есть полное описание\n"
            . "    («Кнопка приказа с маркировкой Вызов диспетчера, шлифованная»).\n"
            . "    НЕ заменяй name из текста на голый article. НЕ копируй artical\n"
            . "    в name. Если в тексте только артикул без описания и фото\n"
            . "    показывает тип — собери name из артикула+типа+бренда\n"
            . "    («Плата OTIS GBA26800S2»).\n"
            . "  • `article` — приоритет у того, что НАПИСАЛ КЛИЕНТ В ТЕКСТЕ.\n"
            . "    Если в тексте позиции уже есть артикул (KA302-BEL-2NC,\n"
            . "    KM768080G01, M02016 и т.п.) — оставь его, НЕ ищи на фото\n"
            . "    второй. Если в тексте артикула НЕТ И позиции привязано\n"
            . "    фото с has_readable_marking=true — прочти артикул со шильдика\n"
            . "    и положи в article.\n"
            . "  • `brand` — аналогично article: текст приоритетнее, фото\n"
            . "    дополняет если в тексте бренд не указан.\n"
            . "  • `qty`, `unit` — всегда из текста (на фото их обычно нет).\n\n"
            . "НИКОГДА НЕ ТЕРЯЙ информацию, которую КЛИЕНТ ЯВНО НАПИСАЛ.\n"
            . "Если клиент написал артикул в тексте — он ДОЛЖЕН попасть в `article`,\n"
            . "вне зависимости от того что показывает или не показывает фото.\n\n"
            . "═══ ВАЖНО: НЕСКОЛЬКО СЧЕТОВ В КАДРЕ ═══\n"
            . "Если на фото / в подписи / в reference text видны НЕСКОЛЬКО блоков\n"
            . "счетов (подзаголовки «1 счет», «1 счёт», «2 счет:», «Счёт №1»,\n"
            . "«Invoice 1», «КП 1» и т.п.), то каждая позиция = отдельный item\n"
            . "со своим invoice_index (1-based индекс блока). ДАЖЕ если в счёте 2\n"
            . "повторяется тот же артикул что в счёте 1 — это НЕ дубль, а\n"
            . "отдельная позиция второго счёта. Не сливай между блоками.\n\n"
            . "Если счёт один — у всех items invoice_index=1.\n\n"
            . "═══ КРИТИЧЕСКОЕ: ПАРАМЕТРЫ ОДНОГО ТОВАРА vs РАЗНЫЕ ПОЗИЦИИ ═══\n"
            . "Короткое перечисление в тексте через запятую/точку, где у токенов\n"
            . "НЕТ собственного qty / артикула / единицы измерения — это ПАРАМЕТРЫ\n"
            . "одной позиции, а НЕ несколько разных товаров. Не дроби такие\n"
            . "перечисления на отдельные items.\n\n"
            . "Сигналы что это параметрический кластер ОДНОГО товара:\n"
            . "  • Каждый токен — короткое прилагательное / существительное-режим\n"
            . "    (1-3 слова), без числа, без «шт», «компл.», «м», без артикула.\n"
            . "  • Токены образуют типичный для лифтового мира параметрический набор:\n"
            . "      – назначение объекта: «жилое», «жильё», «общественное»,\n"
            . "        «грузовое», «административное», «промышленное»;\n"
            . "      – режим работы: «одиночная», «парная», «групповая», «дуплекс»,\n"
            . "        «триплекс», «коллективное управление»;\n"
            . "      – тип привода: «регулируемый», «нерегулируемый», «частотный»,\n"
            . "        «двухскоростной», «гидравлический»;\n"
            . "      – питание: «однофазное», «трёхфазное», «220В», «380В»;\n"
            . "      – исполнение: «настенное», «навесное», «врезное»,\n"
            . "        «реверсивное», «реверс», «нереверс».\n"
            . "  • Тип товара назван ОДИН раз — в теме письма / в одной фразе тела\n"
            . "    («+ фото платы», «Плата ...», «нужен блок ...») / в подписи фото.\n"
            . "  • Прикреплён ОДИН шильдик / фото-карточка одной детали.\n\n"
            . "В таких случаях → ОДНА позиция. Тип товара бери из явного упоминания\n"
            . "в письме (тема, тело, подпись фото), параметры сохраняй в name через\n"
            . "запятую/скобки И в note. Если тип товара не назван нигде явно —\n"
            . "используй обобщённый («Плата управления», «Шильдик ...») и положи\n"
            . "параметры в note.\n\n"
            . "✅ Текст: «Жилье, одиночная, нерегулируемый. + фото платы»\n"
            . "   Тема: «Запрос на плату управления УЛ»\n"
            . "   → items: [{name: \"Плата управления (жилое, одиночная работа, нерегулируемый привод)\",\n"
            . "              brand: null, article: ... (с фото), qty: 1, unit: \"шт.\",\n"
            . "              note: \"параметры: жилое, одиночная, нерегулируемый\",\n"
            . "              invoice_index: 1, image_index: 0}]\n"
            . "❌ НЕЛЬЗЯ: 3 позиции «Жилье» / «Одиночная» / «Нерегулируемый» — это\n"
            . "   характеристики ОДНОЙ платы, а не разные товары.\n\n"
            . "ЭВРИСТИКА СОМНЕНИЯ: одна короткая фраза (≤ 10 слов) без qty + фото\n"
            . "одной детали ≈ 1 позиция с параметрами. Сматчить три прилагательных\n"
            . "из такой фразы на три разные платы каталога — НИКОГДА.\n\n"
            . "Это правило ПЕРЕВЕШИВАЕТ дефолтное «количество позиций = количество\n"
            . "уникальных товаров на фото»: если 1 фото детали + 3 прилагательных в\n"
            . "тексте → 1 позиция, а не 3.\n\n"
            . "═══ ШАГ 1: ОПИСАНИЕ ФОТО ═══\n"
            . "Прежде чем выводить позиции, для КАЖДОГО фото (по порядку, начиная с 0)\n"
            . "запиши в `photo_descriptions[]`:\n"
            . "  • `index` — порядковый номер фото (0..N-1)\n"
            . "  • `main_subject` — что главный/центральный объект фото в одной фразе\n"
            . "    (например «closeup шильдика контактора Schneider A013250», «общий план\n"
            . "    двух устройств на ладони», «упаковка/коробка», «логотип бренда»,\n"
            . "    «штрих-код без артикула»)\n"
            . "  • `secondary_items` — массив других товаров, которые видны в кадре, но\n"
            . "    НЕ главный объект (пустой массив если только один товар или фото\n"
            . "    нерелевантно)\n"
            . "  • `has_readable_marking` — true если на фото читается артикул/маркировка\n\n";

        $intro .= "═══ ШАГ 2: ВЫБОР image_index ДЛЯ ПОЗИЦИЙ ═══\n"
            . "Для каждой позиции в `items[]` поставь `image_index` следуя правилам:\n\n"
            . "1) **Главный объект, а не «виден в кадре».** Выбирай только то фото,\n"
            . "   где этот товар — main_subject. Если товар фигурирует лишь как\n"
            . "   secondary_items на общем плане — это НЕ повод выбрать его.\n"
            . "2) **Предпочтение closeup'у.** Если для одной позиции есть и общий\n"
            . "   план, и closeup label/маркировки — ВСЕГДА выбирай closeup\n"
            . "   (has_readable_marking=true).\n"
            . "3) **Уникальность.** Один image_index можно присваивать НЕСКОЛЬКИМ\n"
            . "   позициям ТОЛЬКО если это group-shot, где все эти товары стоят\n"
            . "   в равной композиции (например пакет с тремя одинаковыми платами).\n"
            . "   Если у каждой позиции есть собственный closeup — выбирай его,\n"
            . "   а не повторяй общий план.\n"
            . "4) **Лучше null, чем угадывать.** Если для позиции НЕТ фото, где этот\n"
            . "   товар главный объект, или вообще нет подходящего фото — `image_index: null`.\n"
            . "   Неверная привязка хуже отсутствия привязки.\n"
            . "5) **`image_indexes`** — ВСЕ фото, где эта деталь — главный объект: другие\n"
            . "   ракурсы, замеры, шильдик, деталь в узле (включая image_index). Те же\n"
            . "   правила: общий план, где деталь лишь видна, и фото другой позиции — не её.\n"
            . "   Похожие позиции (левая / правая / центральная, верхняя / нижняя): фото,\n"
            . "   по которому не понять, какая это из них, — ни к одной в image_indexes.\n"
            . "   Разные детали одного типа (два разных энкодера) — разные позиции.\n"
            . "   Нет таких фото — [].\n\n";

        $intro .= "═══ ФОРМАТ ОТВЕТА ═══\n"
            . "Строго JSON без markdown:\n"
            . '{'
            . '"photo_descriptions":['
                . '{"index":0,"main_subject":"...","secondary_items":["...","..."],"has_readable_marking":true}'
            . '],'
            . '"items":['
                . '{"name":"...","brand":"...","article":"...","qty":1,"unit":"шт.","invoice_index":1,"note":null,"image_index":0,"image_indexes":[0]}'
            . ']}'
            . "\n\nПоле invoice_index ОБЯЗАТЕЛЬНОЕ для каждого item. Дефолт = 1\n"
            . "(один счёт). Для multi-invoice выставляй 1/2/3... по блокам.";

        if ($known !== []) {
            $intro .= "\n\n═══ ЭТО ПРОДОЛЖЕНИЕ: ДРУГИЕ ФОТО ТОГО ЖЕ ПИСЬМА ═══\n"
                . "По первым фото письма уже записаны позиции:\n"
                . implode("\n", array_map(
                    fn (array $k, int $n) => "[{$n}] ".mb_substr((string) ($k['name'] ?? ''), 0, 160)
                        .(! empty($k['article']) ? ' | артикул '.$k['article'] : ' | артикул не прочитан'),
                    array_values($known),
                    array_keys(array_values($known)),
                ))."\n"
                . "К каждой позиции в items[] добавь поле `known`:\n"
                . "  • на фото из ЭТОЙ пачки та же деталь (другой ракурс, шильдик, замер) —\n"
                . "    `known`: её номер из списка, артикул и замеры допиши, если видны;\n"
                . "  • детали в списке нет — `known`: null, это новая позиция;\n"
                . "  • похожая, но другая деталь (другой размер, другой набор роликов,\n"
                . "    левая/правая) — новая позиция, `known`: null.\n"
                . "Записанные позиции, которых на этих фото НЕТ, не повторяй — даже если они\n"
                . "есть в списке текста письма: они уже учтены.\n";
        }

        $content = [['type' => 'text', 'text' => $intro]];
        foreach ($images as $img) {
            $content[] = [
                'type' => 'image_url',
                'image_url' => ['url' => $img, 'detail' => 'high'],
            ];
        }

        [$result, $verifierItems, $crossCheck] = $this->visionChat(
            [['role' => 'user', 'content' => $content]],
            [
                'temperature' => 0,
                // CoT-preamble (photo_descriptions[]) добавляет ~80-150 токенов
                // на каждое фото — поднимаем потолок чтобы не обрезать ответ.
                'max_tokens' => 6144,
                'response_format' => ['type' => 'json_object'],
            ],
        );

        $parsed = json_decode($result['content'] ?? '', true);
        $items = $parsed['items'] ?? [];
        if ($crossCheck && is_array($items)) {
            $items = self::keepAgreedArticles($items, $verifierItems, (string) $referenceText);
        }
        $photoDescriptions = is_array($parsed['photo_descriptions'] ?? null)
            ? $parsed['photo_descriptions']
            : [];

        Log::info('parseItemsFromPhotoMarkings: GPT responded', [
            'images' => count($images),
            'reference_text_chars' => $referenceText !== null ? mb_strlen($referenceText) : 0,
            'finish_reason' => $result['raw']['choices'][0]['finish_reason'] ?? null,
            'usage' => $result['usage'] ?? null,
            'photo_descriptions_count' => count($photoDescriptions),
            // Для regress-анализа: видно, как Vision сам себе обосновал image_index.
            'photo_descriptions' => $photoDescriptions,
            'image_index_distribution' => array_count_values(array_filter(array_map(
                fn ($it) => $it['image_index'] ?? null,
                $items,
            ), fn ($v) => $v !== null)),
        ]);

        $normalizedItems = array_values(array_filter(
            array_map(function (array $item) use ($attachmentIds) {
                $normalized = $this->normalizeParsedItem($item);
                if ($normalized === null) {
                    return null; // service item — отфильтруется ниже
                }
                // Phase 2: резолв image_index → конкретный email_attachments.id.
                // Если Vision не вернул index, вернул не-int, или out-of-range —
                // FK остаётся null (заглушка в UI).
                [$normalized['email_attachment_id'], $normalized['email_attachment_ids']] = self::photoAttachments($item, $attachmentIds);
                // Номер уже записанной позиции — для следующих пачек фото (mergePhotoBatch).
                if (is_int($item['known'] ?? null)) {
                    $normalized['__known'] = $item['known'];
                }

                return $normalized;
            }, self::splitMultiArticleItems($items)),
            fn ($i) => $i !== null,
        ));

        // Phase 2.4b fallback: тривиальный случай 1×1.
        // Vision-промпт «лучше null чем угадывать» (CoT a39e314) иногда
        // возвращает image_index=null даже когда у заявки ровно одно фото
        // и одна позиция — например, close-up шильдика, где «главный объект»
        // с точки зрения LLM = шильдик, а не товар. Это false null:
        // менеджер всё равно привяжет вручную, а 1-к-1 связь однозначна.
        $itemsWithoutAtt = array_keys(array_filter(
            $normalizedItems,
            fn ($it) => empty($it['email_attachment_id']),
        ));
        $usedAttIds = array_filter(array_map(
            fn ($it) => $it['email_attachment_id'] ?? null,
            $normalizedItems,
        ));
        $unusedAttIds = array_values(array_diff(
            array_filter($attachmentIds, fn ($id) => $id !== null),
            $usedAttIds,
        ));
        if (count($itemsWithoutAtt) === 1 && count($unusedAttIds) === 1) {
            $itemIdx = $itemsWithoutAtt[0];
            $normalizedItems[$itemIdx]['email_attachment_id'] = $unusedAttIds[0];
            Log::info('RequestItemParsingService: trivial 1×1 photo fallback applied', [
                'item_index' => $itemIdx,
                'email_attachment_id' => $unusedAttIds[0],
                'reason' => 'Vision returned image_index=null but only one item/photo — safe auto-bind',
            ]);
        }

        return $normalizedItems;
    }

    /**
     * Дедупликация внутри уже распарсенного списка (фото + pdf могут вернуть
     * одну и ту же позицию). Ключ — артикул (нормализованный) либо имя,
     * без учёта qty.
     *
     * Поведение для qty (изменено 2026-05-22):
     *  - Дубли в РАМКАХ одного invoice_index СУММИРУЮТСЯ. Две строки
     *    «AVNS4 qty=4» → одна позиция qty=8 (а не qty=4 как раньше).
     *  - Multi-invoice (M-2026-1032) по-прежнему НЕ слипается между счетами:
     *    invoice_index разный → разные ключи.
     *  - Если случай «photo+text показывают одну позицию» попадает под
     *    суммирование (qty=1 + qty=1 → 2) — менеджер увидит баннер
     *    «было/стало» во вкладке Позиции и поправит руками. Сознательный
     *    компромисс, чтобы НЕ терять qty в xlsx-кейсах с реальными
     *    повторами одного артикула (типичный сценарий: клиент дважды
     *    занёс позицию в файле, ожидая сумму).
     *
     * Каждому kept-item клеятся служебные поля:
     *  - `__merged_from`: список съеденных дублей (для UI / parsing_meta).
     *  - `__qty_summed`: итоговая сумма qty (если было слияние). Persister
     *    берёт её приоритетно вместо item['qty'].
     */
    /**
     * Числа в названии (со знаком), отсортированные — дискриминатор «тот же ли товар».
     *
     * @return list<string>
     */
    private static function nameNumbers(string $name): array
    {
        preg_match_all('/-?\d+/u', $name, $m);
        $tokens = $m[0] ?? [];
        sort($tokens, SORT_STRING);

        return $tokens;
    }

    /**
     * Слова-варианты в названии (сторона, направление, НО/НЗ, цвет, исполнение) — для «тот же ли товар».
     *
     * @return list<string>
     */
    public static function variantMarks(string $name): array
    {
        $n = ' '.mb_strtolower($name).' ';
        $marks = [];
        foreach ([
            'лев' => '/(?<!\p{L})лев\p{L}*/u', 'прав' => '/(?<!\p{L})прав\p{L}*/u',
            'верх' => '/(?<!\p{L})(?:верх\p{L}*|вверх)/u', 'низ' => '/(?<!\p{L})(?:ниж\p{L}*|вниз|низ)(?!\p{L})/u',
            'откр' => '/(?<!\p{L})открыт\p{L}*/u', 'закр' => '/(?<!\p{L})закрыт\p{L}*/u',
            'no' => '/(?<![\p{L}\p{N}])(?:no|но|н\.о\.)(?![\p{L}\p{N}])/u', 'nc' => '/(?<![\p{L}\p{N}])(?:nc|нз|н\.з\.)(?![\p{L}\p{N}])/u',
            'красн' => '/красн/u', 'син' => '/(?<!\p{L})син\p{L}*/u', 'зел' => '/зел[её]н/u', 'бел' => '/(?<!\p{L})бел\p{L}*/u',
            'черн' => '/ч[её]рн/u', 'желт' => '/ж[её]лт/u', 'сер' => '/(?<!\p{L})сер(?:ый|ая|ое|ые|ого)/u', 'янтар' => '/янтар/u',
            'спар' => '/спар[её]н/u', 'одиноч' => '/одиночн/u', 'кабин' => '/(?<!\p{L})кабин/u', 'противовес' => '/противовес/u',
            'кругл' => '/кругл/u', 'квадр' => '/квадрат/u', 'наруж' => '/наружн/u', 'внутр' => '/внутрен/u',
            'больш' => '/больш/u', 'мал' => '/(?<!\p{L})мал(?:ый|ая|ое|енький)/u', 'средн' => '/средн/u',
        ] as $mark => $re) {
            if (preg_match($re, $n)) {
                $marks[] = $mark;
            }
        }

        return $marks;
    }

    /** «БРО.364.025 ТУ», «НЩО.364.006ТУ», «ГОСТ 12345-78», «ТУ 3428-001-…» — обозначение стандарта. */
    private static function isStandardDesignation(string $article): bool
    {
        return (bool) preg_match('/(?<!\p{L})(?:ТУ|ГОСТ|ОСТ|СТО)(?!\p{L})/u', mb_strtoupper($article));
    }

    private function dedupeWithinList(array $items): array
    {
        $seenIndex = []; // key => index в $result
        $result = [];
        foreach ($items as $item) {
            // Номер ТУ/ГОСТ — обозначение стандарта, а не артикул: по одному ТУ делают и вилку,
            // и розетку. «Вилка РП10-7ЛП БРО.364.025 ТУ» и «Розетка РП10-7ЛП БРО.364.025 ТУ»
            // (MZ2026-01489) слиплись в вилку на 20 шт. Такие позиции сравниваем по названию.
            $base = self::isStandardDesignation((string) ($item['article'] ?? ''))
                ? ''
                : $this->normalizeArticle($item['article'] ?? null);
            if ($base === '') {
                $base = mb_strtolower(trim($item['name'] ?? ''));
            }
            if ($base === '') {
                continue;
            }
            $invoiceIndex = (int) ($item['invoice_index'] ?? 1);
            $key = $base . '|inv=' . $invoiceIndex;
            // Две строки ОДНОГО файла с общим «артикулом», но разными числами в названии —
            // разные товары: «Предохранитель D02 (жёлтый) 25 А» и «… (белый) 35 А» (ДМА,
            // MZ2026-00483) слипались в одну позицию на 10 шт. Как у бейджа «⚠ дубль»
            // (RequestItemPersister::numericTokens). Между разными источниками (фото + текст
            // про одну деталь) правило прежнее.
            if (isset($seenIndex[$key])) {
                $winner = $result[$seenIndex[$key]];
                if (($winner['__source'] ?? null) === ($item['__source'] ?? null)
                    && self::nameNumbers((string) ($winner['name'] ?? '')) !== self::nameNumbers((string) ($item['name'] ?? ''))) {
                    $key .= '|num='.implode(',', self::nameNumbers((string) ($item['name'] ?? '')));
                }
                // Варианты одного артикула — разные товары: «стрелка вверх» и «вниз» (AK-25B) слипались в «вверх» на 20
                // (MZ2026-02989), NO и NC — в «NO» на 8 (MZ2026-03225), левый и правый VF5+ — в «левый» на 6.
                $wv = self::variantMarks((string) ($winner['name'] ?? ''));
                $iv = self::variantMarks((string) ($item['name'] ?? ''));
                if ($wv !== $iv && ($wv !== [] || $iv !== [])) {
                    $key .= '|var='.implode(',', $iv);
                }
            }
            $thisQty = (float) ($item['qty'] ?? 0);

            $droppedEntry = [
                'source' => $item['__source'] ?? null,
                'name' => (string) ($item['name'] ?? ''),
                'article' => $item['article'] ?? null,
                'qty' => (string) ($item['qty'] ?? ''),
                'reason' => 'same_normalized_article_inv',
                'dedup_key' => $key,
            ];

            if (isset($seenIndex[$key])) {
                // Слияние: суммируем qty в победителя и копим trace.
                $winnerIdx = $seenIndex[$key];
                // Повтор строки в ОДНОМ источнике (дважды в xlsx) — сумма. Тот же товар из РАЗНЫХ источников (фото и текст,
                // тело письма и вложение) — одна потребность: максимум (MZ2026-00992: 20 позиций с удвоенным количеством,
                // MZ2026-03408 5 → 10). Объединённый разбор видит одну деталь на нескольких фото — тоже максимум.
                $src = (string) ($item['__source'] ?? '');
                $bySrc = $result[$winnerIdx]['__qty_by_source'] ?? [(string) ($result[$winnerIdx]['__source'] ?? '') => (float) ($result[$winnerIdx]['qty'] ?? 0)];
                $bySrc[$src] = $src === 'unified' ? max($bySrc[$src] ?? 0.0, $thisQty) : ($bySrc[$src] ?? 0.0) + $thisQty;
                $newSum = max($bySrc);
                $result[$winnerIdx]['__qty_by_source'] = $bySrc;
                $result[$winnerIdx]['__qty_summed'] = $newSum;

                $droppedEntry['qty_summed_into'] = $newSum;
                $merged = $result[$winnerIdx]['__merged_from'] ?? [];
                $merged[] = $droppedEntry;
                $result[$winnerIdx]['__merged_from'] = $merged;
                $result[$winnerIdx]['email_attachment_ids'] = self::photoIds($result[$winnerIdx], $item);
                continue;
            }
            $seenIndex[$key] = count($result);
            $result[] = $item;
        }

        // Второй проход: cross-article dedupe для split-path кейса
        // «vision видит внутренний код шильдика, text видит наш M-SKU».
        // Если 2 позиции совпали по (name_normalized + qty + invoice_index),
        // но разные артикулы, И одна из них имеет паттерн M-SKU (M\d{4,}),
        // другая нет — объединяем с приоритетом M-SKU варианта.
        //
        // Кейс M-2026-1953/msg#5469: vision выдал
        // {art:"OA8522.5A/3874W7/81", name:"Плата VQC...", qty:1}, text выдал
        // {art:"M22198", name:"Плата VQC...", qty:1}. Это ОДНА позиция, наш
        // M-SKU должен победить (он matchable в catalog).
        return $this->crossArticleDedupe($result);
    }

    /**
     * Второй проход дедупликации: если name+qty+invoice совпадают, но
     * артикулы разные, и один из них M-SKU (наш каталожный номер),
     * мерджим в M-SKU вариант. Иначе оставляем оба (могут быть реально
     * разные позиции с одинаковым названием).
     *
     * @param array<int,array> $items
     * @return array<int,array>
     */
    private function crossArticleDedupe(array $items): array
    {
        if (count($items) < 2) {
            return $items;
        }

        // Группируем по (name_normalized + qty + invoice_index).
        $groups = []; // groupKey => [int $resultIdx, ...]
        foreach ($items as $idx => $item) {
            $name = mb_strtolower(trim((string) ($item['name'] ?? '')));
            // Нормализуем подряд идущие пробелы и убираем пунктуацию-разделители.
            $name = preg_replace('/\s+/u', ' ', $name) ?: $name;
            if ($name === '') {
                continue;
            }
            $qty = (float) ($item['qty'] ?? 0);
            $invoiceIndex = (int) ($item['invoice_index'] ?? 1);
            $groupKey = $name . '|qty=' . $qty . '|inv=' . $invoiceIndex;
            $groups[$groupKey][] = $idx;
        }

        $dropIndexes = [];
        foreach ($groups as $groupKey => $idxList) {
            if (count($idxList) < 2) {
                continue;
            }

            // Ищем позицию с M-SKU паттерном.
            $mSkuIdx = null;
            $nonMSkuIdxs = [];
            foreach ($idxList as $idx) {
                $art = (string) ($items[$idx]['article'] ?? '');
                if ($this->looksLikeInternalCatalogSku($art)) {
                    if ($mSkuIdx === null) {
                        $mSkuIdx = $idx;
                    } else {
                        // Уже есть M-SKU выше — дополнительные тоже идут в группу M-SKU,
                        // но если разные M-SKU — это РАЗНЫЕ позиции, не мерджим.
                        if (mb_strtoupper($this->normalizeArticle($items[$mSkuIdx]['article'] ?? null))
                            !== mb_strtoupper($this->normalizeArticle($items[$idx]['article'] ?? null))
                        ) {
                            // Разные M-SKU → группа не однородна, прерываем для безопасности.
                            $mSkuIdx = null;
                            $nonMSkuIdxs = [];
                            break;
                        }
                    }
                } else {
                    $nonMSkuIdxs[] = $idx;
                }
            }

            // Только если ровно один M-SKU и есть non-M-SKU — мерджим.
            if ($mSkuIdx === null || empty($nonMSkuIdxs)) {
                continue;
            }

            // Merge non-M-SKU позиции в M-SKU победителя.
            $winner = &$items[$mSkuIdx];
            $merged = $winner['__merged_from'] ?? [];
            foreach ($nonMSkuIdxs as $loserIdx) {
                $loser = $items[$loserIdx];
                $merged[] = [
                    'source' => $loser['__source'] ?? null,
                    'name' => (string) ($loser['name'] ?? ''),
                    'article' => $loser['article'] ?? null,
                    'qty' => (string) ($loser['qty'] ?? ''),
                    'reason' => 'cross_article_merge_to_m_sku',
                    'group_key' => $groupKey,
                ];
                $dropIndexes[$loserIdx] = true;
            }
            $winner['__merged_from'] = $merged;
            unset($winner);
        }

        if (empty($dropIndexes)) {
            return $items;
        }

        $result = [];
        foreach ($items as $idx => $item) {
            if (! isset($dropIndexes[$idx])) {
                $result[] = $item;
            }
        }

        Log::info('crossArticleDedupe: merged non-M-SKU positions into M-SKU', [
            'dropped' => count($dropIndexes),
            'remaining' => count($result),
        ]);

        return $result;
    }

    /**
     * Внутренний M-SKU паттерн: `M\d{4,}` (case-insensitive, кириллическая М тоже).
     * См. CatalogImportService::cyrillicLookalikeFold — используется в нашей
     * собственной нумерации каталога.
     */
    private function looksLikeInternalCatalogSku(string $article): bool
    {
        if ($article === '') {
            return false;
        }
        // Cyrillic М (U+041C) → ASCII M.
        $normalized = str_replace(["\u{041C}", "\u{043C}"], ['M', 'm'], $article);
        $normalized = mb_strtoupper(trim($normalized));

        // M-SKU: M + минимум 4 цифры (M02871, M22198, M03779, M04990, ...)
        return (bool) preg_match('/\bM\d{4,}\b/', $normalized);
    }

    /**
     * Отфильтровать только новые позиции (исключить дубли).
     *
     * @return array{new: array, duplicates: int}
     */
    /**
     * Наши логотип и картинка рекламного блока из подписи менеджера: клиент отвечает с цитатой, и они приходят
     * вложениями его письма — разбор принимал их за фото клиента (MZ2026-03621, 30.11.2026).
     */
    public static function isOwnEmbeddedImage(object $attachment): bool
    {
        $own = [\App\Services\Mail\OutgoingMailMimeBuilder::LOGO_CID, \App\Services\Marketing\MarketingBlockService::IMAGE_CID];
        $cid = trim((string) ($attachment->content_id ?? ''), "<> \t");
        $cid = explode('@', $cid)[0];
        $name = pathinfo((string) ($attachment->filename ?? ''), PATHINFO_FILENAME);

        return in_array($cid, $own, true) || in_array($name, $own, true);
    }

    /**
     * Наши коды позиций: артикул подобранной карточки и карточек в строках наших КП, сматченных с позицией.
     *
     * @return array<int, list<string>> id позиции => коды M#####
     */
    public static function ourSkusByItem(Collection $items): array
    {
        $ids = $items->pluck('id')->filter()->values();
        if ($ids->isEmpty()) {
            return [];
        }
        $out = [];
        foreach (\App\Models\RequestItem::query()->whereIn('id', $ids)->with('catalogItem:id,sku')->get(['id', 'catalog_item_id']) as $it) {
            if ($it->catalogItem?->sku) {
                $out[(int) $it->id][] = (string) $it->catalogItem->sku;
            }
        }
        foreach (\App\Models\OutboundQuoteItem::query()->whereIn('matched_request_item_id', $ids)->whereNotNull('matched_catalog_item_id')
            ->with('catalogItem:id,sku')->get(['id', 'matched_request_item_id', 'matched_catalog_item_id']) as $q) {
            if ($q->catalogItem?->sku) {
                $out[(int) $q->matched_request_item_id][] = (string) $q->catalogItem->sku;
            }
        }

        return array_map(fn ($s) => array_values(array_unique($s)), $out);
    }

    /** Слова, за которыми нет вида изделия: строка-код («Запасная часть M21595») может уточнять что угодно. */
    private const GENERIC_ITEM_WORDS = ['запасная', 'запчасть', 'товар', 'позиция', 'артикул', 'деталь', 'изделие', 'комплектующие'];

    /**
     * Новая строка — другой вид изделия, чем позиция (первое слово названия по основе), и общего артикула нет.
     *
     * @param  array<string, mixed>  $new
     */
    public static function otherKindOf(array $new, object $target): bool
    {
        $first = fn (string $s) => (string) (preg_split('/[^\p{L}]+/u', mb_strtolower(trim($s)), -1, PREG_SPLIT_NO_EMPTY)[0] ?? '');
        $kind = $first((string) ($new['name'] ?? ''));
        $targetKind = $first((string) ($target->parsed_name ?? ''));
        if (mb_strlen($kind) < 4 || mb_strlen($targetKind) < 4 || in_array($kind, self::GENERIC_ITEM_WORDS, true) || in_array($targetKind, self::GENERIC_ITEM_WORDS, true)) {
            return false;
        }
        if (\App\Services\Request\RequestItemPersister::sameKindExists((string) $new['name'], collect([(object) ['is_active' => true, 'parsed_name' => $target->parsed_name]]))) {
            return false;
        }
        $norm = fn ($s) => array_filter(array_map(fn ($c) => preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtoupper(trim($c))), preg_split('/[,;\s]+/u', (string) $s) ?: []), fn ($c) => mb_strlen($c) >= 4);
        $a = $norm(($new['article'] ?? '').' '.($new['name'] ?? ''));
        $b = $norm(($target->parsed_article ?? '').' '.($target->parsed_name ?? ''));

        return array_intersect($a, $b) === [];
    }

    public function filterNewItems(array $parsedItems, Collection $existingItems): array
    {
        $new = [];
        $duplicates = 0;

        foreach ($parsedItems as $parsed) {
            if ($this->isDuplicate($parsed, $existingItems)) {
                $duplicates++;
                continue;
            }
            $new[] = $parsed;
        }

        return ['new' => $new, 'duplicates' => $duplicates];
    }

    /**
     * Может ли позиция из ответа быть уточнением имеющейся, а не новым товаром. Нет, если: у неё наш артикул M…,
     * а у позиции другой M…; у позиции уже есть артикул, а новый код с ним не пересекается («DAA263B1 … M10058 – 8 шт»
     * влился в поз. 7, MZ2026-02290); явно другое количество («добавьте 4 шт GAA50AHF1», MZ2026-02051).
     *
     * @param  array<string, mixed>  $new
     */
    public static function canBeClarificationOf(array $new, object $target): bool
    {
        $norm = fn ($s) => array_values(array_filter(array_map(fn ($c) => preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtoupper(trim($c))),
            preg_split('/[,;]/u', (string) $s) ?: []), fn ($c) => mb_strlen($c) >= 4));
        $newSkus = self::ownSkusIn((string) ($new['article'] ?? '').' '.($new['name'] ?? ''));
        $targetSkus = self::ownSkusIn((string) ($target->parsed_article ?? '').' '.($target->parsed_name ?? ''));
        if ($newSkus !== [] && $targetSkus !== [] && array_intersect($newSkus, $targetSkus) === []) {
            return false;
        }
        $na = $norm($new['article'] ?? '');
        $ta = $norm($target->parsed_article ?? '');
        if ($na !== [] && $ta !== [] && array_intersect($na, $ta) === []) {
            return false;
        }
        $nq = (float) ($new['qty'] ?? 1);
        $tq = (float) ($target->parsed_qty ?? 1);

        return ! ($nq > 1 && abs($nq - $tq) > 0.001);
    }

    /**
     * Второй проход LLM на reply: разделяем «truly new» позиции и
     * «clarifications» (уточнение артикулов существующих позиций).
     *
     * Возвращает массив той же длины что и $newItems, в котором каждому
     * исходному item ставится в соответствие либо отметка `null`
     * (truly new, item идёт в обычный persist через filterNewItems),
     * либо clarification-запись (для записи в Request->pending_clarifications).
     *
     * Fail-soft: если LLM упал или вернул мусор — все items считаются
     * truly new (поведение как до этого коммита).
     *
     * @param array<int, array{name: string, brand: ?string, article: ?string, qty: float, unit: string, note: ?string}> $newItems
     * @param Collection<int, RequestItem> $existingItems
     * @param int|null $sourceEmailMessageId — id reply'я, для записи в clarification (источник предложения).
     * @param string|null $replyContextSnippet — короткий кусок тела reply'я, чтобы LLM мог увидеть фразы вроде «выставите счёт».
     * @return array{
     *   new_indexes: list<int>,
     *   clarifications: list<array{
     *     id: string,
     *     source_email_message_id: ?int,
     *     target_position: int,
     *     additional_article: ?string,
     *     additional_brand: ?string,
     *     confidence: 'high'|'low',
     *     reasoning: string,
     *     created_at: string
     *   }>
     * }
     *
     * Поле `confidence`: high → RequestItemPersister применяет автоматически
     * (без ручного review), low → идёт в pending_clarifications. Невалидное
     * / пустое значение → 'low' (безопасная сторона).
     */
    public function decideClarifications(
        array $newItems,
        Collection $existingItems,
        ?int $sourceEmailMessageId = null,
        ?string $replyContextSnippet = null,
        ?array $requestContext = null,
    ): array {
        $defaultAllNew = [
            'new_indexes' => array_keys($newItems),
            'clarifications' => [],
            'not_items' => [],
            'new_low_indexes' => [],
            'similar_to' => [],
            'reasons' => [],
        ];

        // Глобальный killswitch для дебага.
        if (! config('services.openai.clarifications_enabled', true)) {
            return $defaultAllNew;
        }
        if (empty($newItems) || $existingItems->isEmpty()) {
            return $defaultAllNew;
        }

        // Соберём минимальный payload для LLM. Наш код позиции (карточка, строка нашего КП) — клиент часто отвечает
        // им («счёт на M04014 — 60 шт»), а в названии позиции его нет.
        $ourSkus = self::ourSkusByItem($existingItems);
        $existingPayload = $existingItems
            ->filter(fn ($e) => $e->is_active)
            ->values()
            ->map(fn ($e) => array_filter([
                'position' => (int) $e->position,
                'parsed_name' => (string) $e->parsed_name,
                'parsed_brand' => $e->parsed_brand,
                'parsed_article' => $e->parsed_article,
                'our_sku' => implode(', ', $ourSkus[(int) $e->id] ?? []) ?: null,
                'parsed_qty' => (string) $e->parsed_qty,
                'parsed_unit' => (string) $e->parsed_unit,
            ], fn ($v) => $v !== null))
            ->all();

        $newPayload = array_map(fn (array $i) => [
            'name' => $i['name'] ?? '',
            'brand' => $i['brand'] ?? null,
            'article' => $i['article'] ?? null,
            'qty' => (float) ($i['qty'] ?? 1),
            'unit' => $i['unit'] ?? 'шт.',
        ], $newItems);

        try {
            $result = $this->openai->chat(
                [
                    ['role' => 'system', 'content' => DecideClarificationsPrompt::systemMessage()],
                    ['role' => 'user', 'content' => DecideClarificationsPrompt::userMessage($existingPayload, $newPayload, $replyContextSnippet, $requestContext)],
                ],
                config('services.openai.clarification_model', 'gpt-4o-mini'),
                ['response_format' => ['type' => 'json_object'], 'temperature' => 0],
            );
        } catch (\Throwable $e) {
            Log::warning('decideClarifications: LLM call failed', [
                'error' => $e->getMessage(),
                'new_count' => count($newItems),
                'existing_count' => $existingItems->count(),
            ]);

            return $defaultAllNew;
        }

        $parsed = json_decode($result['content'] ?? '', true);
        $decisions = is_array($parsed) ? ($parsed['decisions'] ?? null) : null;
        if (! is_array($decisions)) {
            Log::warning('decideClarifications: malformed LLM response', [
                'content' => mb_substr((string) ($result['content'] ?? ''), 0, 500),
            ]);

            return $defaultAllNew;
        }

        $validPositions = array_map(fn ($e) => (int) $e->position, $existingItems->all());
        $newIndexes = array_keys($newItems);
        $consumedAsClar = [];
        $clarifications = [];
        $notItems = [];
        $newLow = [];
        $similar = [];
        $related = [];
        // Строка => позиция, которую она повторяет или уточняет (и пустые повторы): объединению заявок — куда перенести фото.
        $sameAs = [];
        // Фраза для менеджера (поле note модели): почему строка — не новая позиция или на что похожа.
        $reasons = [];
        // Ответ на наш вопрос: без явного «high» новая позиция — только предложением менеджеру (MZ2026-03621).
        $answersUs = ($requestContext['reply_type'] ?? null) === 'clarification_response';
        // Три и больше разных артикулов «уточняют» одну позицию — клиент перечисляет отдельные товары: 7 башмаков AR0…WRG150
        // с разными артикулами модель клеила в одну «Башмаки роликовые» (проба 30.11.2026, MZ2026-03350).
        $variants = [];
        foreach (collect($decisions)->filter(fn ($d) => is_array($d) && ($d['verdict'] ?? null) === 'clarification' && is_int($d['new_item_index'] ?? null))
            ->groupBy(fn ($d) => (string) ($d['target_position'] ?? '')) as $group) {
            $arts = $group->map(fn ($d) => mb_strtoupper(trim((string) ($newItems[$d['new_item_index']]['article'] ?? ''))))->filter()->unique();
            if ($arts->count() >= 3) {
                foreach ($group as $d) {
                    $variants[$d['new_item_index']] = true;
                }
            }
        }

        foreach ($decisions as $d) {
            if (! is_array($d)) {
                continue;
            }
            $idx = $d['new_item_index'] ?? null;
            $verdict = $d['verdict'] ?? null;
            if (! is_int($idx) || ! array_key_exists($idx, $newItems)) {
                continue;
            }
            if (is_string($d['note'] ?? null) && trim($d['note']) !== '') {
                $reasons[$idx] = mb_substr(trim($d['note']), 0, 200);
            }
            // Не товар — фраза ответа («нет пульта, поэтому и заказываем»). Не выбрасываем: на пробе 30.11.2026 так ушли бы
            // и настоящие («подскажите стоимость КВШ», «чтобы подсветку заказать») — предложением менеджеру с причиной.
            if ($verdict === 'not_item') {
                $newLow[$idx] = true;
                $notItems[] = [
                    'index' => $idx,
                    'name' => mb_substr((string) ($newItems[$idx]['name'] ?? ''), 0, 200),
                    'reasoning' => isset($d['reasoning']) && is_string($d['reasoning']) ? mb_substr($d['reasoning'], 0, 500) : '',
                ];

                continue;
            }
            if ($verdict !== 'clarification') {
                $confidence = $d['confidence'] ?? null;
                if ($confidence === 'low' || ($answersUs && $confidence !== 'high')) {
                    $newLow[$idx] = true;
                }

                continue;
            }
            $targetPos = $d['target_position'] ?? null;
            if (! is_int($targetPos) || ! in_array($targetPos, $validPositions, true)) {
                continue; // безопасно — пусть item уйдёт как new
            }
            $target = $existingItems->first(fn ($e) => (int) $e->position === $targetPos);
            // Другой вид изделия — не уточнение, даже в ответе на наш вопрос: плата и частотник «уточняли» тормозную
            // катушку, башмак — маслёнку (проба 30.11.2026). Безымянная строка («Запасная часть M21595») — не проверяем.
            if ($target !== null && (isset($variants[$idx]) || self::otherKindOf($newItems[$idx], $target))) {
                Log::info('decideClarifications: LLM clarification overruled — other kind of product or a list of variants', [
                    'new' => mb_substr((string) ($newItems[$idx]['name'] ?? ''), 0, 80), 'target_position' => $targetPos,
                ]);
                // Другой вид — предложением с подсказкой «возможно, к поз. N»: модель видит связь с позицией, а новой
                // позицией такие строки были повтором (приёмник и передатчик CEDES к «фотозавесе», лебёдка в сборе к
                // «лебёдке»; 8 из 8 на корпусе ответов 01.12.2026). Список вариантов — отдельные товары: новые.
                if ($answersUs || ! isset($variants[$idx])) {
                    $newLow[$idx] = true;
                }
                if (! isset($variants[$idx])) {
                    $related[$idx] = $targetPos;
                }

                continue;
            }
            if ($target !== null && ! self::canBeClarificationOf($newItems[$idx], $target)) {
                Log::info('decideClarifications: LLM clarification overruled — different product', [
                    'new' => mb_substr((string) ($newItems[$idx]['name'] ?? ''), 0, 80), 'target_position' => $targetPos,
                ]);
                // Модель видит ту же позицию, а артикул или количество другие: аналог из нашего КП, счёт на другое
                // количество — или правда другой товар. Не дубль в заявку, а предложение менеджеру с подсказкой
                // (корпус ответов 16–30.11.2026: 42 из 62 оставшихся повторов — такие).
                $newLow[$idx] = true;
                $similar[$idx] = $targetPos;

                continue;
            }

            // Безопасное приведение confidence: только явный 'high' открывает
            // авто-применение, любое другое значение (включая отсутствие поля,
            // опечатки, null) → 'low' и ручной review.
            $confidence = ($d['confidence'] ?? null) === 'high' ? 'high' : 'low';

            $consumedAsClar[$idx] = true;
            $sameAs[$idx] = $targetPos;
            $entry = [
                'id' => 'clr_' . substr(bin2hex(random_bytes(8)), 0, 12),
                'source_email_message_id' => $sourceEmailMessageId,
                'target_position' => $targetPos,
                'additional_article' => isset($newItems[$idx]['article']) && $newItems[$idx]['article'] !== ''
                    ? (string) $newItems[$idx]['article']
                    : null,
                'additional_brand' => isset($newItems[$idx]['brand']) && $newItems[$idx]['brand'] !== ''
                    ? (string) $newItems[$idx]['brand']
                    : null,
                // 2026-05-21: LLM может предложить более информативное имя
                // позиции (объединение текущего + контекста из reply).
                // Применяется через RequestItemPersister::applyClarificationToItems.
                'refined_name' => isset($d['refined_name']) && is_string($d['refined_name'])
                    && trim($d['refined_name']) !== ''
                    ? mb_substr(trim($d['refined_name']), 0, 200)
                    : null,
                'confidence' => $confidence,
                'reasoning' => isset($d['reasoning']) && is_string($d['reasoning'])
                    ? mb_substr($d['reasoning'], 0, 500)
                    : '',
                'created_at' => now()->toIso8601String(),
            ];
            // Повтор позиции без нового артикула, бренда и названия: новой позицией не станет (consumed), но и
            // менеджеру нечего применять — не храним (половина записей до 29.11.2026).
            if ($target !== null && \App\Services\Request\ClarificationEntry::isNoOp($entry, $target)) {
                continue;
            }
            $clarifications[] = $entry;
        }

        $remainingNew = array_values(array_filter($newIndexes, fn ($i) => ! isset($consumedAsClar[$i])));

        Log::info('decideClarifications: split', [
            'truly_new' => count($remainingNew),
            'clarifications' => count($clarifications),
            'not_items' => $notItems,
            'new_low' => count($newLow),
            'with_context' => $requestContext !== null,
            'usage' => $result['usage'] ?? null,
        ]);

        return [
            'new_indexes' => $remainingNew,
            'clarifications' => $clarifications,
            'not_items' => $notItems,
            'new_low_indexes' => array_values(array_filter($remainingNew, fn ($i) => isset($newLow[$i]))),
            'similar_to' => $similar,
            'related_to' => $related,
            'same_as' => $sameAs,
            'reasons' => $reasons,
        ];
    }

    private function isDuplicate(array $parsed, Collection $existingItems): bool
    {
        $parsedArticle = $this->normalizeArticle($parsed['article'] ?? null);
        $parsedName = mb_strtolower(trim($parsed['name'] ?? ''));

        foreach ($existingItems as $existing) {
            if (!$existing->is_active) {
                continue;
            }

            $existingArticle = $this->normalizeArticle($existing->parsed_article);

            // 0. Номер ТУ/ГОСТ вместо артикула (см. dedupeWithinList): по одному ТУ — и вилка,
            //    и розетка, а их названия похожи больше чем на 70%. Дубль — только то же название.
            if (self::isStandardDesignation((string) ($parsed['article'] ?? ''))
                || self::isStandardDesignation((string) $existing->parsed_article)) {
                $norm = fn (string $s) => preg_replace('/[\s.\-«»"]+/u', '', mb_strtolower($s));
                if ($parsedName !== '' && $norm($parsedName) === $norm((string) $existing->parsed_name)) {
                    return true;
                }

                continue;
            }

            // 1. Оба артикула заданы — решение строго по артикулу:
            //    равны → дубль; различаются → НЕ дубль (даже если имена похожи).
            //    Два пускателя "3RT2026-1BW40" и "3RT2025-1BW40" разные товары,
            //    хотя similar_text на именах даёт 95%.
            if (!empty($parsedArticle) && !empty($existingArticle)) {
                if ($parsedArticle === $existingArticle) {
                    return true;
                }
                continue;
            }

            // 2. Хотя бы у одной стороны нет артикула — сравниваем по имени.
            $existingName = mb_strtolower(trim($existing->parsed_name ?? ''));
            if (!empty($parsedName) && !empty($existingName)) {
                similar_text($parsedName, $existingName, $percent);
                if ($percent >= 70) {
                    return true;
                }
            }
        }

        return false;
    }

    private function normalizeArticle(?string $article): string
    {
        if (empty($article)) {
            return '';
        }

        return preg_replace('/[\s\-_.\/]/', '', mb_strtoupper(trim($article)));
    }

    // ── Text extraction (mirroring AttachmentController logic) ───────

    private function extractFromPdf(UploadedFile $file): string
    {
        $smalotError = null;

        // Attempt 1: smalot/pdfparser (fast, works for most PDFs)
        try {
            $parser = new PdfParser();
            $pdf = $parser->parseFile($file->getRealPath());
            $text = $this->cleanText($pdf->getText());

            if (mb_strlen($text) >= 10) {
                return $text;
            }

            $smalotError = 'extracted only ' . mb_strlen($text) . ' chars';
        } catch (\Throwable $e) {
            $smalotError = $e->getMessage();
        }

        Log::info('PdfParser failed, trying pdftotext fallback', [
            'file' => $file->getClientOriginalName(),
            'path' => $file->getRealPath(),
            'smalot_error' => $smalotError,
        ]);

        // Attempt 2: pdftotext (poppler-utils) — handles PDFs with missing catalog
        try {
            $text = $this->extractFromPdfViaPoppler($file);
            if (mb_strlen($text) >= 10) {
                return $text;
            }
        } catch (\Throwable $e) {
            Log::warning('pdftotext also failed, trying OCR fallback', [
                'file' => $file->getClientOriginalName(),
                'error' => $e->getMessage(),
            ]);
        }

        // Attempt 3: OCR via Tesseract (for scanned PDFs or PDFs with non-extractable text)
        return $this->extractFromPdfViaOcr($file);
    }

    private function extractFromPdfViaPoppler(UploadedFile $file): string
    {
        // Check if exec/shell_exec are available
        if (in_array('exec', array_map('trim', explode(',', ini_get('disable_functions'))))) {
            throw new \RuntimeException(
                'PDF не удалось прочитать (smalot/pdfparser failed). '
                . 'Функция exec() отключена в PHP — добавьте исключение в disable_functions для pdftotext'
            );
        }

        $pdftotext = '/usr/bin/pdftotext';
        if (!file_exists($pdftotext)) {
            $pdftotext = '/usr/local/bin/pdftotext';
        }

        if (!file_exists($pdftotext)) {
            throw new \RuntimeException(
                'PDF не удалось прочитать (формат не поддерживается). '
                . 'Установите poppler-utils: sudo apt install poppler-utils'
            );
        }

        $inputPath = $file->getRealPath();
        $tmpOutput = tempnam(sys_get_temp_dir(), 'pdf_') . '.txt';

        Log::info('pdftotext fallback', [
            'binary' => $pdftotext,
            'input' => $inputPath,
            'input_exists' => file_exists($inputPath),
            'input_size' => file_exists($inputPath) ? filesize($inputPath) : 0,
            'output' => $tmpOutput,
        ]);

        try {
            $cmd = sprintf(
                '%s -layout %s %s 2>&1',
                escapeshellarg($pdftotext),
                escapeshellarg($inputPath),
                escapeshellarg($tmpOutput),
            );

            $execOutput = [];
            $exitCode = -1;
            exec($cmd, $execOutput, $exitCode);

            if ($exitCode !== 0) {
                throw new \RuntimeException(
                    "pdftotext exit code {$exitCode}: " . implode("\n", $execOutput)
                );
            }

            if (!file_exists($tmpOutput)) {
                throw new \RuntimeException('pdftotext не создал выходной файл');
            }

            $text = $this->cleanText(file_get_contents($tmpOutput));
            $len = mb_strlen($text);

            Log::info('pdftotext result', ['chars' => $len, 'preview' => mb_substr($text, 0, 200)]);

            if ($len < 10) {
                throw new \RuntimeException(
                    "pdftotext извлёк только {$len} символов. PDF может быть отсканированным (требуется OCR)"
                );
            }

            return $text;
        } finally {
            @unlink($tmpOutput);
        }
    }

    /**
     * OCR fallback: convert PDF pages to images via Ghostscript, then OCR via Tesseract.
     *
     * Requires: sudo apt install ghostscript tesseract-ocr tesseract-ocr-rus
     */
    private function extractFromPdfViaOcr(UploadedFile $file): string
    {
        $gs = $this->findBinary('gs', ['/usr/bin/gs', '/usr/local/bin/gs']);
        $tesseract = $this->findBinary('tesseract', ['/usr/bin/tesseract', '/usr/local/bin/tesseract']);

        if (!$gs || !$tesseract) {
            $missing = [];
            if (!$gs) $missing[] = 'ghostscript';
            if (!$tesseract) $missing[] = 'tesseract-ocr tesseract-ocr-rus';
            throw new \RuntimeException(
                'PDF не содержит извлекаемого текста (нужен OCR). '
                . 'Установите: sudo apt install ' . implode(' ', $missing)
            );
        }

        $inputPath = $file->getRealPath();
        $tmpDir = sys_get_temp_dir() . '/pdf_ocr_' . uniqid();
        @mkdir($tmpDir, 0755, true);

        Log::info('OCR fallback started', [
            'file' => $file->getClientOriginalName(),
            'gs' => $gs,
            'tesseract' => $tesseract,
            'tmpDir' => $tmpDir,
        ]);

        try {
            // Step 1: Convert PDF pages to PNG images via Ghostscript
            $gsCmd = sprintf(
                '%s -dNOPAUSE -dBATCH -sDEVICE=png16m -r300 -dTextAlphaBits=4 -dGraphicsAlphaBits=4 -sOutputFile=%s %s 2>&1',
                escapeshellarg($gs),
                escapeshellarg($tmpDir . '/page_%03d.png'),
                escapeshellarg($inputPath),
            );

            $gsOutput = [];
            exec($gsCmd, $gsOutput, $gsExit);

            if ($gsExit !== 0) {
                throw new \RuntimeException('Ghostscript failed (exit ' . $gsExit . '): ' . implode("\n", array_slice($gsOutput, -5)));
            }

            $pageImages = glob($tmpDir . '/page_*.png');
            if (empty($pageImages)) {
                throw new \RuntimeException('Ghostscript не создал изображения страниц');
            }

            sort($pageImages);
            Log::info('GS converted pages', ['count' => count($pageImages)]);

            // Step 2: OCR each page with Tesseract (Russian + English)
            $allText = '';
            foreach ($pageImages as $pageImage) {
                $ocrOutput = $pageImage . '_ocr';
                $ocrCmd = sprintf(
                    '%s %s %s -l rus+eng 2>&1',
                    escapeshellarg($tesseract),
                    escapeshellarg($pageImage),
                    escapeshellarg($ocrOutput),
                );

                $tesOutput = [];
                exec($ocrCmd, $tesOutput, $tesExit);

                $ocrFile = $ocrOutput . '.txt';
                if (file_exists($ocrFile)) {
                    $allText .= file_get_contents($ocrFile) . "\n";
                    @unlink($ocrFile);
                }
                @unlink($pageImage);
            }

            $text = $this->cleanText($allText);
            $len = mb_strlen($text);

            Log::info('OCR result', ['chars' => $len, 'preview' => mb_substr($text, 0, 300)]);

            if ($len < 10) {
                throw new \RuntimeException(
                    "OCR извлёк только {$len} символов. Возможно PDF пуст или нечитаем"
                );
            }

            return $text;
        } finally {
            // Cleanup temp directory
            array_map('unlink', glob($tmpDir . '/*') ?: []);
            @rmdir($tmpDir);
        }
    }

    private function findBinary(string $name, array $commonPaths): ?string
    {
        // 1. Пробуем через shell (command -v) — работает даже если open_basedir
        // блокирует прямой file_exists к /usr/bin/*.
        if (!in_array('exec', array_map('trim', explode(',', ini_get('disable_functions'))))) {
            $resolved = [];
            $code = -1;
            @exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null', $resolved, $code);
            if ($code === 0 && !empty($resolved[0])) {
                return trim($resolved[0]);
            }
            // Fallback: which
            $resolved = [];
            @exec('which ' . escapeshellarg($name) . ' 2>/dev/null', $resolved, $code);
            if ($code === 0 && !empty($resolved[0])) {
                return trim($resolved[0]);
            }
        }

        // 2. Прямой file_exists по типичным путям — если shell недоступен
        // и open_basedir разрешает чтение.
        foreach ($commonPaths as $path) {
            if (@file_exists($path)) {
                return $path;
            }
        }

        // 3. Последний шанс: вернуть просто имя, пусть shell сам найдёт в PATH.
        // Если бинарника нет — exec вернёт non-zero и поймается ниже.
        return $name;
    }

    private function extractFromDocx(UploadedFile $file): string
    {
        // Primary: abiword → PDF → pdftotext -layout. Рендерит docx визуально
        // (включая текстбоксы/фреймы), выравнивание колонок в PDF сохраняется
        // pdftotext -layout в плоском тексте — GPT видит qty рядом с описанием.
        // На сервере: sudo apt install abiword poppler-utils
        try {
            $text = $this->abiwordDocxToLayoutText($file);
            if ($text !== null && mb_strlen(trim($text)) >= 20) {
                Log::info('DOCX extracted via abiword→PDF→pdftotext', [
                    'file' => $file->getClientOriginalName(),
                    'chars' => mb_strlen($text),
                    'preview' => mb_substr($text, 0, 1500),
                ]);
                return $text;
            }
            Log::info('DOCX abiword path empty, falling back to pandoc', [
                'file' => $file->getClientOriginalName(),
                'chars' => $text !== null ? mb_strlen(trim($text)) : 'null',
            ]);
        } catch (\Throwable $e) {
            Log::info('DOCX abiword failed, falling back to pandoc', [
                'file' => $file->getClientOriginalName(),
                'error' => $e->getMessage(),
            ]);
        }

        // Fallback 1: pandoc (без Java, читает простые docx-таблицы).
        try {
            $text = $this->pandocDocxToText($file);
            if ($text !== null && mb_strlen(trim($text)) >= 20) {
                Log::info('DOCX extracted via pandoc', [
                    'file' => $file->getClientOriginalName(),
                    'chars' => mb_strlen($text),
                    'preview' => mb_substr($text, 0, 1500),
                ]);
                return $text;
            }
            Log::info('DOCX: pandoc unavailable or empty, falling back to PhpWord', [
                'file' => $file->getClientOriginalName(),
                'chars' => $text !== null ? mb_strlen(trim($text)) : 'null',
            ]);
        } catch (\Throwable $e) {
            Log::info('DOCX pandoc failed, falling back to PhpWord', [
                'file' => $file->getClientOriginalName(),
                'error' => $e->getMessage(),
            ]);
        }

        // Fallback: PhpWord (работает для простых docx с настоящими таблицами, но
        // ломается на документах с текстбоксами — количества оказываются вне контекста).
        $phpWord = WordIOFactory::load($file->getRealPath());
        $text = '';

        foreach ($phpWord->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                $text .= $this->extractWordElementText($element) . "\n";
            }
        }

        $text = $this->cleanText($text);
        Log::info('DOCX extracted via PhpWord fallback', [
            'file' => $file->getClientOriginalName(),
            'chars' => mb_strlen($text),
            'preview' => mb_substr($text, 0, 1500),
        ]);
        return $text;
    }

    /**
     * Извлечь текст из legacy .doc (OLE Compound Document V2 = MS Word ≤ 2003).
     *
     * Pipeline:
     *   1. `antiword -w 200` — основной путь. Хорошо справляется с табличными
     *      перечнями позиций (форма «Запрос КП» от клиник, тендеров).
     *   2. `catdoc` — fallback на странных кодировках / поврежденных file table.
     *   3. RuntimeException — пусть инвокер пометит attachment не-парсимым.
     *
     * abiword тоже умеет .doc → .docx → text, но antiword выдаёт чище
     * (специализирован под .doc), плюс быстрее. PhpWord не поддерживает
     * binary .doc — только .docx (zip XML).
     */
    private function extractFromDoc(UploadedFile $file): string
    {
        try {
            $text = $this->antiwordDocToText($file);
            if ($text !== null && mb_strlen(trim($text)) >= 20) {
                Log::info('DOC extracted via antiword', [
                    'file' => $file->getClientOriginalName(),
                    'chars' => mb_strlen($text),
                    'preview' => mb_substr($text, 0, 1500),
                ]);
                return $text;
            }
            Log::info('DOC antiword empty, falling back to catdoc', [
                'file' => $file->getClientOriginalName(),
                'chars' => $text !== null ? mb_strlen(trim($text)) : 'null',
            ]);
        } catch (\Throwable $e) {
            Log::info('DOC antiword failed, falling back to catdoc', [
                'file' => $file->getClientOriginalName(),
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $text = $this->catdocDocToText($file);
            if ($text !== null && mb_strlen(trim($text)) >= 20) {
                Log::info('DOC extracted via catdoc fallback', [
                    'file' => $file->getClientOriginalName(),
                    'chars' => mb_strlen($text),
                    'preview' => mb_substr($text, 0, 1500),
                ]);
                return $text;
            }
        } catch (\Throwable $e) {
            Log::info('DOC catdoc failed', [
                'file' => $file->getClientOriginalName(),
                'error' => $e->getMessage(),
            ]);
        }

        throw new \RuntimeException('Не удалось извлечь текст из .doc файла (antiword + catdoc)');
    }

    /**
     * antiword: legacy .doc → plain UTF-8 text. `-w 200` — широкие колонки,
     * чтобы табличные строки не переносились (qty остаётся в одной строке
     * с описанием для GPT-парсинга).
     */
    private function antiwordDocToText(UploadedFile $file): ?string
    {
        if (!function_exists('exec')
            || in_array('exec', array_map('trim', explode(',', ini_get('disable_functions'))))) {
            return null;
        }

        $antiword = $this->findBinary('antiword', ['/usr/bin/antiword', '/usr/local/bin/antiword']);
        if (!$antiword) {
            return null;
        }

        // ANTIWORDHOME иногда требуется для маппингов; на Ubuntu обычно
        // подхватывает дефолтный /usr/share/antiword автоматически.
        $cmd = sprintf(
            '%s -t -w 200 %s 2>&1',
            escapeshellcmd($antiword),
            escapeshellarg($file->getRealPath()),
        );
        $out = [];
        $exit = -1;
        exec($cmd, $out, $exit);

        if ($exit !== 0) {
            Log::info('antiwordDocToText: non-zero exit', [
                'exit' => $exit,
                'stdout_tail' => implode("\n", array_slice($out, -5)),
            ]);
            return null;
        }

        return $this->cleanText(implode("\n", $out));
    }

    /**
     * catdoc: альтернативный extractor для legacy .doc. Используется если
     * antiword не справился (поврежденный file allocation table и т.п.).
     */
    private function catdocDocToText(UploadedFile $file): ?string
    {
        if (!function_exists('exec')
            || in_array('exec', array_map('trim', explode(',', ini_get('disable_functions'))))) {
            return null;
        }

        $catdoc = $this->findBinary('catdoc', ['/usr/bin/catdoc', '/usr/local/bin/catdoc']);
        if (!$catdoc) {
            return null;
        }

        // -d utf-8 — целевая кодировка вывода (catdoc auto-detects source).
        // -w — не переносить длинные строки (qty в одной строке с описанием).
        $cmd = sprintf(
            '%s -d utf-8 -w %s 2>&1',
            escapeshellcmd($catdoc),
            escapeshellarg($file->getRealPath()),
        );
        $out = [];
        $exit = -1;
        exec($cmd, $out, $exit);

        if ($exit !== 0) {
            Log::info('catdocDocToText: non-zero exit', [
                'exit' => $exit,
                'stdout_tail' => implode("\n", array_slice($out, -5)),
            ]);
            return null;
        }

        return $this->cleanText(implode("\n", $out));
    }

    /**
     * Abiword рендерит docx в PDF с сохранением визуальной вёрстки,
     * затем pdftotext -layout возвращает plain text с колоночным выравниванием.
     * Это решает главную боль фреймовых docx — qty оказывается рядом с описанием.
     */
    private function abiwordDocxToLayoutText(UploadedFile $file): ?string
    {
        if (!function_exists('exec')
            || in_array('exec', array_map('trim', explode(',', ini_get('disable_functions'))))) {
            return null;
        }

        $abiword = $this->findBinary('abiword', ['/usr/bin/abiword', '/usr/local/bin/abiword']);
        if (!$abiword) {
            return null;
        }

        // Проверка что abiword реально работает.
        $verify = [];
        $vCode = -1;
        @exec(escapeshellcmd($abiword) . ' --version 2>&1', $verify, $vCode);
        if ($vCode !== 0) {
            return null;
        }

        $tmpDir = sys_get_temp_dir() . '/docx_abi_' . uniqid();
        if (!@mkdir($tmpDir, 0755, true)) {
            return null;
        }

        // abiword пишет профиль в $HOME — указываем отдельную временную папку.
        $pdfPath = $tmpDir . '/out.pdf';
        $cmd = sprintf(
            'HOME=%s %s --to=pdf --to-name=%s %s 2>&1',
            escapeshellarg($tmpDir),
            escapeshellarg($abiword),
            escapeshellarg($pdfPath),
            escapeshellarg($file->getRealPath()),
        );
        $out = [];
        $exit = -1;
        exec($cmd, $out, $exit);

        $cleanup = function () use ($tmpDir) {
            foreach (@glob($tmpDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        };

        if ($exit !== 0 || !file_exists($pdfPath) || filesize($pdfPath) < 100) {
            Log::info('abiwordDocxToLayoutText: conversion failed', [
                'exit' => $exit,
                'stdout_tail' => implode("\n", array_slice($out, -5)),
                'pdf_exists' => file_exists($pdfPath),
                'pdf_size' => file_exists($pdfPath) ? filesize($pdfPath) : 0,
            ]);
            $cleanup();
            return null;
        }

        try {
            // pdftotext -layout напрямую (без cleanText — он схлопывает
            // множественные пробелы, разрушая колоночное выравнивание, ради которого
            // мы и используем этот путь).
            $pdftotext = '/usr/bin/pdftotext';
            if (!file_exists($pdftotext)) {
                $pdftotext = '/usr/local/bin/pdftotext';
            }
            if (!file_exists($pdftotext)) {
                return null;
            }
            $tmpTxt = tempnam(sys_get_temp_dir(), 'pdf_') . '.txt';
            try {
                $pCmd = sprintf(
                    '%s -layout %s %s 2>&1',
                    escapeshellarg($pdftotext),
                    escapeshellarg($pdfPath),
                    escapeshellarg($tmpTxt),
                );
                $pOut = [];
                $pExit = -1;
                exec($pCmd, $pOut, $pExit);
                if ($pExit !== 0 || !file_exists($tmpTxt)) {
                    return null;
                }
                $text = (string) file_get_contents($tmpTxt);
            } finally {
                @unlink($tmpTxt);
            }

            if (mb_strlen(trim($text)) < 20) {
                return null;
            }
            $text = str_replace(["\r\n", "\r"], "\n", $text);
            $text = preg_replace('/\n{4,}/', "\n\n\n", $text);
            return trim($text);
        } finally {
            $cleanup();
        }
    }

    /**
     * Извлечь текст из docx через pandoc. Возвращает plain text с сохранённой
     * структурой таблиц (включая text-box фреймы). null если pandoc недоступен.
     */
    private function pandocDocxToText(UploadedFile $file): ?string
    {
        if (!function_exists('exec')
            || in_array('exec', array_map('trim', explode(',', ini_get('disable_functions'))))) {
            return null;
        }

        $pandoc = $this->findBinary('pandoc', ['/usr/bin/pandoc', '/usr/local/bin/pandoc']);
        if (!$pandoc) {
            return null;
        }

        // Проверка что бинарник реально исполняется (findBinary мог вернуть просто имя).
        $verify = [];
        $code = -1;
        @exec(escapeshellcmd($pandoc) . ' --version 2>&1', $verify, $code);
        if ($code !== 0) {
            return null;
        }

        $cmd = sprintf(
            '%s -f docx -t plain --wrap=none %s 2>&1',
            escapeshellarg($pandoc),
            escapeshellarg($file->getRealPath()),
        );

        $output = [];
        $exit = -1;
        exec($cmd, $output, $exit);

        if ($exit !== 0) {
            throw new \RuntimeException("pandoc exit {$exit}: " . implode("\n", array_slice($output, -3)));
        }

        // НЕ применяем cleanText — он схлопывает множественные пробелы в один,
        // а pandoc's plain-layout использует их для колоночного выравнивания.
        // Без выравнивания GPT теряет привязку qty к строке позиции.
        $text = implode("\n", $output);
        // Минимальная очистка: нормализуем переводы строк и схлопываем пустые блоки.
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/\n{4,}/', "\n\n\n", $text);
        return trim($text);
    }

    /**
     * (устарело — оставлено для совместимости, не используется).
     * Конвертировать docx в pdf через LibreOffice.
     */
    private function convertDocxToPdf(UploadedFile $file): ?string
    {
        $disableFunctions = ini_get('disable_functions');
        $execDisabled = in_array('exec', array_map('trim', explode(',', $disableFunctions)));
        $tmpDirBase = sys_get_temp_dir();

        Log::info('convertDocxToPdf: start', [
            'disable_functions' => $disableFunctions,
            'exec_disabled_flag' => $execDisabled,
            'exec_function_exists' => function_exists('exec'),
            'open_basedir' => ini_get('open_basedir'),
            'sys_get_temp_dir' => $tmpDirBase,
            'whoami' => function_exists('exec') ? trim(@shell_exec('whoami 2>/dev/null') ?? 'n/a') : 'exec-off',
        ]);

        if ($execDisabled || !function_exists('exec')) {
            Log::info('convertDocxToPdf: bail — exec disabled');
            return null;
        }

        $libreoffice = $this->findBinary('libreoffice', [
            '/usr/bin/libreoffice',
            '/usr/bin/soffice',
            '/usr/local/bin/libreoffice',
            '/usr/local/bin/soffice',
        ]);
        Log::info('convertDocxToPdf: findBinary', ['libreoffice' => $libreoffice]);

        if (!$libreoffice) {
            Log::info('convertDocxToPdf: bail — !libreoffice');
            return null;
        }

        $tmpDir = $tmpDirBase . '/docx_pdf_' . uniqid();
        $mkdirOk = @mkdir($tmpDir, 0755, true);
        Log::info('convertDocxToPdf: tmpDir', ['tmpDir' => $tmpDir, 'mkdir_ok' => $mkdirOk, 'is_dir' => is_dir($tmpDir)]);
        if (!$mkdirOk) {
            Log::info('convertDocxToPdf: bail — mkdir failed');
            return null;
        }

        // Отдельный UserInstallation — под www-data нет доступа к $HOME,
        // LibreOffice иначе падает с exit 77 на попытке создать профиль в ~/.config.
        $profileDir = $tmpDir . '/lo_profile';
        @mkdir($profileDir, 0755, true);
        $userInstall = 'file://' . str_replace('\\', '/', $profileDir);

        // HOME=$tmpDir тоже не помешает — некоторые версии LO игнорируют -env и пишут в $HOME.
        $cmd = sprintf(
            'HOME=%s %s -env:UserInstallation=%s --headless --convert-to pdf --outdir %s %s 2>&1',
            escapeshellarg($tmpDir),
            escapeshellarg($libreoffice),
            escapeshellarg($userInstall),
            escapeshellarg($tmpDir),
            escapeshellarg($file->getRealPath()),
        );

        $output = [];
        $exit = -1;
        exec($cmd, $output, $exit);

        Log::info('convertDocxToPdf: libreoffice finished', [
            'exit' => $exit,
            'stdout_tail' => implode("\n", array_slice($output, -8)),
            'tmpDir_contents' => @glob($tmpDir . '/*') ?: [],
        ]);

        $cleanup = function () use ($tmpDir, $profileDir) {
            // Профиль LO удалим рекурсивно, чтобы /tmp не засорять.
            if (is_dir($profileDir)) {
                $it = new \RecursiveDirectoryIterator($profileDir, \FilesystemIterator::SKIP_DOTS);
                foreach (new \RecursiveIteratorIterator($it, \RecursiveIteratorIterator::CHILD_FIRST) as $p) {
                    $p->isDir() ? @rmdir($p->getPathname()) : @unlink($p->getPathname());
                }
                @rmdir($profileDir);
            }
        };

        if ($exit !== 0) {
            $cleanup();
            @rmdir($tmpDir);
            throw new \RuntimeException("libreoffice exit {$exit}: " . implode("\n", array_slice($output, -3)));
        }

        $pdfs = glob($tmpDir . '/*.pdf');
        if (empty($pdfs)) {
            $cleanup();
            @rmdir($tmpDir);
            return null;
        }

        $cleanup();
        return $pdfs[0];
    }

    /**
     * Вариант pdftotext -layout, принимающий путь. Extract-метод для
     * UploadedFile выше оставлен как есть, тут дубляж минимальный — только для
     * цепочки docx→pdf, чтобы не оборачивать PDF обратно в UploadedFile.
     */
    private function pdftotextLayout(string $pdfPath): string
    {
        $pdftotext = '/usr/bin/pdftotext';
        if (!file_exists($pdftotext)) {
            $pdftotext = '/usr/local/bin/pdftotext';
        }
        if (!file_exists($pdftotext)) {
            return '';
        }

        $tmpOutput = tempnam(sys_get_temp_dir(), 'pdf_') . '.txt';
        try {
            $cmd = sprintf(
                '%s -layout %s %s 2>&1',
                escapeshellarg($pdftotext),
                escapeshellarg($pdfPath),
                escapeshellarg($tmpOutput),
            );
            exec($cmd, $execOutput, $exitCode);
            if ($exitCode !== 0 || !file_exists($tmpOutput)) {
                return '';
            }
            return $this->cleanText(file_get_contents($tmpOutput));
        } finally {
            @unlink($tmpOutput);
        }
    }

    private function extractWordElementText($element): string
    {
        if (method_exists($element, 'getRows')) {
            $rows = [];
            foreach ($element->getRows() as $row) {
                $rowText = $this->extractWordElementText($row);
                if (trim($rowText) !== '') {
                    $rows[] = $rowText;
                }
            }
            return implode("\n", $rows);
        }

        if (method_exists($element, 'getCells')) {
            $cells = [];
            foreach ($element->getCells() as $cell) {
                $cellText = $this->extractWordElementText($cell);
                if (trim($cellText) !== '') {
                    $cells[] = $cellText;
                }
            }
            return implode(' | ', $cells);
        }

        if (method_exists($element, 'getElements')) {
            $parts = [];
            foreach ($element->getElements() as $child) {
                $childText = $this->extractWordElementText($child);
                if (trim($childText) !== '') {
                    $parts[] = $childText;
                }
            }
            return implode(' ', $parts);
        }

        if (method_exists($element, 'getText')) {
            return $element->getText() ?? '';
        }

        return '';
    }

    private function extractFromExcel(UploadedFile $file): string
    {
        $spreadsheet = SpreadsheetIOFactory::load($file->getRealPath());
        $text = '';

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $highestRow = $sheet->getHighestRow();
            // По номеру колонки: сравнение строк 'B' <= 'AA' ложно — таблицы шире Z обрывались на A.
            $highestColumnIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestColumn());

            for ($row = 1; $row <= $highestRow; $row++) {
                $rowData = [];
                for ($col = 1; $col <= $highestColumnIndex; $col++) {
                    $cellValue = $sheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col) . $row)->getValue();
                    if ($cellValue instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
                        $cellValue = $cellValue->getPlainText();
                    }
                    if ($cellValue !== null && $cellValue !== '') {
                        // Перенос внутри ячейки (характеристики построчно) рвал строку таблицы
                        // на несколько — количество уезжало к соседней позиции. Одна строка = одна позиция.
                        $rowData[] = trim(preg_replace('/\s*\R\s*/u', '; ', (string) $cellValue) ?? (string) $cellValue);
                    }
                }
                if (!empty($rowData)) {
                    $text .= implode(' | ', $rowData) . "\n";
                }
            }
        }

        return $this->cleanText($text);
    }

    private function cleanText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = str_replace("\t", ' ', $text);
        $text = preg_replace('/[^\S\n]+/', ' ', $text);
        $text = preg_replace('/ *\n */', "\n", $text);
        $text = preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }
}
