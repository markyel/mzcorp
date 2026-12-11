<?php

namespace App\Services\QuoteParts;

use App\Models\CatalogItem;
use App\Models\QuotePartsRfq;
use App\Models\Request as RequestModel;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Запрос поставщикам через QuoteParts — второй канал рядом со старой рассылкой.
 *
 * Позиции — только с M-артикулом (каталог): перед запросом они добавляются в пул и сразу
 * передаются. Поставщики — любые из справочника: не принявшие приглашение получают запрос
 * в режиме переписки. Письмо поставщику QuoteParts отправляет сам (EN + ZH, с ящика MyZip на платформе); ответы — формой или
 * письмом — возвращаются сюда снимком (refresh) и показываются в заявке.
 */
class QuotePartsRfqService
{
    /** @var list<string> файлы последнего запроса, не ушедшие поставщику (не прочитались или сверх лимита) */
    private array $skippedFiles = [];

    /** Хвост сообщения автору о файлах, не ушедших с запросом; всё ушло — пусто. */
    public static function skippedNote(QuotePartsRfq $rfq): string
    {
        if ($rfq->skippedFiles === []) {
            return '';
        }

        return ' ⚠ Не ушли файлы (не прочитались или не влезли в '.round((int) config('services.quoteparts.attachments_max_bytes', 15 * 1024 * 1024) / 1048576).' МБ на запрос): '
            .implode(', ', array_slice($rfq->skippedFiles, 0, 10)).' — дошлите их ответом поставщику.';
    }

    public function __construct(
        private readonly QuotePartsClient $client,
        private readonly QuotePartsPoolService $pool,
        private readonly QuotePartsSupplierService $suppliers,
        private readonly QuotePartsDraftService $drafts,
    ) {}

    /**
     * @param  array<int, float|null>  $quantities  catalog_item_id => количество; null — без количества,
     *                                               нужна актуальная цена за штуку (актуализация цен)
     * @param  list<int>  $supplierIds
     * @param  array<int, float>  $draftQuantities  request_item_id => количество: новые товары без
     *                                               M-артикула уходят предварительными позициями
     * @param  array<int, array{path:string, name:string, mime:string, size?:int, disk?:string}>  $files  вложения запроса
     *                                                                                                 (фото позиций, файлы) — в письмо и в кабинет поставщика
     * @param  array<string, string>  $notes  примечание к позиции для поставщика («c:{catalog_item_id}» или
     *                                        «d:{request_item_id}»): длина, количество текстом — в письме и форме
     * @param  array<int, array{lang:string, subject:string, html:string, plain:string}>  $letters  внесистемные поставщики
     *         (supplier_id => письмо по старому алгоритму, SupplierDispatchService/SupplierProcurementDispatchService::composeLetter):
     *         QuoteParts шлёт его как есть с ящика внесистемных (orders@) от имени автора, с его подписью, без формы
     *         и кабинета; ответы поставщиков — копией автору (решение 2026-10-21)
     * @param  bool  $automatic  автоматический перезапрос (мониторинг цен): ящик поставщика выбирает QuoteParts по его
     *                           режиму (главный / по очереди); иначе запрос уходит только на отмеченные адреса
     */
    /**
     * @param  list<int>|null  $explicitSupplierIds  адреса, отмеченные человеком: только их ящики получают
     *                                               запрос; остальным поставщикам получателя выбирает
     *                                               QuoteParts (тема «Расценка»). null — все отмеченные адреса.
     * @param  array{ru?: array<int, string>, en?: array<int, string>}  $draftNames  название предварительных позиций
     *                                               в редакции менеджера (request_item_id => текст), QuotePartsDraftService::ensureDrafts
     * @param  array<string, array{n?: int, name?: ?string, name_ru?: ?string, part_number?: ?string, brand?: ?string}>  $asked
     *         позиция, как её спросили у поставщика («c:{catalog_item_id}» / «d:{request_item_id}»): формулировка, артикул,
     *         бренд и номер в нашем письме. Ответ поставщика QuoteParts сверяет с этим, а не с карточкой каталога
     *         (12.11.2026, MZ2026-00125); порядок ключей — порядок позиций в запросе, как в письме.
     */
    public function send(?RequestModel $request, array $quantities, array $supplierIds, ?string $replyBy, ?string $message, User $by, array $draftQuantities = [], bool $routed = false, array $files = [], array $notes = [], array $letters = [], bool $automatic = false, ?array $explicitSupplierIds = null, array $draftNames = [], array $asked = []): QuotePartsRfq
    {
        // routed — поставщики, принявшие приглашение, из обычной рассылки (QuotePartsRouting): у любого сотрудника.
        if ($routed ? ! QuotePartsRouting::enabled() : ! QuotePartsPilot::enabledFor($by)) {
            throw new RuntimeException('QuoteParts выключен или вы не участник пилота.');
        }

        $catalog = CatalogItem::query()->whereIn('id', array_keys($quantities))->get(['id', 'sku'])->keyBy('id');
        // Любой поставщик из справочника (решение 15.10): кто ещё не в QuoteParts — заводится
        // в режиме переписки, без письма-приглашения. Поставщик в QuoteParts — организация:
        // несколько её адресов дают одного получателя; письмо — на отмеченные адреса (addresses).
        $rows = Supplier::query()->with('organization:id,name,qp_key')->whereIn('id', $supplierIds)->whereNotNull('email')->get();
        if (($catalog->isEmpty() && $draftQuantities === []) || $rows->isEmpty()) {
            throw new RuntimeException('Нужны позиции и хотя бы один поставщик с адресом.');
        }
        foreach ($rows as $row) {
            $this->suppliers->ensureRegistered($row);
        }
        $suppliers = $rows->map->quotepartsKey()->unique()->values();

        $items = [];
        if ($catalog->isNotEmpty()) {
            $statuses = $this->pool->ensureInPool($catalog->keys()->all(), $by);
            $notReady = $catalog->filter(fn ($c) => ($statuses[$c->id] ?? null) !== 'active');
            if ($notReady->isNotEmpty()) {
                throw new RuntimeException('Позиции не в работе в QuoteParts (на паузе или не переданы): '.$notReady->pluck('sku')->implode(', ').'.');
            }
            foreach ($catalog as $c) {
                $items['c:'.$c->id] = ['code' => $c->sku, 'quantity' => $quantities[$c->id] !== null ? max(0.001, (float) $quantities[$c->id]) : null, 'note' => self::note($notes['c:'.$c->id] ?? null)];
            }
        }
        if ($draftQuantities !== []) {
            foreach ($this->drafts->ensureDrafts(array_keys($draftQuantities), $draftNames) as $requestItemId => $code) {
                $items['d:'.$requestItemId] = ['code' => $code, 'quantity' => max(0.001, (float) $draftQuantities[$requestItemId]), 'note' => self::note($notes['d:'.$requestItemId] ?? null)];
            }
        }
        $items = array_values(self::askedOrder($items, $asked));

        $payload = [
            'items' => $items,
            'suppliers' => $suppliers->all(),
            // Один запрос — один ящик (решение 26.10.2026): отмеченный менеджером адрес, напоминания — туда же.
            // Автоматический перезапрос адресов не передаёт — ящик выбирает режим поставщика в QuoteParts.
            // С 06.11.2026 по умолчанию получателя выбирает QuoteParts: адреса — только отмеченные вручную.
            'addresses' => $automatic ? null : (self::addresses($explicitSupplierIds === null ? $rows : $rows->whereIn('id', $explicitSupplierIds)) ?: null),
            'reply_by' => $replyBy,
            'message' => $message ?: null,
            'external_ref' => $request?->internal_code,
            // В теме письма, как у прямого запроса из mzCorp: «[M-2026-19835] / [370918] [QP-…]» —
            // поставщик и менеджер находят переписку по номеру заявки и запроса 1С.
            'subject_refs' => self::subjectRefs($request?->internal_code, $request?->onec_number),
            // Дублирование переписки — настройка сотрудника (раздел QuoteParts → «Пилот»):
            // ответы поставщиков — копией автору, ответ на копию уходит поставщику.
            'mirror' => $by->quoteparts_mirror ? ['email' => $this->mirrorAddress($by), 'name' => $by->name] : null,
            'attachments' => $this->attachments($files),
            // Подпись письма-запроса (29.10.2026): письмо не обезличенное — имя автора, без телефонов
            // и личного ящика. Латиницей — name_en; без него QuoteParts запишет имя транслитом.
            'author' => ['name' => $by->name, 'name_en' => trim((string) $by->name_en) ?: null],
        ];
        if ($letters !== []) {
            // Внесистемные: письмо как по старому алгоритму, с подписью автора; копии ответов — автору всегда.
            $payload += [
                'channel' => 'offsystem',
                'from_name' => $by->name,
                'signature' => $this->signature($by, offsystem: true),
                // Та же подпись оформленной, как в письме-запросе: для напоминаний QuoteParts (18.11.2026).
                'signature_html' => $this->signatureHtml($by, offsystem: true),
                'letters' => $this->offsystemLetters($letters, $rows, $by),
            ];
            $payload['mirror'] = ['email' => $this->mirrorAddress($by), 'name' => $by->name];
        }
        $result = $this->client->createRfq($payload);

        return tap(QuotePartsRfq::create([
            'remote_id' => $result['id'],
            'tag' => $result['tag'] ?? null,
            'request_id' => $request?->id,
            'created_by_user_id' => $by->id,
            'reply_by' => $result['reply_by'] ?? $replyBy,
            'status' => 'open',
            'snapshot' => $result,
            'synced_at' => now(),
        ]), fn (QuotePartsRfq $rfq) => $rfq->skippedFiles = $this->skippedFiles);
    }

    /**
     * Отмеченные адреса по ключу поставщика в QuoteParts: два адреса одной организации — оба её получателя.
     *
     * @param  \Illuminate\Support\Collection<int, Supplier>  $rows
     * @return array<string, list<string>>
     */
    public static function addresses(\Illuminate\Support\Collection $rows): array
    {
        return $rows->filter(fn (Supplier $s) => trim((string) $s->email) !== '')
            ->groupBy(fn (Supplier $s) => $s->quotepartsKey())
            ->map(fn ($group) => $group->map(fn (Supplier $s) => mb_strtolower(trim((string) $s->email)))->unique()->values()->all())
            ->all();
    }

    /**
     * Вложения запроса для API: base64, в пределах лимита платформы (лишнее не отправляем, а пишем в лог).
     *
     * @param  array<int, array{path:string, name:string, mime:string, size?:int, disk?:string}>  $files
     * @return list<array{name:string, mime:string, content:string}>
     */
    private function attachments(array $files): array
    {
        $out = [];
        $total = 0;
        $this->skippedFiles = [];
        $limit = (int) config('services.quoteparts.attachments_max_bytes', 15 * 1024 * 1024);
        foreach ($files as $f) {
            $name = (string) ($f['name'] ?? 'file');
            try {
                $bytes = \Illuminate\Support\Facades\Storage::disk($f['disk'] ?? 'local')->get((string) $f['path']);
            } catch (Throwable) {
                $bytes = null;
            }
            if ($bytes === null || $bytes === '') {
                $this->skippedFiles[] = $name;

                continue;
            }
            $mime = (string) ($f['mime'] ?? 'application/octet-stream');
            // Фото с телефона (3–7 МБ) — ужатым до 2048 px JPEG: поставщику хватает, а в лимит запроса влезают все
            // (12.11.2026: сверх 15 МБ фото молча отбрасывались — MZ2026-00935).
            if (str_starts_with($mime, 'image/') && strlen($bytes) > \App\Services\AI\VisionImageDownscaler::MAX_BYTES
                && ($jpeg = \App\Services\AI\VisionImageDownscaler::jpeg($bytes)) !== null) {
                $bytes = $jpeg;
                $mime = 'image/jpeg';
                $name = preg_replace('/\.(png|webp|heic|heif|bmp|tiff?|jpe?g)$/i', '', $name).'.jpg';
            }
            if ($total + strlen($bytes) > $limit) {
                Log::warning('QuoteParts RFQ: attachment skipped over the size limit', ['file' => $name, 'size' => strlen($bytes)]);
                $this->skippedFiles[] = $name;

                continue;
            }
            $total += strlen($bytes);
            $out[] = ['name' => mb_substr($name, 0, 200), 'mime' => $mime, 'content' => base64_encode($bytes)];
        }

        return $out;
    }

    /**
     * Куда дублировать переписку: личный ящик автора (с него он и ответит), иначе адрес входа.
     */
    public function mirrorAddress(User $user): string
    {
        $personal = \App\Models\Mailbox::query()
            ->where('owner_user_id', $user->id)->where('type', \App\Enums\MailboxType::Personal->value)->where('is_active', true)
            ->orderBy('id')->value('email');

        return (string) ($personal ?: $user->email);
    }

    /**
     * Названия поставщиков для снимков запросов: external_id в QuoteParts — «org:{id}»
     * (организация) или «sup:{id}» (отдельный адрес).
     *
     * @param  iterable<QuotePartsRfq>  $rfqs
     * @return \Illuminate\Support\Collection<string, string>
     */
    /**
     * Запрос этому поставщику по этой заявке, ушедший через QuoteParts недавно (окно — то же, что у
     * писем: services.supplier_dispatch.duplicate_window_min) и покрывающий все эти позиции: повтор.
     * У писем такая проверка была, у QuoteParts — нет: MZ2026-00296 10.11.2026 ушёл Elevatorcommerce
     * дважды за 53 секунды (QP-DOPX7O, QP-UPSC42), поставщик дважды отказал.
     *
     * @param  list<string>  $codes  коды позиций в QuoteParts (M-артикул или код черновика)
     */
    public static function recentDuplicate(int $requestId, string $supplierKey, array $codes): ?QuotePartsRfq
    {
        $window = (int) config('services.supplier_dispatch.duplicate_window_min', 30);
        if ($window <= 0 || $codes === [] || $supplierKey === '') {
            return null;
        }
        $recent = QuotePartsRfq::query()->where('request_id', $requestId)
            ->where('created_at', '>=', now()->subMinutes($window))->latest('id')->get();
        foreach ($recent as $rfq) {
            if (self::coversSupplier((array) ($rfq->snapshot ?? []), $supplierKey, $codes)) {
                return $rfq;
            }
        }

        return null;
    }

    /**
     * Снимок запроса: у поставщика с этим ключом есть строки по всем этим позициям.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  list<string>  $codes
     */
    public static function coversSupplier(array $snapshot, string $supplierKey, array $codes): bool
    {
        foreach ((array) ($snapshot['suppliers'] ?? []) as $s) {
            if ((string) ($s['external_id'] ?? '') !== $supplierKey) {
                continue;
            }
            $asked = array_map('strval', array_filter(array_column((array) ($s['lines'] ?? []), 'code')));
            if (array_diff($codes, $asked) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Правка названия каталожной позиции для поставщика QuoteParts: карточку под один запрос
     * не переименовать, поэтому английская формулировка менеджера, если отличается от
     * каталожной, уходит примечанием. Кириллица — не для иностранных поставщиков, пропускаем.
     */
    public static function wordingNote(?string $edited, ?string $catalogNameEn): ?string
    {
        $edited = trim((string) $edited);
        if ($edited === '' || preg_match('/\p{Cyrillic}/u', $edited) === 1) {
            return null;
        }
        $norm = fn (string $s): string => mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($s)));

        return $norm($edited) === $norm((string) $catalogNameEn) ? null : 'Our wording: '.$edited;
    }

    /** Стандартные строки письма поставщику (вступление / заключение) — по ним видно, что менеджер дописал сам. */
    public const LETTER_INTRO_RU = 'Просим дать цену, наличие и срок поставки на следующие позиции:';

    public const LETTER_INTRO_EN = 'Please provide the price, availability and lead time for the following items:';

    public const LETTER_CLOSING_RU = 'Отвечайте, пожалуйста, на это письмо, сохраняя тему переписки.';

    public const LETTER_CLOSING_EN = 'Please reply to this email keeping the subject line unchanged.';

    /**
     * Сообщение запроса для поставщиков в кабинете QuoteParts: письма у них нет, и дописанное менеджером во
     * вступление или заключение письма («We need the price specifically for manufacturer BRUGG.», M05100,
     * 11.12.2026) до них не доходило. Комментарий + дописанные строки, английские (QuoteParts переводит сообщение
     * на язык поставщика), если по-английски ничего не дописано — русские.
     *
     * @param  array<string, mixed>  $edits  intro_ru / intro_en / closing_ru / closing_en
     */
    public static function cabinetMessage(?string $note, array $edits): string
    {
        $added = function (string $text, string $default): array {
            $norm = fn (string $s) => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $s)));
            $base = $norm($default);

            return array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []),
                fn ($line) => $line !== '' && $norm($line) !== $base));
        };
        $lines = fn (string $lang) => [
            ...$added((string) ($edits['intro_'.$lang] ?? ''), $lang === 'en' ? self::LETTER_INTRO_EN : self::LETTER_INTRO_RU),
            ...$added((string) ($edits['closing_'.$lang] ?? ''), $lang === 'en' ? self::LETTER_CLOSING_EN : self::LETTER_CLOSING_RU),
        ];
        $extra = $lines('en') ?: $lines('ru');

        return trim(implode("\n", array_filter([trim((string) $note), implode("\n", $extra)])));
    }

    /**
     * Артикул для поставщика, если он не тот, что в карточке QuoteParts (там brand_article), —
     * системному поставщику примечанием к позиции: карточку под один запрос не поменять, а в
     * письме платформы стоит артикул карточки. Совпадает с карточкой или стёрт — примечания нет.
     *
     * @param  \Illuminate\Support\Collection<int, CatalogItem>  $catalog
     * @param  array<int|string, string>  $oem  catalog_item_id => артикул из поля «Артикул / OEM»
     * @return array<string, string> «c:{catalog_item_id}» => примечание
     */
    public static function articleNotes(\Illuminate\Support\Collection $catalog, array $oem): array
    {
        $norm = fn (?string $s): string => mb_strtolower((string) preg_replace('/\s+/u', ' ', trim((string) $s)));
        $notes = [];
        foreach ($catalog as $ci) {
            if (! array_key_exists($ci->id, $oem)) {
                continue;
            }
            $edited = trim((string) $oem[$ci->id]);
            $card = (string) $ci->brand_article;
            if ($edited !== '' && ! in_array($norm($edited), [$norm($card), $norm(CatalogItem::externalArticle($card))], true)) {
                $notes['c:'.$ci->id] = 'Part No.: '.$edited;
            }
        }

        return $notes;
    }

    private static function note(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : mb_substr($note, 0, 500);
    }

    /**
     * Позиции запроса в порядке нашего письма (ключи $asked) и с тем, как их спросили (items.*.asked).
     * Позиции без «как спросили» — следом, в прежнем порядке.
     *
     * @param  array<string, array<string, mixed>>  $items  «c:{id}» / «d:{id}» => позиция запроса QuoteParts
     * @param  array<string, array<string, mixed>>  $asked
     * @return array<string, array<string, mixed>>
     */
    public static function askedOrder(array $items, array $asked): array
    {
        $out = [];
        foreach ($asked as $key => $a) {
            if (! isset($items[$key]) || isset($out[$key])) {
                continue;
            }
            $clean = array_filter([
                'n' => isset($a['n']) && (int) $a['n'] > 0 ? (int) $a['n'] : null,
                'name' => trim((string) ($a['name'] ?? '')) ?: null,
                'name_ru' => trim((string) ($a['name_ru'] ?? '')) ?: null,
                'part_number' => trim((string) ($a['part_number'] ?? '')) ?: null,
                'brand' => trim((string) ($a['brand'] ?? '')) ?: null,
            ], fn ($v) => $v !== null);
            $out[$key] = $items[$key] + ($clean !== [] ? ['asked' => $clean] : []);
        }

        return $out + $items;
    }

    /** Единицы длины из заявки — латиницей: примечание читает иностранный поставщик. */
    private const LENGTH_UNITS = ['м' => 'm', 'мм' => 'mm', 'см' => 'cm', 'м.' => 'm', 'п.м' => 'm', 'пм' => 'm'];

    /**
     * Количество и примечание позиции для запроса QuoteParts. В рассылке поле «Кол-во» — свободный
     * текст (в письмо по старому алгоритму он уходит как есть, например «21,710 mm»): число —
     * количеством; иное — количество из заявки, а текст примечанием. Длина из заявки (мерная
     * позиция: поручень, канат) уходит примечанием всегда, если менеджер её сам не вписал.
     *
     * @return array{quantity: float, note: ?string}
     */
    public static function quantityAndNote(?string $typed, float $parsedQty, ?float $length = null, ?string $lengthUnit = null): array
    {
        $typed = trim((string) $typed);
        $quantity = $parsedQty > 0 ? $parsedQty : 1.0;
        $note = null;

        if ($typed !== '') {
            if (preg_match('/^(\d+(?:[.,]\d+)?)\s*(шт\.?|pcs?\.?|units?|ед\.?)?$/iu', $typed, $m)) {
                $q = (float) str_replace(',', '.', $m[1]);
                $quantity = $q > 0 ? $q : $quantity;
            } else {
                $note = 'Qty: '.$typed;
            }
        }

        if ($note === null && $length !== null && $length > 0) {
            $unit = trim((string) $lengthUnit);
            $unit = self::LENGTH_UNITS[mb_strtolower($unit)] ?? $unit;
            $note = 'Length: '.rtrim(rtrim(number_format($length, 3, '.', ''), '0'), '.').($unit !== '' ? ' '.$unit : '');
        }

        return ['quantity' => $quantity, 'note' => $note];
    }

    public function supplierNames(iterable $rfqs): \Illuminate\Support\Collection
    {
        return $this->namesByKeys(collect($rfqs)->flatMap(fn ($r) => collect($r->snapshot['suppliers'] ?? [])->pluck('external_id')));
    }

    /**
     * Имена поставщиков по их ключам QuoteParts (org:… / sup:…).
     *
     * @param  iterable<string>  $keys
     */
    public function namesByKeys(iterable $keys): \Illuminate\Support\Collection
    {
        $keys = collect($keys)->filter()->unique();
        if ($keys->isEmpty()) {
            return collect();
        }

        return app(\App\Services\Supplier\SupplierKeys::class)->names($keys);
    }

    /**
     * Ответ поставщику из mzcorp: QuoteParts отправит письмо от MyZip в переписку поставщика.
     * Поставщик — по порядку в снимке запроса.
     */
    /**
     * Как ответ в классической переписке с поставщиком (раздел «Поставщики»): файлы, копия,
     * подпись автора; цитату письма поставщика и тему «Re:» добавляет QuoteParts.
     *
     * @param  list<\Illuminate\Http\UploadedFile>  $files
     */
    public function answer(QuotePartsRfq $rfq, int $supplierIndex, string $text, User $by, array $files = [], string $cc = '', bool $withSignature = true): QuotePartsRfq
    {
        if (! QuotePartsPilot::canAnswer($by)) {
            throw new RuntimeException('Отвечать поставщикам QuoteParts могут снабжение, руководство и участники пилота.');
        }
        $externalId = $rfq->snapshot['suppliers'][$supplierIndex]['external_id'] ?? null;
        if ($externalId === null || trim($text) === '') {
            throw new RuntimeException('Напишите ответ поставщику.');
        }

        $snapshot = $this->client->answerSupplier($rfq->remote_id, $externalId, trim($text), $by->name, [
            'files' => $this->uploadedFiles($files),
            'cc' => self::parseCc($cc),
            'signature' => $withSignature ? $this->signature($by, offsystem: ($rfq->snapshot['channel'] ?? null) === 'offsystem') : null,
            'signature_html' => $withSignature ? $this->signatureHtml($by, offsystem: ($rfq->snapshot['channel'] ?? null) === 'offsystem') : null,
        ]);
        $rfq->forceFill([
            'snapshot' => $this->russified($snapshot),
            'status' => $snapshot['status'] ?? $rfq->status,
            'synced_at' => now(),
        ])->save();

        return $rfq;
    }

    /**
     * Язык общения поставщиков по ключам QuoteParts (org:{id} / sup:{id}) — из настроек
     * поставщика в mzcorp, как в запросе из «Снабжения»: en, если у организации хоть один
     * адрес англоязычный, иначе ru.
     *
     * @param  iterable<string>  $keys
     * @return array<string, string>
     */
    public function supplierLanguages(iterable $keys): array
    {
        $keys = collect($keys)->filter()->unique()->values();
        $resolver = app(\App\Services\Supplier\SupplierKeys::class);

        $out = [];
        foreach ($keys as $key) {
            $out[$key] = $resolver->suppliers((string) $key)->contains('language', 'en') ? 'en' : 'ru';
        }

        return $out;
    }

    /**
     * Ответ на группу одинаковых вопросов: русский текст — русскоязычным поставщикам,
     * английский (перевод, поправленный менеджером) — англоязычным. В карточку позиции
     * QuoteParts запоминает английский вариант, если он есть.
     */
    /**
     * Закрыть вопросы без ответа: поставщику ничего не уходит, вопрос — в отвеченных, позиции снова
     * ждут цен. Для вопросов, на которые отвечать нечего («зачем вы спрашиваете у нас Montanari?»).
     *
     * @return int закрыто вопросов
     */
    public function closeQuestions(QuotePartsRfq $rfq, ?int $groupId, ?string $supplierKey, User $by): int
    {
        if (! QuotePartsPilot::canAnswer($by)) {
            throw new RuntimeException('Закрывать вопросы поставщиков могут снабжение, руководство и участники пилота.');
        }
        $snapshot = $this->client->closeQuestions($rfq->remote_id, $groupId, $supplierKey, $by->name);
        $rfq->forceFill(['snapshot' => $this->russified(collect($snapshot)->except('closed')->all()), 'status' => $snapshot['status'] ?? $rfq->status, 'synced_at' => now()])->save();

        return (int) ($snapshot['closed'] ?? 0);
    }

    /** @param  list<\Illuminate\Http\UploadedFile>  $files */
    public function answerGroup(QuotePartsRfq $rfq, int $groupId, string $ru, ?string $en, User $by, array $files = [], bool $withSignature = true): QuotePartsRfq
    {
        if (! QuotePartsPilot::canAnswer($by)) {
            throw new RuntimeException('Отвечать поставщикам QuoteParts могут снабжение, руководство и участники пилота.');
        }
        $group = collect($rfq->snapshot['question_groups'] ?? [])->firstWhere('id', $groupId);
        if ($group === null) {
            throw new RuntimeException('Группа вопросов не найдена — обновите запрос.');
        }
        $ru = trim($ru);
        $en = trim((string) $en);
        $askers = collect($group['questions'] ?? [])->where('status', 'open')->pluck('supplier')->filter()->unique();
        $languages = $this->supplierLanguages($askers);
        // Написали только английский вариант — он и уходит всем, кто спросил (русскоязычному — тоже он; 20.11.2026).
        if ($ru === '' && $en !== '') {
            $ru = $en;
        }
        // Англоязычному поставщику без английского варианта: ответ уже по-английски (без кириллицы) — он и уходит,
        // по-русски — переводим, как кнопкой «Перевести». Раньше «Ответить» молча отказывал всплывающей ошибкой
        // (M-2026-20851, JIEFENG, 19.11.2026: ответ по-английски написали в первое поле).
        if ($ru !== '' && $en === '' && in_array('en', $languages, true)) {
            $en = preg_match('/\p{Cyrillic}/u', $ru) === 1 ? trim((string) app(QuotePartsAnswerTranslator::class)->toEnglish($ru)) : $ru;
        }
        if ($ru === '' || (in_array('en', $languages, true) && $en === '')) {
            throw new RuntimeException('Напишите ответ'.(in_array('en', $languages, true) ? ' и проверьте перевод на английский' : '').'.');
        }

        $snapshot = $this->client->answerQuestionGroup(
            $rfq->remote_id,
            $groupId,
            $askers->map(fn ($key) => ['supplier' => $key, 'text' => $languages[$key] === 'en' ? $en : $ru])->values()->all(),
            $en !== '' ? $en : $ru,
            $by->name,
            ['files' => $this->uploadedFiles($files), 'signature' => $withSignature ? $this->signature($by, offsystem: ($rfq->snapshot['channel'] ?? null) === 'offsystem') : null,
                'signature_html' => $withSignature ? $this->signatureHtml($by, offsystem: ($rfq->snapshot['channel'] ?? null) === 'offsystem') : null],
        );
        $rfq->forceFill(['snapshot' => $this->russified($snapshot), 'status' => $snapshot['status'] ?? $rfq->status, 'synced_at' => now()])->save();

        return $rfq;
    }

    /**
     * Черновик письма клиенту с вопросами поставщиков (по-русски, без имён поставщиков) —
     * ответом на последнее письмо клиента в заявке. Менеджер правит и отправляет сам.
     *
     * @param  list<int>  $groupIds  пусто — все открытые группы
     */
    public function clientDraft(QuotePartsRfq $rfq, array $groupIds, User $by): \App\Models\EmailMessage
    {
        $request = $rfq->request ?? throw new RuntimeException('Запрос не привязан к заявке.');
        $groups = collect($rfq->snapshot['question_groups'] ?? [])->where('status', 'open')
            ->when($groupIds !== [], fn ($c) => $c->whereIn('id', $groupIds))->values();
        if ($groups->isEmpty()) {
            throw new RuntimeException('Открытых вопросов поставщиков нет.');
        }

        $lines = $groups->map(function ($g, $i) {
            $variants = collect($g['questions'] ?? [])->map(fn ($q) => $q['text_ru'] ?: $q['text'])->filter()->unique()
                ->reject(fn ($t) => $t === $g['title_ru'])->values();

            return ($i + 1).'. '.$g['title_ru'].($variants->isNotEmpty() ? "\n   (".$variants->implode('; ').')' : '');
        });
        $body = "Здравствуйте!\n\nЧтобы подобрать позицию точно, уточните, пожалуйста:\n\n".$lines->implode("\n")."\n\nСпасибо!";

        $drafts = app(\App\Services\Mail\EmailDraftService::class);
        $lastInbound = \App\Models\EmailMessage::query()
            ->where('related_request_id', $request->id)->where('direction', \App\Enums\MailDirection::Inbound->value)->where('is_draft', false)
            ->orderByDesc('sent_at')->orderByDesc('id')->first();
        $draft = $lastInbound ? $drafts->createReply($request, $lastInbound, $by) : $drafts->createCompose($request, $by);
        $drafts->update($draft, [
            'subject' => $lastInbound ? $draft->subject : '['.$request->internal_code.'] Уточнения по заявке',
            'body_plain' => $body,
            'body_html' => nl2br(e($body)),
        ]);

        return $draft;
    }

    /** Что поставщик пишет в строках запроса: примечание, наименование товара и аналог в предложении, отсрочка, отказ. */
    private const LINE_TEXT_KEYS = ['note', 'description', 'brand', 'part_number', 'name', 'postpone_note', 'decline_reason'];

    /**
     * Снимок запроса по-русски там, где поставщик написал по-китайски. Письма — русский перевод своей
     * части (без подписи и цитаты нашего запроса) в text_ru: лента показывает перевод, оригинал — под
     * «весь текст». Строки (примечание, бренд и артикул аналога, отсрочка, отказ) — перевод на месте,
     * оригинал рядом в «<поле>_original». Кэш переводчика держит уже переведённое — повторные
     * обновления снимка бесплатны. Наши письма (запрос по-китайски) не трогаем.
     */
    public function russified(array $snapshot): array
    {
        $letters = [];
        $lineTexts = [];
        foreach ($snapshot['suppliers'] ?? [] as $si => $s) {
            foreach ($s['thread'] ?? [] as $mi => $m) {
                if (($m['direction'] ?? null) === 'in' && ForeignTextTranslator::needs($text = (string) ($m['text'] ?? ''))) {
                    $letters["$si.$mi"] = QuotePartsThread::split($text)[0] ?: $text;
                }
            }
            $lineTexts = array_merge($lineTexts, self::lineTexts((array) ($s['lines'] ?? [])));
        }
        if ($letters === [] && $lineTexts === []) {
            return $snapshot;
        }

        $ru = app(ForeignTextTranslator::class)->toRussian(array_merge(array_values($letters), $lineTexts));
        foreach ($letters as $path => $text) {
            if (isset($ru[$text])) {
                [$si, $mi] = explode('.', $path);
                $snapshot['suppliers'][$si]['thread'][$mi]['text_ru'] = $ru[$text];
            }
        }
        foreach ($snapshot['suppliers'] ?? [] as $si => $s) {
            if (! empty($s['lines'])) {
                $snapshot['suppliers'][$si]['lines'] = self::translateLineTexts($s['lines'], $ru);
            }
        }

        return $snapshot;
    }

    /** @return list<string> китайские тексты поставщика в строках запроса */
    public static function lineTexts(array $node): array
    {
        $out = [];
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $out = array_merge($out, self::lineTexts($value));
            } elseif (is_string($value) && in_array($key, self::LINE_TEXT_KEYS, true) && ForeignTextTranslator::needs($value)) {
                $out[] = $value;
            }
        }

        return $out;
    }

    /** @param  array<string, string>  $ru  исходный текст => перевод */
    private static function translateLineTexts(array $node, array $ru): array
    {
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $node[$key] = self::translateLineTexts($value, $ru);
            } elseif (is_string($value) && in_array($key, self::LINE_TEXT_KEYS, true) && isset($ru[$value])) {
                $node[$key.'_original'] = $value;
                $node[$key] = $ru[$value] !== '' ? $ru[$value] : null;
            }
        }

        return $node;
    }

    /** «Повторить запрос»: напоминание молчащему поставщику сейчас, в переписку запроса (16.11.2026). */
    public function remind(QuotePartsRfq $rfq, string $supplierKey, User $by): QuotePartsRfq
    {
        if (! QuotePartsPilot::canAnswer($by)) {
            throw new RuntimeException('Повторять запрос поставщикам QuoteParts могут снабжение, руководство и участники пилота.');
        }
        $snapshot = $this->russified($this->client->remindSupplier($rfq->remote_id, $supplierKey));
        $rfq->forceFill(['snapshot' => $snapshot, 'status' => $snapshot['status'] ?? $rfq->status, 'synced_at' => now()])->save();
        \Illuminate\Support\Facades\Log::info('QuoteParts: request repeated to a supplier', ['rfq' => $rfq->remote_id, 'supplier' => $supplierKey, 'by' => $by->id]);

        return $rfq;
    }

    /**
     * Снять позиции с запроса (клиент отказался, MZ2026-03813): QuoteParts останавливает сбор по ним и пишет каждому
     * ещё не ответившему поставщику «предложение можно не готовить». Решает менеджер (OpenPriceCollection).
     *
     * @param  list<string>  $codes
     * @return array{withdrawn: int, letters: int, closed: bool}
     */
    public function withdraw(QuotePartsRfq $rfq, array $codes, User $by): array
    {
        $res = $this->client->withdrawItems($rfq->remote_id, $codes);
        $snapshot = $this->russified(array_diff_key($res, array_flip(['withdrawn', 'letters', 'closed'])));
        $rfq->forceFill(['snapshot' => $snapshot, 'status' => $snapshot['status'] ?? $rfq->status, 'synced_at' => now()])->save();
        \Illuminate\Support\Facades\Log::info('QuoteParts: items withdrawn', ['rfq' => $rfq->remote_id, 'codes' => $codes, 'by' => $by->id, 'withdrawn' => $res['withdrawn'] ?? null, 'letters' => $res['letters'] ?? null]);

        return ['withdrawn' => (int) ($res['withdrawn'] ?? 0), 'letters' => (int) ($res['letters'] ?? 0), 'closed' => (bool) ($res['closed'] ?? false)];
    }

    /**
     * Цена «на проверке» в QuoteParts (разбор не уверен: аналог без артикула, валюта не названа…) — решение
     * менеджера. Раньше такие ждали в кабинете QuoteParts, куда никто не заходил (22 шт. с 10.11.2026).
     *
     * @param  array{currency?: ?string, as_item?: bool, part_number?: ?string}  $options
     */
    public function decideCandidate(QuotePartsRfq $rfq, int $candidateId, bool $accept, array $options, User $by): QuotePartsRfq
    {
        if (! QuotePartsPilot::canAnswer($by)) {
            throw new RuntimeException('Решать по ценам QuoteParts могут снабжение, руководство и участники пилота.');
        }
        $snapshot = $this->russified($this->client->decideCandidate($rfq->remote_id, $candidateId, ['action' => $accept ? 'accept' : 'reject'] + $options));
        $rfq->forceFill(['snapshot' => $snapshot, 'status' => $snapshot['status'] ?? $rfq->status, 'synced_at' => now()])->save();
        \Illuminate\Support\Facades\Log::info('QuoteParts: doubtful price decided', ['rfq' => $rfq->remote_id, 'candidate' => $candidateId, 'accept' => $accept, 'options' => $options, 'by' => $by->id]);
        // Принятая цена — уже предложение QuoteParts: забрать сразу, иначе до планового синка (до 10 мин) позиция
        // показывала «ответили 1 из 4» без строки цены (M02014, 17.11.2026). Сбой синка решение не отменяет.
        if ($accept) {
            try {
                app(QuotePartsPriceService::class)->syncOffers();
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('QuoteParts offers sync after a decision failed', ['rfq' => $rfq->remote_id, 'error' => $e->getMessage()]);
            }
        }

        return $rfq;
    }

    public function refresh(QuotePartsRfq $rfq): QuotePartsRfq
    {
        $snapshot = $this->russified($this->client->rfq($rfq->remote_id));
        $rfq->forceFill([
            'snapshot' => $snapshot,
            'status' => $snapshot['status'] ?? $rfq->status,
            'reply_by' => $snapshot['reply_by'] ?? $rfq->reply_by,
            'synced_at' => now(),
        ])->save();

        return $rfq;
    }

    /**
     * Обновить снимки запросов, по которым ещё могут прийти ответы (открытые и
     * закрытые за последние 30 дней — поздние ответы письмом тоже становятся офферами).
     * Сначала давно не обновлённые; $budgetSeconds — сколько обновлять за раз (остальные —
     * следующим прогоном): 190 запросов идут ~4 минуты и растут.
     */
    public function refreshRecent(?int $budgetSeconds = null): int
    {
        $n = 0;
        $until = $budgetSeconds !== null ? microtime(true) + $budgetSeconds : null;
        // С паузами: подряд 129 обращений выбирали лимит API QuoteParts на минуту, и отправка менеджера
        // в ту же минуту получала 429 (MZ2026-00125, 10.11.2026). 0 — без паузы.
        $gap = ($perMinute = (int) config('services.quoteparts.refresh_per_minute', 60)) > 0 ? 60 / $perMinute : 0;
        foreach (QuotePartsRfq::query()->where('created_at', '>=', now()->subDays(60))
            ->where(fn ($q) => $q->where('status', 'open')->orWhere('synced_at', '>=', now()->subDays(30)))
            ->orderBy('synced_at')->limit(200)->get() as $rfq) {
            if ($until !== null && microtime(true) >= $until) {
                break;
            }
            $started = microtime(true);
            try {
                $this->refresh($rfq);
                $n++;
            } catch (Throwable $e) {
                Log::warning('QuoteParts rfq refresh failed', ['rfq' => $rfq->remote_id, 'error' => $e->getMessage()]);
            }
            if (($rest = $gap - (microtime(true) - $started)) > 0) {
                usleep((int) ($rest * 1_000_000));
            }
        }

        return $n;
    }

    /**
     * Загруженные файлы ответа — в base64 для QuoteParts, в пределах того же лимита, что у запроса.
     *
     * @param  list<\Illuminate\Http\UploadedFile>  $files
     * @return list<array{name:string, mime:string, content:string}>
     */
    private function uploadedFiles(array $files): array
    {
        $out = [];
        $total = 0;
        $limit = (int) config('services.quoteparts.attachments_max_bytes', 15 * 1024 * 1024);
        foreach ($files as $f) {
            $bytes = (string) @file_get_contents($f->getRealPath());
            if ($bytes === '') {
                continue;
            }
            $total += strlen($bytes);
            if ($total > $limit) {
                throw new RuntimeException('Вложения больше '.round($limit / 1024 / 1024).' МБ — уберите часть файлов.');
            }
            $out[] = ['name' => mb_substr($f->getClientOriginalName() ?: 'file', 0, 200), 'mime' => $f->getMimeType() ?: 'application/octet-stream', 'content' => base64_encode($bytes)];
        }

        return $out;
    }

    /**
     * Письма внесистемным поставщикам по ключу поставщика в QuoteParts: тело — как у письма из mzCorp
     * (email-safe HTML) плюс подпись автора. Несколько адресов одной организации — один получатель
     * в QuoteParts: ему письмо первого из них.
     *
     * @param  array<int, array{lang:string, subject:string, html:string, plain:string}>  $letters  supplier_id => письмо
     * @param  \Illuminate\Support\Collection<int, Supplier>  $suppliers
     * @return array<string, array{subject:string, html:string, text:string, locale:string}>
     */
    private function offsystemLetters(array $letters, \Illuminate\Support\Collection $suppliers, User $by): array
    {
        $signature = $this->offsystemSignature($by);
        $safe = new \App\Services\Mail\OutboundHtmlPostProcessor;
        $out = [];
        foreach ($suppliers as $s) {
            $letter = $letters[$s->id] ?? null;
            if ($letter === null || isset($out[$s->quotepartsKey()])) {
                continue;
            }
            $out[$s->quotepartsKey()] = [
                'subject' => mb_substr($letter['subject'], 0, 500),
                'html' => $safe->emailSafe($letter['html']).(string) ($signature['html'] ?? ''),
                'text' => rtrim($letter['plain']).(($signature['plain'] ?? '') !== '' ? "\n\n".$signature['plain'] : ''),
                'locale' => $letter['lang'] === 'en' ? 'en' : 'ru',
            ];
        }
        if (count($out) !== $suppliers->map->quotepartsKey()->unique()->count()) {
            throw new RuntimeException('Не собрано письмо для части внесистемных поставщиков.');
        }

        return $out;
    }

    /**
     * Подпись автора для писем внесистемным: его личный адрес заменён ящиком канала (orders@) — поставщик,
     * пишущий «на адрес из подписи», попадает туда, где ответ прочитает QuoteParts (решение 2026-10-21).
     *
     * @return array{html: string, plain: string}
     */
    private function offsystemSignature(User $by): array
    {
        $signature = app(\App\Services\Mail\EmailSignatureService::class)->render($by);
        $channel = (string) config('services.quoteparts.offsystem_mailbox');
        // Личный ящик (если он не совпадает с логином) — из базы, только у сохранённого сотрудника.
        $personal = array_values(array_unique(array_filter([mb_strtolower((string) $by->email), $by->exists ? mb_strtolower($this->mirrorAddress($by)) : null])));
        if ($channel === '' || $personal === []) {
            return $signature;
        }
        $swap = fn (string $text) => (string) preg_replace(array_map(fn ($a) => '/'.preg_quote($a, '/').'/iu', $personal), $channel, $text);

        return ['html' => $swap((string) ($signature['html'] ?? '')), 'plain' => $swap((string) ($signature['plain'] ?? ''))];
    }

    /** Подпись автора — та же, что у писем из mzCorp, текстом (внесистемным — с адресом канала вместо личного). */
    private function signature(User $by, bool $offsystem = false): ?string
    {
        $rendered = $offsystem ? $this->offsystemSignature($by) : app(\App\Services\Mail\EmailSignatureService::class)->render($by);
        // Разделитель «-- » ставит QuoteParts — свой с начала подписи убираем.
        $plain = trim((string) preg_replace('/^\s*--\s*\R/u', '', (string) ($rendered['plain'] ?? '')));

        return $plain !== '' ? mb_substr($plain, 0, 2000) : null;
    }

    /**
     * Та же подпись оформленной (логотип, контакты) — как в письме-запросе. Без неё ответы и напоминания в той же
     * переписке шли с текстовой подписью: у EVE в одной цепочке было две разные (18.11.2026).
     */
    private function signatureHtml(User $by, bool $offsystem = false): ?string
    {
        $rendered = $offsystem ? $this->offsystemSignature($by) : app(\App\Services\Mail\EmailSignatureService::class)->render($by);
        $html = trim((string) ($rendered['html'] ?? ''));

        return $html !== '' && mb_strlen($html) <= 30000 ? $html : null;
    }

    /**
     * Адреса копии: через запятую, точку с запятой или пробел, можно «Имя <адрес>».
     *
     * @return list<string>
     */
    public static function parseCc(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[,;\r\n]+/u', $raw) ?: [] as $part) {
            if (trim($part) === '') {
                continue;
            }
            if (preg_match_all('/[^\s<>"\']+@[^\s<>"\']+/u', $part, $m) === 0) {
                throw new RuntimeException('Не понял адрес в копии: '.mb_substr(trim($part), 0, 60));
            }
            foreach ($m[0] as $email) {
                $email = mb_strtolower(rtrim($email, '.'));
                if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    throw new RuntimeException('Неверный адрес в копии: '.$email);
                }
                $out[] = $email;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Номера в тему письма QuoteParts: код заявки и номер запроса 1С. QuoteParts принимает
     * до 32 символов из букв, цифр и «.-/_ #№» — номер 1С с мусором («365543)»,
     * «order@liftway.store») или повтор M-кода в тему не идёт, запрос из-за него не падает.
     *
     * @return list<string>
     */
    public static function subjectRefs(?string $code, ?string $onecNumber): array
    {
        $refs = [];
        foreach ([$code, $onecNumber] as $ref) {
            $ref = trim((string) $ref);
            if ($ref !== '' && mb_strlen($ref) <= 32 && preg_match('/^[\pL\pN.\-\/_ #№]+$/u', $ref) === 1 && ! in_array($ref, $refs, true)) {
                $refs[] = $ref;
            }
        }

        return $refs;
    }
}
