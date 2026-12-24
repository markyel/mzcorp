<?php

namespace App\Services\Procurement;

use App\Models\PriceExport;
use App\Models\QuotePartsOffer;
use App\Models\Supplier;
use App\Models\SupplierOrganization;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Выгрузка новых цен поставщиков в Excel под загрузку в 1С — 6 колонок, строка на пару
 * «позиция × поставщик»: Артикул (M-артикул), Поставщик (код контрагента 1С), Цена, Дата, Валюта,
 * комментарий (что важно знать о предложении: аналог, мин. партия, ступени цены, срок,
 * примечание поставщика) и «Выбор» — 1 у предложения, выбранного снабжением к закупке.
 *
 * Код поставщика — из справочника контрагентов 1С (SupplierOnecCodeService). Поставщик без
 * кода выгружается с пустым кодом и своим названием в комментарии; список таких — на листе
 * «Пояснения», привязать их можно в «Выгрузке цен».
 *
 * Правила:
 *  - все поставщики, приславшие цену за период (письмом на рассылку или через QuoteParts);
 *  - по поставщику и позиции — последняя цена периода;
 *  - отклонения (аналог, копия, восстановленное, замена) — только принятые к закупке, и
 *    тогда как цена самой позиции; ответ рассылки, где поставщик сам пишет «аналог»/«копия»,
 *    не выгружается (разобрать его можно только в письме) — их число на листе «Пояснения»;
 *  - позиции без M-артикула (не из каталога) не берём.
 */
class PriceExportService
{
    private const DEVIATION_WORDS = '/(аналог|analog|alternative|equivalent|replacement|копи[яи]|\bcopy\b|replica|совместим|compatible|восстановлен|refurbish)/iu';

    // Порядок колонок — по шаблону заказчика (23.10.2026): «Выбор» перед «Комментарием».
    public const HEADER = ['Артикул', 'Поставщик', 'Цена', 'Дата', 'Валюта', 'Выбор', 'Комментарий'];

    /** Сопроводительный файл к выгрузке по списку: что покупаем и у кого (не для загрузки в 1С). */
    public const COMPANION_HEADER = ['Артикул', 'Название', 'Цена', 'Валюта', 'Поставщик', 'Комментарий'];

    public function export(Carbon $from, Carbon $to, ?User $by): PriceExport
    {
        [$prices, $skipped] = $this->collect($from, $to);

        return $this->write($prices, $skipped, $from, $to, $by, PriceExport::KIND_PERIOD);
    }

    /**
     * Выгрузка по списку позиций «Актуализации цен»: все действующие цены поставщиков по этим
     * позициям, выбранное предложение — 1 в колонке «Выбор». У поставщика по позиции — строка на
     * каждый вариант: оригинал 6 USD и копия 3 USD — две строки, что за копия — в комментарии
     * (23.11.2026; раньше копию до выбора не грузили).
     *
     * Цены из писем мимо QuoteParts ($mail, строки MailPriceOffers) — тем поставщикам, у кого по позиции нет
     * предложения QuoteParts, или когда выбрана именно цена из письма; аналог из письма — только выбранный.
     *
     * @param  Collection<int, QuotePartsOffer>  $offers
     * @param  Collection<int, array<string, mixed>>  $mail
     */
    public function exportOffers(Collection $offers, ?User $by, ?Collection $mail = null, array $draftSkus = []): PriceExport
    {
        $mail ??= collect();
        // $draftSkus: новые позиции без карточки — код T-… => M-артикул (PriceDraftSkuService).
        $key = fn (QuotePartsOffer $o) => SupplierChoiceService::itemKey($o->catalog_item_id, $o->sku);
        $offers = $offers->filter(fn (QuotePartsOffer $o) => ($o->catalogItem !== null || isset($draftSkus[(string) $o->sku]))
            // Копия, аналог, замена — тоже, с пометкой в комментарии, и не только принятые к закупке (23.11.2026: копии не
            // попадали в выгрузку). Дал поставщик два варианта (оригинал и копию) — обе строки.
            && (float) $o->price > 0 && $o->ignored_at === null);
        $choices = app(SupplierChoiceService::class)->forKeys($offers->map($key)->merge($mail->pluck('cid'))->unique()->values()->all());
        $chosen = $choices->filter(fn ($c) => $c->source === 'quoteparts')->map(fn ($c) => (int) $c->offer_ref);
        $chosenMail = $choices->filter(fn ($c) => $c->source === 'email')->map(fn ($c) => (int) $c->offer_ref);

        // Строка — поставщик × вариант (оригинал / копия / аналог с брендом и артикулом); повтор того же варианта (ответ на
        // второй запрос) — один: выбранный, иначе последний.
        // У агента разные поставщики (UniSystem: Sicor и Donati) — разные строки.
        $prices = $offers->groupBy(fn (QuotePartsOffer $o) => $key($o).'|'.$o->supplier_key.self::viaAgent($o).'|'.self::variantKey($o))
            ->map(fn (Collection $g) => $g->first(fn ($o) => ($chosen[$key($o)] ?? null) === (int) $o->id)
                ?? $g->sortByDesc('remote_updated_at')->first())
            ->map(fn (QuotePartsOffer $o) => self::quotePartsPrice($o, $draftSkus));
        foreach ($mail as $m) {
            $isChosen = ($chosenMail[$m['cid']] ?? null) === (int) $m['id'];
            $slot = $m['cid'].'|'.$m['key'].'|'.self::variantKey(null);
            if ((! $isChosen && ($prices->has($slot) || $m['deviation']))) {
                continue;
            }
            $prices->put($slot, ['cid' => (int) $m['cid'], 'sku' => (string) $m['sku'], 'key' => $m['key'], 'fallback' => (string) $m['supplier'],
                'price' => (float) $m['price'], 'currency' => $m['currency'], 'date' => Carbon::parse($m['at']), 'comment' => $m['comment'],
                'variant' => self::variantKey(null), 'ref' => ['email', (int) $m['id']]]);
        }
        $prices = $prices->values();

        $from = $prices->min('date');

        return $this->write($prices, 0, $from ? Carbon::parse($from) : now(), now(), $by, PriceExport::KIND_POSITIONS);
    }

    /**
     * Сопроводительный файл к выгрузке списка «Актуализации цен»: по каждой позиции — только
     * предложение, отмеченное «Закупаем здесь» (артикул, название, цена, валюта, поставщик,
     * комментарий). Файл для 1С остаётся как есть; этот — человеку, который будет закупать.
     *
     * @param  Collection<int, QuotePartsOffer>  $offers  действующие предложения позиций списка
     * @return string путь файла на диске выгрузок
     */
    public function writeCompanion(Collection $offers, ?User $by, ?Collection $mail = null, array $draftSkus = []): string
    {
        $mail ??= collect();
        $keys = $offers->map(fn (QuotePartsOffer $o) => SupplierChoiceService::itemKey($o->catalog_item_id, $o->sku));
        $choices = app(SupplierChoiceService::class)->forKeys($keys->merge($mail->pluck('cid'))->filter()->unique()->values()->all());
        $rows = self::companionRows($offers, $choices, $this->names1c($offers->map(fn (QuotePartsOffer $o) => $o->exportKey())->merge($mail->pluck('key'))->filter()->unique()->values()->all()), $mail, $draftSkus);

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Покупаем здесь');
        $sheet->fromArray(self::COMPANION_HEADER, null, 'A1');
        $sheet->getStyle('A1:F1')->getFont()->setBold(true);
        $r = 2;
        foreach ($rows as $row) {
            $sheet->fromArray(array_values($row), null, 'A'.$r, true);
            $r++;
        }
        $last = max(2, $r - 1);
        $sheet->getStyle('C2:C'.$last)->getNumberFormat()->setFormatCode('# ##0.00');
        $sheet->getStyle('F2:F'.$last)->getAlignment()->setWrapText(true);
        foreach (['A' => 12, 'B' => 50, 'C' => 12, 'D' => 8, 'E' => 30, 'F' => 70] as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }
        $sheet->freezePane('A2');
        $sheet->setCellValue('A'.($last + 2), 'Сформировано '.now()->format('d.m.Y H:i').($by ? ' · '.$by->name : '').' · позиций: '.count($rows));

        $disk = config('procurement.price_export.disk', 'local');
        $path = trim(config('procurement.price_export.directory', 'exports/prices'), '/').'/Покупаем здесь '.now()->format('d.m.Y His').'.xlsx';
        $tmp = tempnam(sys_get_temp_dir(), 'pc');
        (new Xlsx($book))->save($tmp);
        Storage::disk($disk)->put($path, (string) file_get_contents($tmp));
        @unlink($tmp);

        return $path;
    }

    /**
     * Строки сопроводительного файла: по позиции — её предложение «Закупаем здесь», если оно среди
     * действующих (отмеченное «Игнорировать» или устаревшее в 1С-файл не идёт — и сюда тоже).
     *
     * @param  Collection<int, QuotePartsOffer>  $offers
     * @param  Collection<int, mixed>  $choices  catalog_item_id => выбор поставщика (SupplierChoiceService)
     * @param  array<string, string>  $names  ключ поставщика => название в 1С
     * @return list<array{sku:string, name:string, price:float, currency:?string, supplier:string, comment:?string}>
     */
    public static function companionRows(Collection $offers, Collection $choices, array $names, ?Collection $mail = null, array $draftSkus = []): array
    {
        $rows = [];
        foreach ($choices as $cid => $c) {
            // Выбрана цена из письма мимо QuoteParts (MailPriceOffers).
            if (($c->source ?? null) === 'email' && ($m = ($mail ?? collect())->first(fn ($m) => (int) $m['id'] === (int) $c->offer_ref && (int) $m['cid'] === (int) $cid)) !== null) {
                $rows[] = ['sku' => (string) $m['sku'], 'name' => (string) ($m['name'] ?? ''), 'price' => (float) $m['price'], 'currency' => $m['currency'],
                    'supplier' => (string) ($names[(string) $m['key']] ?? $m['supplier']), 'comment' => $m['comment']];

                continue;
            }
            if (($c->source ?? null) !== 'quoteparts') {
                continue;
            }
            $o = $offers->first(fn (QuotePartsOffer $o) => (int) $o->id === (int) $c->offer_ref
                && (string) SupplierChoiceService::itemKey($o->catalog_item_id, $o->sku) === (string) $cid);
            // Новая позиция без карточки — под M-артикулом, указанным снабжением.
            $draftSku = $o !== null && $o->catalogItem === null ? ($draftSkus[(string) $o->sku] ?? null) : null;
            if ($o === null || ($o->catalogItem === null && $draftSku === null)) {
                continue;
            }
            $rows[] = [
                'sku' => (string) ($o->catalogItem?->sku ?? $draftSku),
                'name' => (string) ($o->catalogItem?->name ?? $o->product_name ?? ''),
                'price' => (float) $o->exportPrice(),
                'currency' => $o->currency,
                // Цена агента — конкретный поставщик, под которым она ушла в 1С, и через кого он.
                'supplier' => $o->exportSupplierLabel($names[(string) $o->exportKey()] ?? null),
                'comment' => $o->export_comment ?? self::offerComment($o),
            ];
        }
        usort($rows, fn ($a, $b) => strcmp($a['sku'], $b['sku']));

        return $rows;
    }

    /**
     * Цены по заявке (вкладка «Поставщики»): строки готовит RequestSupplierOverview::exportPrices —
     * письма и QuoteParts, по позициям с выбранной ценой.
     *
     * @param  Collection<int, array{cid:int, sku:string, key:?string, fallback:string, price:float, currency:?string, date:Carbon, comment:?string}>  $prices
     */
    public function exportRequestPrices(Collection $prices, string $requestCode, ?User $by): PriceExport
    {
        $from = $prices->min('date');

        return $this->write($prices, 0, $from ? Carbon::parse($from) : now(), now(), $by, PriceExport::KIND_REQUEST, $requestCode);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $prices
     */
    private function write(Collection $prices, int $skipped, Carbon $from, Carbon $to, ?User $by, string $kind, ?string $requestCode = null): PriceExport
    {
        // По списку «Актуализации» и по заявке — одинаково: позиции с выбранной ценой, не период.
        $positions = in_array($kind, [PriceExport::KIND_POSITIONS, PriceExport::KIND_REQUEST], true);
        $keys = $prices->pluck('key')->filter()->unique()->values()->all();
        $names = $this->names1c($keys);
        $codes = app(SupplierOnecCodeService::class);
        $codeByKey = $codes->codesFor($keys, $names);

        // По поставщику, позиции и варианту (оригинал / копия / аналог) — последняя цена периода.
        $latest = $prices->map(function ($p) use ($names, $codeByKey, $codes) {
            $name = $p['key'] !== null ? ($names[$p['key']] ?? $p['fallback']) : $p['fallback'];
            $code = $p['key'] !== null ? ($codeByKey[$p['key']]['code'] ?? null) : $codes->codeForName($p['fallback']);

            return $p + ['name' => $name, 'code' => $code];
        })->sortBy('date')->keyBy(fn ($p) => $p['sku'].'|'.($p['key'] ?? 'name:'.$p['name']).($p['via'] ?? '').'|'.($p['variant'] ?? self::variantKey(null)))->sortBy(fn ($p) => [$p['sku'], $p['name']])->values();

        $choices = app(SupplierChoiceService::class)->forKeys($latest->pluck('cid')->unique()->values()->all());

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Лист1');
        $sheet->fromArray(self::HEADER, null, 'A1');

        $r = 2;
        foreach ($latest as $p) {
            $choice = $choices->get($p['cid']);
            // Выбранное снабжением предложение («Закупаем здесь») — 1 в колонке «Выбор».
            // У поставщика два варианта — 1 только у выбранного предложения.
            // У цены агента ключ строки — конкретный поставщик, а выбирали предложение агента (choice_key).
            $chosen = $choice && $p['key'] !== null && $choice->supplier_key === ($p['choice_key'] ?? $p['key'])
                && (! isset($p['ref']) || $choice->offer_ref === null || ($choice->source === $p['ref'][0] && (int) $choice->offer_ref === $p['ref'][1]));
            $comment = implode('; ', array_filter([
                $p['code'] === null ? 'поставщик '.$p['name'].' (нет кода 1С)' : null,
                $p['comment'] ?? null,
            ]));
            // Без кавычек: в комментарии их не нужно (загрузка в 1С), в т. ч. из текста поставщика.
            $comment = trim((string) preg_replace('/\s{2,}/u', ' ', str_replace(['«', '»', '"', '“', '”', '„'], '', $comment)));
            $sheet->fromArray([$p['sku'], $p['code'], $p['price'], ExcelDate::PHPToExcel($p['date']->copy()->startOfDay()), $p['currency'], $chosen ? 1 : null, $comment !== '' ? $comment : null], null, 'A'.$r, true);
            // Коды — текстом: «00-000523» не должен стать числом.
            $sheet->setCellValueExplicit('B'.$r, (string) $p['code'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $r++;
        }
        $last = max(2, $r - 1);
        // Дата — встроенным форматом даты Excel (код 14): категория «Дата», в русском Excel — 19.10.2026;
        // пользовательский dd.mm.yyyy Excel относит к «(все форматы)», и загрузчик дату не узнаёт.
        $sheet->getStyle('D2:D'.$last)->getNumberFormat()->setBuiltInFormatCode(14);
        $sheet->getStyle('G2:G'.$last)->getAlignment()->setWrapText(true);
        foreach (['A' => 12, 'B' => 14, 'C' => 12, 'D' => 12, 'E' => 8, 'F' => 8, 'G' => 70] as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }
        $sheet->freezePane('A2');

        $noCode = $latest->whereNull('code')->pluck('name')->unique()->values();
        $notes = $book->createSheet();
        $notes->setTitle('Пояснения');
        $notes->fromArray([
            ['Выгрузка новых цен поставщиков', ''],
            $positions
                ? ['Позиции', ($requestCode !== null ? 'Заявка '.$requestCode : 'Список выгрузки «Актуализация цен»').': позиции с выбранным предложением — все действующие цены поставщиков по ним, выбранное — 1 в колонке «Выбор».']
                : ['Период', $from->format('d.m.Y H:i').' – '.$to->format('d.m.Y H:i').' (по дате письма / предложения поставщика)'],
            ['Сформировано', now()->format('d.m.Y H:i').($by ? ' · '.$by->name : '')],
            ['', ''],
            ['Артикул', 'M-артикул позиции. Строка — позиция × поставщик × вариант: последняя цена поставщика по позиции за период, за единицу, в валюте поставщика. Аналог, копия, замена, восстановленное — отдельной строкой: дал поставщик оригинал и копию — две строки; что предложено — в комментарии.'],
            ['Поставщик', 'Код контрагента из справочника 1С УНФ. Нет кода — поставщик не привязан к контрагенту 1С: его название в комментарии, привязать можно в «Выгрузке цен».'],
            ['Выбор', '1 — предложение, выбранное снабжением к закупке («Закупаем здесь»); у остальных поставщиков пусто.'],
            ['Комментарий', 'Что важно знать о предложении: вместо запрошенного (аналог, копия, замена, восстановленное) — с брендом и артикулом; у агента — через кого цена и как он назвал поставщика; минимальная партия и ступени цены, срок поставки, примечание поставщика; для ответов письмом — фрагмент письма с ценой.'],
            $positions
                ? ['Не выгружено', 'Предложения, отмеченные «Игнорировать».']
                : ['Не выгружено', $skipped.' ответ(ов) рассылки с аналогом / копией в тексте — их нужно разобрать по письму.'],
            ['Без кода 1С', $noCode->isEmpty() ? '—' : $noCode->implode(', ')],
            ['Итого', ($r - 2).' строк, '.$latest->pluck('sku')->unique()->count().' артикулов, '.$latest->pluck('name')->unique()->count().' поставщиков'],
        ], null, 'A1');
        $notes->getColumnDimension('A')->setWidth(22);
        $notes->getColumnDimension('B')->setWidth(110);
        $notes->getStyle('B1:B13')->getAlignment()->setWrapText(true);
        $book->setActiveSheetIndex(0);

        $disk = config('procurement.price_export.disk', 'local');
        $path = trim(config('procurement.price_export.directory', 'exports/prices'), '/').'/Цены поставщиков '.match (true) {
            $requestCode !== null => $requestCode.' '.now()->format('d.m.Y His'),
            $positions => 'актуализация '.now()->format('d.m.Y His'),
            default => $from->format('d.m').'-'.$to->format('d.m.Y').' '.now()->format('His'),
        }.'.xlsx';
        $tmp = tempnam(sys_get_temp_dir(), 'px');
        (new Xlsx($book))->save($tmp);
        Storage::disk($disk)->put($path, (string) file_get_contents($tmp));
        @unlink($tmp);

        return PriceExport::create([
            'from_at' => $from,
            'to_at' => $to,
            'rows_count' => $latest->pluck('sku')->unique()->count(),
            'suppliers_count' => $latest->pluck('name')->unique()->count(),
            'skipped_count' => $skipped,
            'file_path' => $path,
            'created_by_user_id' => $by?->id,
            'kind' => $kind,
        ]);
    }
    /**
     * Цены периода из обоих каналов.
     *
     * @return array{0: Collection<int, array{cid:int, sku:string, key:?string, fallback:string, price:float, currency:?string, date:Carbon}>, 1: int}
     */
    public function collect(Carbon $from, Carbon $to): array
    {
        $out = collect();
        $skipped = 0;

        // Ответы на рассылку (письма поставщиков, разобранные парсером).
        $mail = DB::table('supplier_offers as so')
            ->join('supplier_inquiry_items as sii', 'sii.id', '=', 'so.supplier_inquiry_item_id')
            ->join('supplier_inquiries as si', 'si.id', '=', 'sii.supplier_inquiry_id')
            ->leftJoin('request_items as ri', 'ri.id', '=', 'sii.request_item_id')
            ->leftJoin('email_messages as em', 'em.id', '=', 'so.email_message_id')
            ->join('catalog_items as ci', 'ci.id', '=', DB::raw('coalesce(sii.catalog_item_id, ri.catalog_item_id)'))
            ->where('so.outcome', 'quoted')->where('so.price', '>', 0)
            ->whereBetween(DB::raw('coalesce(em.sent_at, so.created_at)'), [$from, $to])
            ->get(['ci.id as cid', 'ci.sku', 'so.price', 'so.currency', 'so.raw_quote', 'so.valid_until_text', 'si.supplier_email', 'si.supplier_name', DB::raw('coalesce(em.sent_at, so.created_at) as at')]);
        $keys = SupplierChoiceService::keysByEmail($mail->pluck('supplier_email'));
        foreach ($mail as $m) {
            if (preg_match(self::DEVIATION_WORDS, (string) $m->raw_quote)) {
                $skipped++;

                continue;
            }
            $out->push([
                'cid' => (int) $m->cid, 'sku' => (string) $m->sku,
                'key' => $keys[mb_strtolower(trim((string) $m->supplier_email))] ?? null,
                'fallback' => (string) ($m->supplier_name ?: $m->supplier_email),
                'price' => (float) $m->price, 'currency' => $m->currency ?: 'RUB',
                'date' => Carbon::parse($m->at),
                'comment' => self::mailComment($m->valid_until_text, $m->raw_quote),
            ]);
        }

        // QuoteParts: оригинал и отклонение (копия, аналог, замена — своей строкой с пометкой в комментарии, 23.11.2026).
        // «Игнорировать» — не выгружаем.
        $qp = QuotePartsOffer::query()->with('catalogItem:id,sku')->whereNotNull('catalog_item_id')->where('price', '>', 0)
            ->where(fn ($q) => $q->whereBetween('remote_updated_at', [$from, $to])->orWhereBetween('reviewed_at', [$from, $to])
                // Внесённая вручную цена бывает с датой задним числом, перенесённая — старше переноса: в период — по дню ввода и переноса.
                ->orWhereBetween('moved_at', [$from, $to])
                ->orWhere(fn ($w) => $w->whereNotNull('entered_by_user_id')->whereBetween('created_at', [$from, $to])))
            // Внесли по ошибке и убрали или заменили — это не слова поставщика, в 1С не идёт.
            ->where(fn ($q) => $q->whereNull('entered_by_user_id')->orWhere(fn ($w) => $w->where('superseded', false)->where('status', '!=', QuotePartsOffer::STATUS_WITHDRAWN)))
            ->get();
        foreach ($qp as $o) {
            if ($o->ignored_at !== null || $o->catalogItem === null) {
                continue;
            }
            $out->push(self::quotePartsPrice($o));
        }

        return [$out, $skipped];
    }

    /**
     * Строка выгрузки по предложению QuoteParts.
     *
     * @return array{cid:int, sku:string, key:?string, fallback:string, price:float, currency:?string, date:Carbon, comment:?string}
     */
    private static function quotePartsPrice(QuotePartsOffer $o, array $draftSkus = []): array
    {
        return [
            // Новая позиция без карточки: ключ — код T-…, артикул в файле — указанный снабжением M-артикул.
            'cid' => $o->catalog_item_id !== null ? (int) $o->catalog_item_id : (string) $o->sku,
            'sku' => (string) ($o->catalogItem?->sku ?? $draftSkus[(string) $o->sku]),
            // Цена агента — под кодом конкретного поставщика, если его указали (AgentSupplierService).
            'key' => $o->exportKey(), 'fallback' => (string) ($o->hasConcreteSupplier() ? $o->export_supplier_name : ($o->supplier_name ?: $o->supplier_key)),
            'choice_key' => $o->supplier_key, 'via' => self::viaAgent($o),
            // Цена нашей единицы: снабжение пересчитало (за 1 ступень → комплект на 10), иначе цена поставщика.
            'price' => (float) $o->exportPrice(), 'currency' => $o->currency,
            'date' => Carbon::parse($o->remote_updated_at ?? $o->created_at),
            // Поправленный снабжением комментарий — как есть, иначе собранный.
            'comment' => $o->export_comment ?? self::offerComment($o),
            'variant' => self::variantKey($o),
            'ref' => ['quoteparts', (int) $o->id],
        ];
    }

    /**
     * Комментарий к предложению QuoteParts: не оригинал (что именно), мин. партия и ступени
     * цены, срок поставки, примечание поставщика (срок действия цены — нет). Null — сказать нечего.
     */
    public static function offerComment(QuotePartsOffer $o): ?string
    {
        $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', ' '), '0'), ',');
        $parts = [];
        // Пересчёт снабжения на нашу единицу — первым делом: в файле цена уже наша, а поставщик дал другую.
        // Иначе — цена не за единицу по словам поставщика (канат Драко M24638: 32 355 руб за кусок 135 м).
        // Цена вручную — главнее всего: в файле она, поставщик назвал другую (UniSystem M16131, 20.11.2026).
        if (($manual = $o->manualPriceNote()) !== null) {
            $parts[] = $manual;
        } elseif (($conv = $o->unitConversionNote()) !== null) {
            $parts[] = $conv;
        } elseif (($for = $o->priceForNote()) !== null) {
            $parts[] = $for;
        }
        // Поставщик работает с НДС, а цену назвал без него — в файле она с НДС.
        if (($vat = $o->vatNote()) !== null) {
            $parts[] = $vat;
        }
        // Базис поставки: EXW — доставка и пошлина сверху цены (OTI «EXW Europe», 17.11.2026).
        if (trim((string) $o->incoterm) !== '') {
            $parts[] = 'условия '.trim($o->incoterm.' '.$o->incoterm_place);
        }
        // Цена агента: через кого она (контрагент в 1С — конкретный поставщик) и как агент его назвал.
        if ($o->hasConcreteSupplier()) {
            $parts[] = 'через агента '.($o->supplier_name ?: $o->supplier_key);
        }
        if (trim((string) $o->origin_supplier) !== '') {
            $parts[] = 'поставщик '.trim((string) $o->origin_supplier);
        }
        if (($o->kind ?? 'original') !== 'original') {
            $parts[] = self::deviationNote($o);
        }
        // Перенесено с другой позиции: на что поставщик это предложил (24.12.2026).
        if (($moved = $o->movedNote()) !== null) {
            $parts[] = $moved;
        }
        // Внесено вручную: откуда цена (сайт поставщика, запрос мимо QuoteParts, дана ранее).
        if ($o->isEntered()) {
            $parts[] = 'цена '.(QuotePartsOffer::ENTERED_SOURCES[$o->source_type] ?? 'внесена вручную');
        }
        // Как поставщик называет товар (11.11.2026) — если его ещё нет в описании отклонения (у аналога, копии,
        // замены это название товара поставщика).
        $description = trim((string) $o->description);
        if (! QuotePartsOffer::isBlank($description) && ! (($o->kind ?? 'original') !== 'original' && str_contains(self::deviationNote($o), $description))) {
            $parts[] = 'наименование поставщика: '.$description;
        }
        $tiers = collect((array) ($o->tiers ?? []))->filter(fn ($t) => isset($t['price']))->sortBy(fn ($t) => (float) ($t['min_qty'] ?? 1))->values();
        $first = (float) ($tiers->first()['min_qty'] ?? 1);
        if ($first > 1) {
            $parts[] = 'мин. партия '.$num($first);
        }
        if ($tiers->count() > 1) {
            $parts[] = 'цена по партиям: '.$tiers->map(fn ($t) => 'от '.$num($t['min_qty'] ?? 1).' — '.$num((float) $t['price'] * $o->vatFactor()))->implode('; ');
        }
        if ($o->lead_time_days !== null) {
            $parts[] = 'срок поставки '.(int) $o->lead_time_days.' дн.';
        }
        // Примечание поставщика — если его ещё нет в описании отклонения.
        $note = $o->noteForExport();
        if (! QuotePartsOffer::isBlank($note) && ! (($o->kind ?? 'original') !== 'original' && str_contains(self::deviationNote($o), $note))) {
            $parts[] = $note;
        }

        return $parts === [] ? null : mb_substr(implode('; ', $parts), 0, 1000);
    }

    /** Ответ письмом предлагает не оригинал (аналог, копию, совместимое…) — в выгрузку периода такая цена не идёт. */
    public static function isDeviation(string $quote): bool
    {
        return (bool) preg_match(self::DEVIATION_WORDS, $quote);
    }

    /** Комментарий к ответу письмом: фрагмент письма с ценой (срок действия цены — нет). */
    public static function mailComment(?string $validUntil, ?string $quote): ?string
    {
        $parts = [];
        $quote = trim((string) preg_replace('/\s+/u', ' ', (string) $quote));
        // Срок действия цены в комментарий не пишем (решение 21.10): в 1С он не нужен.
        if ($quote !== '') {
            $parts[] = mb_substr($quote, 0, 300);
        }

        return $parts === [] ? null : implode('; ', $parts);
    }

    /** Чья цена у агента — чтобы его поставщики и прямая цена того же поставщика не слились в одну строку; не агент — пусто. */
    private static function viaAgent(QuotePartsOffer $o): string
    {
        return $o->hasConcreteSupplier() || trim((string) $o->origin_supplier) !== ''
            ? '|via:'.$o->supplier_key.':'.mb_strtolower(trim((string) $o->origin_supplier)) : '';
    }

    /**
     * Вариант предложения: оригинал — один, отклонение — вид + бренд + артикул («копия|ksd|kc0229»). Разные варианты
     * поставщика — разные строки выгрузки (23.11.2026); null — цена из письма (как оригинал).
     */
    public static function variantKey(?QuotePartsOffer $o): string
    {
        if ($o === null || ($o->kind ?? 'original') === 'original') {
            return 'original';
        }

        return $o->kind.'|'.mb_strtolower(trim((string) $o->brand)).'|'.preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $o->part_number));
    }

    /**
     * «Аналог (другой производитель, не оригинал): бренд Fermator, артикул FR-60, наименование Roller 60 mm —
     * комментарий поставщика» — что вместо запрошенного, по полям. Заглушки («нет», «无») — «без бренда», «без своего
     * артикула» у аналога и копии (YuanQi, M18101, 07.12.2026: было «копия (не оригинал): нет нет, нет нет»).
     */
    public static function deviationNote(QuotePartsOffer $o): string
    {
        $foreign = in_array($o->kind, ['analog', 'copy'], true);
        $what = [];
        if (! QuotePartsOffer::isBlank($o->brand)) {
            $what[] = 'бренд '.trim((string) $o->brand);
        } elseif ($foreign) {
            $what[] = 'без бренда';
        }
        if (! QuotePartsOffer::isBlank($o->part_number)) {
            $what[] = 'артикул '.trim((string) $o->part_number);
        } elseif ($foreign) {
            $what[] = 'без своего артикула';
        }
        if (! QuotePartsOffer::isBlank($o->product_name)) {
            $what[] = 'наименование '.trim((string) $o->product_name);
        }
        $hint = QuotePartsOffer::kindHint($o->kind);
        $note = QuotePartsOffer::isBlank($o->noteForExport()) ? '' : $o->noteForExport();

        return mb_substr(QuotePartsOffer::kindLabel($o->kind).($hint ? ' ('.$hint.')' : '').($what !== [] ? ': '.implode(', ', $what) : '')
            .($note !== '' ? ' — '.$note : ''), 0, 500);
    }

    /**
     * Названия поставщиков, как в 1С: по закупкам его адресов (самое частое), иначе из справочника.
     *
     * @param  list<string>  $keys  org:{id} / sup:{id} / email:{адрес}
     * @return array<string, string>
     */
    public function names1c(array $keys): array
    {
        $out = [];
        $resolver = app(\App\Services\Supplier\SupplierKeys::class);
        foreach ($keys as $key) {
            if (str_starts_with($key, 'email:')) {
                $out[$key] = substr($key, 6);

                continue;
            }
            $org = $resolver->organization($key);
            if ($org?->onec_name) {
                $out[$key] = $org->onec_name;

                continue;
            }
            $supplierIds = $resolver->suppliers($key)->pluck('id')->all();
            $name = $supplierIds === [] ? null : DB::table('catalog_supplier_prices')->whereIn('supplier_id', $supplierIds)
                ->selectRaw('supplier_name_1c, count(*) c')->groupBy('supplier_name_1c')->orderByDesc('c')->value('supplier_name_1c');
            $name ??= $resolver->names([$key])->get($key);
            if ($name) {
                $out[$key] = $name;
            }
        }

        return $out;
    }
}
