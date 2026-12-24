<?php

namespace App\Services\Supplier;

use App\Enums\RequestActivityType;
use App\Models\CatalogItem;
use App\Models\EmailAttachment;
use App\Models\EmailMessage;
use App\Models\Request as RequestModel;
use App\Models\RequestItem;
use App\Models\SupplierInquiry;
use App\Models\SupplierInquiryItem;
use App\Models\User;
use App\Services\Mail\EmailDraftService;
use App\Services\Mail\OutgoingMailSender;
use App\Services\Request\RequestActivityService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Формирование и отправка запросов расценки поставщикам из заявки (Фаза 3.2).
 * Подбор поставщиков по позициям (SupplierMatchService) → группировка
 * поставщик×позиции → на каждого поставщика одно письмо (шаблон + список
 * позиций + примечание) из ящика менеджера → регистрация SupplierInquiry
 * (thread_root_id = message_id исходящего, related_request_id = клиентская
 * заявка) + supplier_inquiry_items. Ответ поставщика поймает matchInbound
 * (Фаза 3.3 распарсит офферы). Архитектура — адаптация dispatch из LazyLift
 * (без токен-формы; у нас email-ответы). См. [[suppliers-module]].
 */
class SupplierDispatchService
{
    public function __construct(
        private readonly SupplierMatchService $matcher,
        private readonly EmailDraftService $drafts,
        private readonly OutgoingMailSender $sender,
        private readonly RequestActivityService $activity,
        private readonly PriceRefreshReconciler $priceRefresh,
    ) {
    }

    /**
     * Предпросмотр рассылки: группировка поставщик→позиции + позиции без
     * поставщика. Без записи и отправки.
     *
     * @param  array<int, int>  $itemIds
     * @return array{groups: array<int, array{supplier: \App\Models\Supplier, items: array<int, RequestItem>}>, no_supplier: array<int, RequestItem>}
     */
    public function preview(RequestModel $request, array $itemIds): array
    {
        $items = $this->loadItems($request, $itemIds);

        $groups = [];
        $noSupplier = [];
        foreach ($items as $item) {
            $suppliers = $this->matcher->relevantSuppliers($item);
            if ($suppliers->isEmpty()) {
                $noSupplier[] = $item;
                continue;
            }
            foreach ($suppliers as $s) {
                $groups[$s->id] ??= ['supplier' => $s, 'items' => []];
                $groups[$s->id]['items'][] = $item;
            }
        }

        return ['groups' => array_values($groups), 'no_supplier' => $noSupplier];
    }

    /**
     * Разослать RFQ ВЫБРАННЫМ поставщикам. Каждый получает письмо с ВЫБРАННЫМИ
     * позициями (itemIds). Матчер используется только для ПОДСКАЗКИ поставщиков
     * в UI — на отправку не влияет (вручную добавленный поставщик, не попавший
     * в матч, всё равно получает запрос). Отправляет РЕАЛЬНЫЕ письма — только по
     * явному действию оператора.
     *
     * @param  array<int, int>  $supplierIds  кому слать (отмеченные в UI)
     * @param  array<int, int>  $itemIds      позиции запроса ([] = все активные)
     * @param  array{names_ru?: array<int,string>, names_en?: array<int,string>, oem?: array<int,string>, qty?: array<int,string>, qty_en?: array<int,string>, greeting_ru?: ?string, greeting_en?: ?string, intro_ru?: ?string, intro_en?: ?string, closing_ru?: ?string, closing_en?: ?string}  $edits
     *                        ручные правки письма: названия/кол-во по языкам + артикул + обращение/вступление/заключение по языкам
     * @return array{sent: int, failed: int, no_supplier: int, suppliers: array<int, string>}
     */
    public function dispatch(RequestModel $request, array $supplierIds, array $itemIds, ?string $note, User $by, array $reqAttachmentIds = [], array $extraFiles = [], array $edits = []): array
    {
        $items = $this->loadItems($request, $itemIds);
        $sent = 0;
        $failed = 0;
        $suppliers = [];
        /** @var list<array{supplier: string, at: string}> $skipped поставщики, кому эти позиции только что уже ушли */
        $skipped = [];

        $supplierIds = array_values(array_unique(array_map('intval', $supplierIds)));
        $selectedSuppliers = $supplierIds === []
            ? collect()
            : \App\Models\Supplier::query()->whereIn('id', $supplierIds)->get();

        if ($items->isEmpty()) {
            return ['sent' => 0, 'failed' => 0, 'no_supplier' => 0, 'suppliers' => []];
        }

        foreach ($selectedSuppliers as $supplier) {
            if (trim((string) $supplier->email) === '') {
                $failed++;
                continue;
            }

            // Эти позиции этой заявки этому поставщику только что уже ушли — второй раз не шлём
            // (16.10.2026: страница отвалилась по таймауту, менеджер нажал ещё раз — дубли).
            if (($dup = $this->recentDuplicate($request, (string) $supplier->email, $items->pluck('id')->all())) !== null) {
                $skipped[] = ['supplier' => (string) ($supplier->name ?: $supplier->email), 'at' => $dup->created_at->timezone('Europe/Moscow')->format('H:i')];

                continue;
            }

            try {
                $draft = $this->drafts->createCompose($request, $by);

                $letter = $this->composeLetter($request, $supplier, $items, $note, $edits);
                $lang = $letter['lang'];
                // Уникальный токен RFQ в теме → детерминированный матч ответа
                // поставщика. Устойчив к сломанному треду и к пересылке чужого
                // письма. Токен ОБЯЗАТЕЛЬНО сохраняем на инквайри ниже: матч
                // ищет по колонке rfq_token, а не по тексту темы.
                $rfqSvc = app(SupplierInquiryService::class);
                $rfqToken = $rfqSvc->generateRfqToken();
                $subject = $letter['subject'] . ' ' . $rfqSvc->rfqMarker($rfqToken);

                $this->drafts->update($draft, [
                    'to_recipients' => [['email' => $supplier->email, 'name' => $supplier->name ?: '']],
                    'subject' => $subject,
                    'body_html' => $letter['html'],
                    'body_plain' => $letter['plain'],
                ]);

                // Вложения: файлы заявки + загруженные с диска — до отправки,
                // чтобы попали в MIME.
                $this->attachToDraft($draft->fresh(), $reqAttachmentIds, $extraFiles);

                $result = $this->sender->sendDraft($draft->id);
                if (! ($result['success'] ?? false)) {
                    $failed++;
                    Log::warning('SupplierDispatch: send failed', [
                        'request_id' => $request->id,
                        'supplier_id' => $supplier->id,
                        'error' => $result['error'] ?? 'unknown',
                    ]);
                    continue;
                }

                $sentMsg = $result['draft'];
                $inquiry = SupplierInquiry::create([
                    'supplier_email' => mb_strtolower(trim((string) $supplier->email)),
                    'supplier_name' => $supplier->name ?: null,
                    'subject' => $subject,
                    'thread_root_id' => $sentMsg->message_id ?: null,
                    'related_request_id' => $request->id,
                    'status' => 'open',
                    'created_by_user_id' => $by->id,
                    'rfq_token' => $rfqToken,
                ]);
                // item_name сохраняем ТАКИМ ЖЕ, как ушло в письмо (правка
                // менеджера / каталожное имя), а не сырой $item->parsed_name.
                // Иначе SupplierOfferParser сравнивает ответ поставщика со
                // стухшей формулировкой и не матчит: кейс inquiry 1095 —
                // письмо «Трансформатор … KM89794G02», хранилось «Катушка
                // питания платы» → ответ поставщика ушёл в skipped/refused.
                $rowNames = $lang === 'en' ? ($edits['names_en'] ?? []) : ($edits['names_ru'] ?? []);
                foreach ($items as $item) {
                    SupplierInquiryItem::create([
                        'supplier_inquiry_id' => $inquiry->id,
                        'request_item_id' => $item->id,
                        'item_name' => $this->itemName($item, $rowNames, $lang),
                        'status' => 'pending',
                    ]);
                }
                // Исходящее RFQ — это переписка с поставщиком, не клиентский
                // тред: убираем из треда заявки, прицепляем к inquiry.
                $sentMsg->forceFill([
                    'supplier_inquiry_id' => $inquiry->id,
                    'related_request_id' => null,
                ])->save();

                $sent++;
                $suppliers[] = (string) ($supplier->name ?: $supplier->email);
            } catch (\Throwable $e) {
                $failed++;
                Log::error('SupplierDispatch: exception', [
                    'request_id' => $request->id,
                    'supplier_id' => $supplier->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($sent > 0) {
            // «Запрос поставщику» — событие гасит attention (ход за поставщиком);
            // когда поставщик ответит, onSupplierReplied поднимет флаг.
            try {
                $this->activity->touch($request->fresh() ?? $request, RequestActivityType::SupplierInquirySent);
            } catch (\Throwable) {
                // не критично для отправки
            }
            // Запускаем цикл обновления цен: метим сматченные неактуальные
            // позиции среди отправленных и переводим заявку в awaiting.
            try {
                $this->priceRefresh->markAwaiting($request->fresh() ?? $request, $itemIds);
            } catch (\Throwable $e) {
                Log::warning('SupplierDispatch: markAwaiting failed', ['request_id' => $request->id, 'error' => $e->getMessage()]);
            }
        }

        return [
            'sent' => $sent,
            'failed' => $failed,
            'no_supplier' => 0,
            'suppliers' => $suppliers,
            'skipped' => $skipped,
        ];
    }

    /**
     * Письмо поставщику — ровно то, что уходит по старому алгоритму, без маркера [RFQ-…] в теме и
     * без подписи (её клеит отправка): язык поставщика, правки названий/кол-ва, обращение,
     * вступление, заключение, примечание на языке письма. Его же получает внесистемный
     * поставщик через QuoteParts (QuotePartsRfqService::send, letters).
     *
     * @param  \Illuminate\Support\Collection<int, RequestItem>|list<int>  $items  позиции заявки или их id ([] — все активные)
     * @return array{lang: string, subject: string, html: string, plain: string}
     */
    public function composeLetter(RequestModel $request, \App\Models\Supplier $supplier, $items, ?string $note, array $edits = []): array
    {
        if (! $items instanceof \Illuminate\Support\Collection) {
            $items = $this->loadItems($request, $items);
        }
        $lang = in_array($supplier->language, ['ru', 'en'], true) ? $supplier->language : 'ru';
        $rows = $this->itemRows($items, $lang, $edits);
        // Поставщик с отметкой «всегда показывать M-артикул» — код сматченной позиции перед названием.
        if ($supplier->quoteparts_show_code) {
            foreach ($items->values() as $i => $it) {
                $rows[$i]['name'] = \App\Models\CatalogItem::nameWithCode($rows[$i]['name'], $it->catalog_item_id ? $it->catalogItem?->sku : null);
            }
        }
        $greetingTpl = $lang === 'en' ? ($edits['greeting_en'] ?? null) : ($edits['greeting_ru'] ?? null);
        $personalGreeting = $this->personalGreeting($greetingTpl, $supplier, $lang);
        $intro = trim((string) ($lang === 'en' ? ($edits['intro_en'] ?? '') : ($edits['intro_ru'] ?? '')));
        $closing = trim((string) ($lang === 'en' ? ($edits['closing_en'] ?? '') : ($edits['closing_ru'] ?? '')));
        // Тема несёт код заявки MZC, а при наличии — и номер запроса 1С
        // (onec_number), чтобы поставщик/менеджер видели оба в переписке:
        // «Price request — [M-2026-XXXX] / [360989]».
        $onecSuffix = filled($request->onec_number)
            ? ' / [' . trim((string) $request->onec_number) . ']'
            : '';
        $subject = $lang === 'en'
            ? 'Price request — [' . $request->internal_code . ']' . $onecSuffix
            : 'Запрос расценки — [' . $request->internal_code . ']' . $onecSuffix;
        // Примечание — на языке письма (English-поставщику переводим, как названия позиций).
        $langNote = app(SupplierNoteTranslator::class)->forLanguage($note, $lang);
        $html = view('emails.supplier-rfq', [
            'request' => $request,
            'supplier' => $supplier,
            'rows' => $rows,
            'note' => $langNote,
            'greeting' => $personalGreeting,
            'lang' => $lang,
            'intro' => $intro,
            'closing' => $closing,
        ])->render();

        return [
            'lang' => $lang,
            'subject' => $subject,
            'html' => $html,
            'plain' => $this->plainBody($request, $rows, $langNote, $personalGreeting, $lang, $intro, $closing),
        ];
    }

    /**
     * Запрос этому поставщику по этой заявке, ушедший недавно (окно — config
     * services.supplier_dispatch.duplicate_window_min) и покрывающий все эти позиции: повтор.
     * Частичное пересечение — не повтор: новые позиции спросить можно.
     *
     * @param  list<int>  $itemIds
     */
    public function recentDuplicate(RequestModel $request, string $email, array $itemIds): ?SupplierInquiry
    {
        $window = (int) config('services.supplier_dispatch.duplicate_window_min', 30);
        if ($window <= 0 || $itemIds === []) {
            return null;
        }
        $recent = SupplierInquiry::query()
            ->where('related_request_id', $request->id)
            ->where('supplier_email', mb_strtolower(trim($email)))
            ->where('created_at', '>=', now()->subMinutes($window))
            ->latest('id')->get(['id', 'created_at']);
        foreach ($recent as $inquiry) {
            $asked = SupplierInquiryItem::query()->where('supplier_inquiry_id', $inquiry->id)->pluck('request_item_id')->all();
            if (array_diff($itemIds, $asked) === []) {
                return $inquiry;
            }
        }

        return null;
    }

    /**
     * @param  array<int, int>  $itemIds
     * @return \Illuminate\Support\Collection<int, RequestItem>
     */
    private function loadItems(RequestModel $request, array $itemIds): \Illuminate\Support\Collection
    {
        return RequestItem::query()
            ->where('request_id', $request->id)
            ->where('is_active', true)
            ->when($itemIds !== [], fn ($q) => $q->whereIn('id', $itemIds))
            ->with(['brand:id,name', 'kbCategory:id,name,synonyms', 'catalogItem:id,sku,name,name_en,brand,brand_article,articles,equipment_category_id,is_price_actual', 'catalogItem.equipmentCategory:id,name,synonyms'])
            ->orderBy('position')
            ->get();
    }

    /**
     * Позиции, как их спросили у поставщика (QuotePartsRfqService::send, asked): те же строки и тот же
     * порядок, что в письме (composeLetter) — номер, название по-английски и по-русски, артикул, бренд.
     * Ответ поставщика сверяется с этим, а не с карточкой каталога (12.11.2026, MZ2026-00125).
     *
     * @param  array<int, int>  $itemIds
     * @return array<int, array{n:int, name:string, name_ru:string, part_number:?string, brand:?string, catalog_item_id:?int}> request_item_id => как спросили
     */
    public function askedRows(RequestModel $request, array $itemIds, array $edits = []): array
    {
        $items = $this->loadItems($request, $itemIds)->values();
        $en = $this->itemRows($items, 'en', $edits);
        $ru = $this->itemRows($items, 'ru', $edits);
        $out = [];
        foreach ($items as $i => $it) {
            $out[(int) $it->id] = ['n' => $i + 1, 'name' => $en[$i]['name'], 'name_ru' => $ru[$i]['name'], 'part_number' => $en[$i]['oem'], 'brand' => $en[$i]['brand'],
                'catalog_item_id' => $it->catalog_item_id !== null ? (int) $it->catalog_item_id : null];
        }

        return $out;
    }

    /**
     * Отображаемые данные позиции для письма: название берём из КАТАЛОГА, если
     * позиция сматчена (M-SKU), иначе формулировку клиента; OEM — артикул.
     *
     * @param  iterable<int, RequestItem>  $items
     * @param  string  $lang  ru|en — определяет дефолтное название (en: каталожный name_en)
     * @param  array{names_ru?: array<int,string>, names_en?: array<int,string>, oem?: array<int,string>, qty?: array<int,string>}  $edits
     * @return array<int, array{name:string, oem:?string, brand:?string, qty:?string}>
     */
    public function itemRows(iterable $items, string $lang = 'ru', array $edits = []): array
    {
        $names = $lang === 'en' ? ($edits['names_en'] ?? []) : ($edits['names_ru'] ?? []);
        $oem = $edits['oem'] ?? [];
        $qty = $lang === 'en' ? ($edits['qty_en'] ?? []) : ($edits['qty'] ?? []);

        $rows = [];
        foreach ($items as $it) {
            $rows[] = [
                'name' => $this->itemName($it, $names, $lang),
                'oem' => $this->itemOem($it, $oem),
                'brand' => $this->itemBrand($it),
                'qty' => $this->itemQty($it, $qty, $lang),
            ];
        }

        return $rows;
    }

    /**
     * Бренд позиции для письма: сматчена с каталогом — бренд из нашей базы, как название и артикул (18.11.2026,
     * MZ2026-02150: клиент написал «для Gen2 … FAA20780R1», разбор придумал KONE, в каталоге OTIS). Каталожное
     * «мульти-бренд» — не бренд. Иначе — бренд из базы знаний, иначе распознанный у клиента.
     */
    public function itemBrand(RequestItem $it): ?string
    {
        $catalog = $it->catalog_item_id ? trim((string) $it->catalogItem?->brand) : '';
        if ($catalog !== '' && ! preg_match('/мульти|multi/iu', $catalog)) {
            return $catalog;
        }

        return ($it->brand?->name ?: $it->parsed_brand) ?: null;
    }

    /**
     * Название позиции для письма: правка менеджера (если есть для языка)
     * приоритетна; иначе дефолт — для EN каталожный name_en (или name), иначе
     * формулировка клиента; для RU каталожное name, иначе клиент.
     *
     * @param  array<int, string>  $nameOverrides
     */
    public function itemName(RequestItem $it, array $nameOverrides = [], string $lang = 'ru'): string
    {
        $override = isset($nameOverrides[$it->id]) ? trim((string) $nameOverrides[$it->id]) : '';
        if ($override !== '') {
            return $override;
        }
        $catalog = $it->catalog_item_id ? $it->catalogItem : null;
        if ($lang === 'en') {
            $name = $catalog ? ($catalog->name_en ?: $catalog->name ?: $it->parsed_name) : ($it->englishName() ?: $it->parsed_name);
        } else {
            $name = ($catalog?->name) ?: $it->parsed_name;
        }

        return (string) ($name ?: '—');
    }

    /**
     * Артикул/OEM позиции: правка менеджера приоритетна (распознанный артикул
     * бывает некорректным), иначе parsed_article.
     *
     * @param  array<int, string>  $oemOverrides
     */
    public function itemOem(RequestItem $it, array $oemOverrides = []): ?string
    {
        // Позиция сматчена с каталогом — OEM из нашей базы (проверенный артикул производителя),
        // а не то, что парсер увидел в письме клиента; без каталожного OEM — артикул клиента.
        $raw = isset($oemOverrides[$it->id])
            ? trim((string) $oemOverrides[$it->id])
            : (string) (($it->catalog_item_id ? $it->catalogItem?->oemForExternal() : null) ?: ($it->parsed_article ?? ''));

        // Наш внутренний M-артикул не уходит поставщику, даже если клиент прислал
        // его в parsed_article (use-case A матчит именно M-код) или менеджер
        // вставил вручную. isInternalCode ловит паттерн M#### / МЗ- без sku.
        if ($raw === '') {
            return null;
        }
        $parts = array_values(array_filter(
            array_map('trim', explode(',', $raw)),
            fn ($p) => $p !== '' && ! CatalogItem::isInternalCode($p, null),
        ));

        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * Количество позиции: правка менеджера приоритетна; иначе parsed_qty + ед.
     * (для EN пустая ед. → «pcs.», для RU → «шт.»).
     *
     * @param  array<int, string>  $qtyOverrides
     */
    public function itemQty(RequestItem $it, array $qtyOverrides = [], string $lang = 'ru'): ?string
    {
        if (isset($qtyOverrides[$it->id])) {
            $v = trim((string) $qtyOverrides[$it->id]);

            return $v !== '' ? $v : null;
        }
        if (! $it->parsed_qty) {
            return null;
        }
        $unit = $this->resolveUnit($it->parsed_unit, $lang);
        $num = $this->normalizeQtyNumber((string) $it->parsed_qty);

        return trim($unit !== '' ? $num . ' ' . $unit : $num);
    }

    /**
     * Единица измерения: для EN переводим распространённые русские единицы
     * (шт.→pcs., компл.→set и т.п.), неизвестную оставляем как есть; пустую →
     * pcs./шт. по языку.
     */
    private function resolveUnit(?string $unit, string $lang): string
    {
        $unit = trim((string) $unit);
        if ($lang !== 'en') {
            return $unit !== '' ? $unit : 'шт.';
        }
        if ($unit === '') {
            return 'pcs.';
        }
        $map = [
            'шт' => 'pcs.', 'штук' => 'pcs.', 'штука' => 'pcs.', 'штуки' => 'pcs.', 'штамп' => 'pcs.',
            'компл' => 'set', 'комплект' => 'set', 'комплекта' => 'set', 'к-т' => 'set', 'набор' => 'set',
            'упак' => 'pack', 'уп' => 'pack', 'упаковка' => 'pack',
            'пара' => 'pair', 'пар' => 'pairs',
            'м' => 'm', 'метр' => 'm', 'метров' => 'm', 'п.м' => 'm', 'пм' => 'm',
            'мм' => 'mm', 'см' => 'cm',
            'кг' => 'kg', 'г' => 'g', 'гр' => 'g', 'т' => 't',
            'л' => 'l',
            'рулон' => 'roll', 'лист' => 'sheet', 'листов' => 'sheets',
        ];
        $key = mb_strtolower(rtrim($unit, '.'));

        return $map[$key] ?? $unit;
    }

    /**
     * Нормализует число количества: «1.000»/«1,000» → «1», «2.500» → «2.5».
     * Хвостовые нули — артефакт decimal-формата БД, без чистки «1.000 шт.»
     * читается как «1000 шт.». Нечисловое значение возвращаем как есть.
     */
    public function normalizeQtyNumber(string $raw): string
    {
        $raw = trim($raw);
        $candidate = str_replace([' ', ','], ['', '.'], $raw);
        if (! is_numeric($candidate)) {
            return $raw;
        }
        $s = rtrim(rtrim(number_format((float) $candidate, 3, '.', ''), '0'), '.');

        return $s === '' ? '0' : $s;
    }

    /**
     * Персональное обращение: подставляет в плейсхолдер {поставщик}
     * КОНТАКТНОЕ ЛИЦО поставщика (suppliers.contact_person), если оно
     * заполнено в карточке, иначе название компании. Пустой шаблон → дефолт.
     * Нет ни контакта, ни названия → «коллеги»/colleagues.
     */
    public function personalGreeting(?string $template, \App\Models\Supplier $supplier, string $lang = 'ru'): string
    {
        $template = trim((string) $template);
        if ($template === '') {
            $template = $lang === 'en' ? 'Hello {поставщик},' : 'Здравствуйте, {поставщик}!';
        }
        $name = $supplier->greetingName() ?? ($lang === 'en' ? 'colleagues' : 'коллеги');

        return str_replace(['{поставщик}', '{supplier}'], $name, $template);
    }

    /**
     * Прицепить к черновику вложения: копии файлов заявки (по id) + уже
     * сохранённые на local файлы с диска ([{path,name,mime,size}]). Копируем
     * по отдельному файлу на каждый черновик (изоляция при удалении).
     *
     * @param  array<int, int>  $reqAttachmentIds
     * @param  array<int, array{path:string,name:string,mime:string,size:int}>  $extraFiles
     */
    private function attachToDraft(EmailMessage $draft, array $reqAttachmentIds, array $extraFiles): void
    {
        $copy = function (string $disk, string $srcPath, string $filename, ?string $mime, int $size) use ($draft) {
            try {
                if (! Storage::disk($disk)->exists($srcPath)) {
                    return;
                }
                $newPath = sprintf('mail/%d/drafts/%d/%s', $draft->mailbox_id ?? 0, $draft->id, Str::random(8) . '_' . $this->safeName($filename));
                Storage::disk('local')->put($newPath, Storage::disk($disk)->get($srcPath));
                EmailAttachment::create([
                    'email_message_id' => $draft->id,
                    'filename' => mb_substr($filename, 0, 255),
                    'mime_type' => $mime ?: 'application/octet-stream',
                    'size_bytes' => $size,
                    'content_id' => null,
                    'file_path' => $newPath,
                    'disk' => 'local',
                    'is_inline' => false,
                ]);
            } catch (\Throwable $e) {
                Log::warning('SupplierDispatch: attach copy failed', ['draft_id' => $draft->id, 'file' => $filename, 'error' => $e->getMessage()]);
            }
        };

        foreach (EmailAttachment::query()->whereIn('id', $reqAttachmentIds)->get() as $a) {
            $copy((string) ($a->disk ?: 'local'), (string) $a->file_path, (string) $a->filename, $a->mime_type, (int) $a->size_bytes);
        }
        foreach ($extraFiles as $f) {
            if (! empty($f['path'])) {
                $copy('local', (string) $f['path'], (string) ($f['name'] ?? 'file'), $f['mime'] ?? null, (int) ($f['size'] ?? 0));
            }
        }
    }

    private function safeName(string $name): string
    {
        $name = preg_replace('/[^\p{L}\p{N}._\- ]/u', '_', $name) ?? 'file';

        return mb_substr(trim($name), 0, 120) ?: 'file';
    }

    /**
     * @param  array<int, array{name:string, oem:?string, brand:?string, qty:?string}>  $rows
     */
    private function plainBody(RequestModel $request, array $rows, string $note, string $greeting = 'Здравствуйте!', string $lang = 'ru', string $intro = '', string $closing = ''): string
    {
        $en = $lang === 'en';
        $intro = $intro !== '' ? $intro
            : ($en ? 'Please quote price, availability and lead time for the following items:' : 'Просим дать цену, наличие и срок поставки на позиции:');
        $closing = $closing !== '' ? $closing
            : ($en ? 'Please reply to this email keeping the subject line unchanged.' : 'Отвечайте, пожалуйста, на это письмо, сохраняя тему переписки.');
        $footer = $en ? 'Request No. ' : 'Заявка № ';

        $lines = [$greeting !== '' ? $greeting : ($en ? 'Hello,' : 'Здравствуйте!'), '', $intro, ''];
        $n = 1;
        foreach ($rows as $r) {
            $parts = array_filter([$r['name'], $r['oem'], $r['brand'], $r['qty']]);
            $lines[] = ($n++) . '. ' . implode(' · ', $parts);
        }
        if (trim($note) !== '') {
            $lines[] = '';
            $lines[] = $note;
        }
        $lines[] = '';
        $lines[] = $closing;
        $lines[] = '';
        $lines[] = $footer . $request->internal_code;

        return implode("\n", $lines);
    }
}
