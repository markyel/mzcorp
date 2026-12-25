<?php

namespace App\Livewire\QuoteParts;

use App\Livewire\Concerns\FiltersByRfqAuthor;
use App\Models\CatalogItem;
use App\Models\PricePosition;
use App\Models\QuotePartsOffer;
use App\Models\QuotePartsRfq;
use App\Services\Iqot\IqotCurrencyConverter;
use App\Services\Procurement\SupplierChoiceService;
use App\Services\QuoteParts\AgentSupplierService;
use App\Services\QuoteParts\HandmadeOfferService;
use App\Services\QuoteParts\PriceActualizationService;
use App\Services\QuoteParts\PriceRefreshReadiness;
use App\Services\QuoteParts\QuotePartsPriceService;
use App\Services\QuoteParts\QuotePartsRfqService;
use App\Services\QuoteParts\RfqDigestStore;
use App\Services\QuoteParts\SupplierVatService;
use Illuminate\Support\Collection;
use App\Services\QuoteParts\OfferClarifications;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

/**
 * Вкладка «Актуализация цен» раздела QuoteParts: свежие предложения поставщиков из QuoteParts
 * (форма и письмо по запросу, кабинет, прайс) рядом с ценами каталога — закупочной и продажной.
 *
 * Позиция — главная единица, предложения — её строки. Разделы: «Новое предложение по
 * обработанной позиции» (сбор цен завершён, а предложение пришло), «Готово к актуализации»
 * (PriceRefreshReadiness), «Ждём ответа и отказы». Выбор поставщика, список выгрузки 1С,
 * выгрузка и завершение сбора цен — PriceActualizationService. Позицию можно раскрыть — полная
 * карточка каталога.
 */
class PriceOffers extends Component
{
    use FiltersByRfqAuthor;

    public const DAYS = [3, 7, 30, 90];

    /** Во сколько раз цена может отличаться от последней закупки без метки «проверьте единицу». */
    public const UNIT_CHECK_RATIO = 5;

    /** Оформление одно — позиция и её предложения; «по запросам» — тот же список, упорядоченный по заявкам. */
    public const VIEWS = ['item' => 'По позициям', 'request' => 'По запросам'];

    /** Фильтр «Готово к актуализации» по решению. */
    public const DECISIONS = ['all' => 'Все', 'open' => 'Без решения', 'buy' => 'Закупаем', 'ignore' => 'Игнор'];

    #[Url(as: 'pd', except: 7)]
    public int $days = 7;

    #[Url(as: 'pv', except: 'item')]
    public string $view = 'item';

    #[Url(as: 'pf', except: 'all')]
    public string $decision = 'all';

    /** Сколько позиций раздела рисуем сразу (остальные — «Показать ещё»): все 774 давали 16 МБ HTML и 6–7 с (30.11.2026). */
    public const PAGE = 40;

    /** @var array<string, int> раздел => сколько позиций показано */
    public array $shown = [];

    public function showMore(string $section): void
    {
        $this->shown[$section] = ($this->shown[$section] ?? self::PAGE) + self::PAGE;
    }

    /** Поиск вкладки: артикул, позиция, поставщик, заявка, QP. */
    #[Url(as: 'pq', except: '')]
    public string $q = '';

    /** Итог последнего действия выгрузки — в нижней панели. */
    public ?string $exportNote = null;

    /** Выгрузка, чей сопроводительный файл («Покупаем здесь») можно скачать из нижней панели. */
    public ?int $companionExportId = null;

    /** Показывать и заменённые / истёкшие предложения. */
    #[Url(as: 'pa', except: false)]
    public bool $withStale = false;

    /**
     * «в т.ч. где никто не ответил» (до 02.12.2026 — «в т.ч. без ответов»: путали с «где ждём ответа»): в «Ждём ответа и отказы» — и запрошенные позиции, где не ответил никто.
     * Включён по умолчанию (решение заказчика 29.10.2026); снятая галочка — `pu=false` в адресе.
     */
    #[Url(as: 'pu', except: true)]
    public bool $withUnanswered = true;

    /**
     * «Скрыть с актуальной ценой»: в «Готово к актуализации» — без позиций, чья цена в каталоге 1С уже актуальна. Работы
     * по ним нет, а очередь они забивали: 02.12.2026 — 770 из 888. Включён по умолчанию; снятая галочка — `ph=false`.
     */
    #[Url(as: 'ph', except: true)]
    public bool $hideActual = true;

    /**
     * «Только к переносу в 1С»: на экране — только то, что снабжение переносит в 1С: «Готово к актуализации» без
     * решения или с выбранным поставщиком (без ждущих ответа на уточнение и игнора) и «Новое предложение»; раздела
     * «Ждём ответа и отказы» нет (заказчик, 02.12.2026: «основную часть занимают отказы и те, по которым ещё ждём»).
     */
    #[Url(as: 'pt', except: false)]
    public bool $toTransfer = false;


    /** @var list<int> раскрытые карточки позиций каталога */
    public array $openItems = [];

    /** Текст письма без цитаты и подписи — коротко, для переписки на месте. */
    public static function mailExcerpt(\App\Models\EmailMessage $m): string
    {
        $cleaner = app(\App\Services\Mail\EmailTextCleanerService::class);
        $text = trim((string) $m->body_plain) !== '' ? (string) $m->body_plain : $cleaner->htmlToText((string) $m->body_html);
        $text = $cleaner->removeSignature($cleaner->cutQuotedReplyTail($text));

        return \Illuminate\Support\Str::limit(trim((string) preg_replace("/\n{3,}/", "\n\n", $text)), 1200);
    }

    /** «Закупаем здесь»: это предложение — закупочное для позиции (выбор снабжения, идёт в выгрузку 1С). Другое выбранное снимается. */
    /**
     * Карточка заявки → «Поставщики» (SupplierDispatchPanel): только позиции этой заявки, тем же блоком позиции, что в
     * разделе, — без окна дней, фильтров и «моей выгрузки» (в заявке выгружает её нижняя полоса). Единый вид
     * предложений поставщиков (решение заказчика 19.11.2026).
     */
    #[\Livewire\Attributes\Locked]
    public ?int $requestId = null;

    public function mount(): void
    {
        // В карточке заявки фильтра «Чьи запросы» нет — и в её адресе не должно появляться «?au=…».
        if ($this->requestId !== null) {
            $this->author = '';
        }
    }

    /** @return array<string, int> артикул позиции заявки (M-… или код новой T-…) => её порядок */
    #[Computed]
    public function requestSkus(): array
    {
        if ($this->requestId === null) {
            return [];
        }
        $out = [];
        $items = \App\Models\RequestItem::query()->where('request_id', $this->requestId)->where('is_active', true)
            ->with('catalogItem:id,sku')->orderBy('position')->orderBy('id')->get();
        // И M-артикул, и код новой позиции T-…: запрос в QuoteParts мог уйти до привязки к каталогу, предложения — под
        // T-кодом (M-2026-19167: T-IWQJJI, позже карточка M34839).
        foreach ($items as $i => $item) {
            foreach ([(string) $item->catalogItem?->sku, (string) $item->quoteparts_code] as $sku) {
                if ($sku !== '' && ! isset($out[$sku])) {
                    $out[$sku] = $i;
                }
            }
        }
        // И прежние карточки позиций: цены, спрошенные до отвязки или перепривязки позиции (MZ2026-02256: M15823).
        $order = $items->values()->pluck('id')->flip();
        foreach (\App\Services\Procurement\RequestSupplierOverview::previousSkus($items) as $sku => $itemId) {
            $out[$sku] ??= (int) ($order[$itemId] ?? count($out));
        }

        return $out;
    }

    /** @return array<string, int> прежняя карточка позиции заявки (верхним регистром) => номер позиции; вне заявки — пусто */
    #[Computed]
    public function requestPreviousSkus(): array
    {
        if ($this->requestId === null) {
            return [];
        }
        $items = \App\Models\RequestItem::query()->where('request_id', $this->requestId)->where('is_active', true)->with('catalogItem:id,sku')->get();
        $pos = $items->pluck('position', 'id');

        return array_map(fn ($id) => (int) $pos[$id], \App\Services\Procurement\RequestSupplierOverview::previousSkus($items));
    }

    /** @return array<string, array{sku: string, cid: int}> код новой позиции T-… => её M-артикул и карточка каталога (позиция заявки с обоими) */
    #[Computed]
    public function requestAliases(): array
    {
        if ($this->requestId === null) {
            return [];
        }

        return \App\Models\RequestItem::query()->where('request_id', $this->requestId)->where('is_active', true)
            ->whereNotNull('quoteparts_code')->whereNotNull('catalog_item_id')->with('catalogItem:id,sku')->get()
            ->filter(fn ($it) => $it->catalogItem?->sku && $it->catalogItem->sku !== $it->quoteparts_code)
            ->mapWithKeys(fn ($it) => [(string) $it->quoteparts_code => ['sku' => (string) $it->catalogItem->sku, 'cid' => (int) $it->catalog_item_id]])->all();
    }

    /**
     * Позиции заявки с предложениями, отказами, ожиданием и ценами из писем — за всё время (не за период раздела).
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function cardItems(): Collection
    {
        $order = $this->requestSkus;
        if ($order === []) {
            return collect();
        }
        $skus = array_map('strval', array_keys($order));
        $rows = $this->query()->whereIn('sku', $skus)->get()->pipe(fn (Collection $offers) => self::rowsOf($offers));
        $declines = $this->allDeclines->whereIn('sku', $skus)->values();
        $pending = $this->allPending->concat($this->lingering)->whereIn('sku', $skus)->values();
        $seen = array_merge($rows->pluck('sku')->all(), $declines->pluck('sku')->all(), $pending->pluck('sku')->all());
        $mailSeeds = $this->mailOnlySeeds(\Illuminate\Support\Carbon::createFromTimestamp(0))
            ->filter(fn ($r) => in_array($r['sku'], $skus, true) && ! in_array($r['sku'], $seen, true));
        // Единственное предложение перенесли на другую позицию — позиция заявки остаётся, со строкой «перенесено».
        $mailSeeds = $mailSeeds->merge($this->movedOut->filter(fn ($r) => in_array($r['sku'], $skus, true) && ! in_array($r['sku'], $seen, true)));

        // Одна позиция — один блок: строки под T-кодом (спросили до привязки к каталогу) — под её M-артикулом.
        $aliases = $this->requestAliases;
        $toM = fn (Collection $c) => $aliases === [] ? $c : $c->map(fn ($r) => isset($aliases[$r['sku']])
            ? array_merge($r, ['sku' => $aliases[$r['sku']]['sku'], 'cid' => $r['cid'] ?? $aliases[$r['sku']]['cid']]) : $r)->values();
        $back = collect($aliases)->mapWithKeys(fn ($m, $t) => [$m['sku'] => $t])->all();

        return $this->itemsFrom($toM($rows), $toM($declines), $toM($pending->merge($mailSeeds)), $back)
            ->sortBy(fn ($it) => $order[$it['sku']] ?? PHP_INT_MAX)->values();
    }

    /** Раздел позиции в карточке заявки — как в «Актуализации цен»: new / closed / ready / wait (цвет шапки, кнопки). */
    public function cardSection(array $it): string
    {
        $pos = $this->positionOf((string) $it['sku']);
        if ($pos?->closed_at) {
            return $it['offers']->contains(fn ($r) => $r['created'] && $r['created']->gt($pos->closed_at) && ! isset($this->repeatOfferIds[$r['id']])) ? 'new' : 'closed';
        }
        $st = $this->readiness[$it['sku']] ?? null;
        if ($st === null && isset($this->handmade[$it['sku']])) {
            return 'ready';
        }

        return $st !== null && app(PriceRefreshReadiness::class)->isReady($st) ? 'ready' : 'wait';
    }

    public function choose(int $offerId, PriceActualizationService $service): void
    {
        $o = QuotePartsOffer::query()->findOrFail($offerId);
        try {
            $service->choose($o, auth()->user());
        } catch (\DomainException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());

            return;
        }
        $this->exportNote = null;
        $this->forget();
    }

    /** «Закупаем здесь» по цене из письма мимо QuoteParts (MailPriceOffers). */
    public function chooseMail(string $sku, int $mailOfferId, PriceActualizationService $service): void
    {
        $row = ($this->mailBySku[$sku]['offers'] ?? collect())->firstWhere('id', $mailOfferId);
        if ($row === null) {
            return;
        }
        $service->chooseMail($row, auth()->user());
        $this->exportNote = null;
        $this->forget();
    }

    /** «+ В выгрузку»: позиция с выбранным предложением — в список выгрузки 1С. */
    public function addToExport(string $sku, PriceActualizationService $service): void
    {
        $it = $this->screenItems()->firstWhere('sku', $sku);
        if ($it === null || ! ($it['ckey'] ?? $it['cid'])) {
            return;
        }
        try {
            $from = $service->add($sku, $it['cid'] ? (int) $it['cid'] : null, self::liveOffers($it), auth()->user(), ($it['mail'] ?? collect())->pluck('id')->all());
        } catch (\DomainException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());

            return;
        }
        if ($from !== null) {
            $this->dispatch('toast', type: 'success', message: $sku.' была в выгрузке у '.$from.' — теперь в вашей.');
        }
        $this->exportNote = null;
        $this->forget();
    }

    public function removeFromExport(string $sku, PriceActualizationService $service): void
    {
        $service->remove($sku, auth()->user());
        $this->exportNote = null;
        $this->forget();
    }

    /** «+ Добавить все с выбранным поставщиком» — кроме позиций в чужих списках. */
    public function addAllChosen(PriceActualizationService $service): void
    {
        foreach ($this->bar['addable'] as $it) {
            $service->add($it['sku'], $it['cid'] ? (int) $it['cid'] : null, self::liveOffers($it), auth()->user(), ($it['mail'] ?? collect())->pluck('id')->all());
        }
        $this->exportNote = null;
        $this->forget();
    }

    /**
     * «Выгрузить в 1С» — свой список, сколько угодно раз: позиции остаются на экране, сбор цен
     * продолжается. «Выгрузить и завершить сбор цен» — свой список, и позиции уходят с экрана: работа
     * по ним закончена до нового предложения. Позиции, которые добавили коллеги, сюда не попадают.
     * Скачиваются два файла: для загрузки в 1С и сопроводительный (что покупаем и у кого).
     *
     * $ask — сначала спросить конкретных поставщиков за ценами агентов (окно ExportSuppliers): оно подтверждает и зовёт
     * выгрузку снова. Страница, открытая до 24.12.2026, окна не знает и выгружает как прежде.
     */
    public function exportList(bool $finish, bool $ask = false)
    {
        $service = app(PriceActualizationService::class);
        $list = $service->listOf(auth()->user());
        if ($list->isEmpty() || ($ask && $this->askAgentSuppliers($list, $finish, $service))) {
            return null;
        }

        return $this->exportPositions($list, $finish, $service, $finish
            ? 'Завершено: '.$list->count().' поз. выгружено и убрано с экрана. Вернутся, если придёт новое предложение.'
            : 'Выгружено в 1С: '.$list->count().' поз. Сбор цен по ним продолжается.');
    }

    /** В выгрузке есть цены агентов без указанного поставщика — открыть окно «Поставщик для 1С» вместо выгрузки. */
    private function askAgentSuppliers(Collection $positions, bool $finish, PriceActualizationService $service): bool
    {
        $ids = PriceRequest::canSend() ? $service->agentOffersToAsk($positions) : [];
        if ($ids === []) {
            return false;
        }
        $this->dispatch('qp-export-suppliers', offerIds: $ids, finish: $finish);

        return true;
    }

    /** @return list<string> ключи поставщиков-агентов: у их цен — «поставщик для 1С» */
    #[Computed]
    public function agentKeys(): array
    {
        return app(AgentSupplierService::class)->agentKeys();
    }

    /** «+ НДС в 1С» у цены без НДС: прибавлять НДС к ценам этого поставщика при выгрузке (решение — о поставщике, не о цене). */
    public function setVatOnExport(int $offerId, bool $on, SupplierVatService $service): void
    {
        abort_unless(PriceRequest::canSend(), 403);
        $offer = QuotePartsOffer::query()->findOrFail($offerId);
        try {
            $n = $service->set((string) $offer->supplier_key, $on, auth()->user());
        } catch (\DomainException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());

            return;
        }
        $this->exportNote = null;
        $this->forget();
        $this->dispatch('toast', type: 'success', message: ($offer->supplier_name ?: $offer->supplier_key).': '
            .($on ? 'к ценам без НДС прибавляем НДС' : 'НДС больше не прибавляем').'. Пересчитано предложений: '.$n.'.');
    }

    /**
     * Карточка заявки: можно ли выгружать в 1С и завершать сбор цен — то же право, что у запроса поставщикам
     * (SupplierDispatchPanel::canDispatch), передаётся из карточки.
     */
    #[\Livewire\Attributes\Locked]
    public bool $canExport = false;

    /**
     * Нижняя полоса карточки заявки — та же, что в «Актуализации цен», и выгружает тем же путём (все цены позиции,
     * выбранная — «закупаем здесь», сопроводительный файл). Отличие одно: списка «+ В выгрузку» в карточке нет —
     * выгружаются позиции заявки с выбранным поставщиком. Прежде у карточки была своя полоса со своей выгрузкой: она
     * знала только запросы этой заявки, и выбор на письме по другой заявке в неё не попадал (MZ2026-03291, 02.12.2026).
     *
     * «Выгрузить» и «Завершить» — только у позиций, где это ещё не сделано (25.12.2026): прежде красная «Выгрузить и
     * завершить сбор цен» горела и после выгрузки, а повторное нажатие писало второе закупочное решение.
     *
     * @return array{chosen: Collection<int, array<string, mixed>>, export: Collection<int, array<string, mixed>>, finish: Collection<int, array<string, mixed>>, exported_at: ?\Illuminate\Support\Carbon, idle: bool, total: int, sum: float}
     */
    #[Computed]
    public function cardBar(): array
    {
        $items = $this->cardItems;
        $choices = app(SupplierChoiceService::class)->forKeys($items->map(fn ($it) => $it['ckey'] ?? $it['cid'])->filter()->unique()->values()->all());
        $picked = function (array $it) use ($choices) {
            $c = ($key = $it['ckey'] ?? $it['cid']) ? $choices->get($key) : null;

            return $c !== null && (($c->source === 'quoteparts' && $it['offers']->contains('id', (int) $c->offer_ref))
                || ($c->source === 'email' && ($it['mail'] ?? collect())->contains('id', (int) $c->offer_ref))) ? $c : null;
        };
        $chosen = $items->filter(fn ($it) => $picked($it) !== null)->values();

        return [
            'chosen' => $chosen,
            'export' => $chosen->filter(fn ($it) => $this->cardWork($it)['export'])->values(),
            'finish' => $chosen->filter(fn ($it) => $this->cardWork($it)['finish'])->values(),
            'exported_at' => $chosen->map(fn ($it) => $this->positionOf((string) $it['sku'])?->exported_at)->filter()->max(),
            // Ничего не выбрано и выбирать не ждут: сбор цен по всем позициям завершён.
            'idle' => $chosen->isEmpty() && $items->every(fn ($it) => $this->cardSection($it) === 'closed'),
            'total' => $items->count(),
            'sum' => (float) $chosen->sum(function ($it) use ($picked) {
                $c = $picked($it);
                $rub = IqotCurrencyConverter::toRub($c->price !== null ? (float) $c->price : null, $c->currency);

                return $rub['known'] ? (float) $rub['rub'] : 0.0;
            }),
        ];
    }

    /**
     * Что по позиции заявки с выбранным поставщиком ещё не сделано: export — цена не выгружена (или после выгрузки сменили
     * выбор — exported_at снят, пришло новое предложение), finish — сбор цен не завершён.
     *
     * @return array{export: bool, finish: bool}
     */
    private function cardWork(array $it): array
    {
        $at = $this->positionOf((string) $it['sku'])?->exported_at;
        if ($this->cardSection($it) === 'closed') {
            return ['export' => $at === null, 'finish' => false];
        }

        return [
            // Новую позицию без карточки каталога завершает только выгрузка (finishCard — по карточкам).
            'export' => $at === null || ! $it['cid'] || $it['offers']->contains(fn ($r) => $r['created'] && $r['created']->gt($at)),
            'finish' => true,
        ];
    }

    /**
     * Карточка заявки: предложения каждой позиции свёрнуты (25.12.2026, пожелание заказчика — компактный вид), в шапке — что
     * важно знать, не раскрывая: у кого закупаем или самая низкая цена, есть ли фото, цена на проверке, кого не спросили.
     *
     * @param  int|string|null  $chosen  выбор позиции — stateOf()
     * @return array{chosen: bool, price: ?array{supplier: string, price: float, currency: ?string, kind: ?string}, cheaper: ?array{supplier: string, price: float, currency: ?string, kind: ?string}, photos: bool, doubtful: bool, gaps: bool}
     */
    public function cardSummary(array $it, int|string|null $chosen): array
    {
        $live = $it['offers']->reject(fn ($r) => $r['stale'] || $r['ignored']);
        $priced = $live->concat(($it['mail'] ?? collect())->map(fn ($m) => ['id' => 'm'.$m['id'], 'kind' => $m['deviation'] ? 'deviation' : 'original'] + $m))
            ->filter(fn ($r) => $r['price'] !== null);
        // Как «лучшее» в раскрытой позиции: сначала оригиналы, копия или аналог — когда других цен нет.
        $originals = $priced->filter(fn ($r) => $r['kind'] === 'original');
        $row = $chosen !== null
            ? $it['offers']->concat($priced)->firstWhere('id', $chosen)
            : ($originals->isNotEmpty() ? $originals : $priced)->sortBy(fn ($r) => $r['rub'] ?? INF)->first();
        $lowest = $priced->sortBy(fn ($r) => $r['rub'] ?? INF)->first();
        $price = fn (?array $r) => $r === null || $r['price'] === null ? null : ['supplier' => (string) $r['supplier'], 'price' => (float) $r['price'], 'currency' => $r['currency'],
            'kind' => match ($r['kind']) {
                'original' => null,
                'deviation' => 'не оригинал?',
                default => mb_strtolower(QuotePartsOffer::kindLabel($r['kind'])),
            }];
        $sku = (string) $it['sku'];
        $doubtful = collect($it['waiting'] ?? [])->contains(fn ($w) => ! empty($this->pendingOf($sku, (string) $w)['candidates']))
            || collect($this->answeredCandidates)->keys()->contains(fn ($k) => str_starts_with((string) $k, $sku.'|'));

        return [
            'chosen' => $chosen !== null && $row !== null,
            'price' => $price($row),
            // Есть копия или аналог дешевле самого дешёвого оригинала — называем и её.
            'cheaper' => $chosen === null && $lowest !== null && $lowest['id'] !== $row['id'] ? $price($lowest) : null,
            'photos' => $live->contains(fn ($r) => $r['photos'] !== []),
            'doubtful' => $doubtful,
            'gaps' => ($it['group_gaps'] ?? []) !== [],
        ];
    }

    /**
     * «Выгрузить в 1С» / «Выгрузить и завершить сбор цен» из карточки заявки — позиции с выбором, где это ещё не сделано.
     * Всё уже выгружено — «Выгрузить ещё раз» отдаёт файл по всем выбранным.
     */
    public function exportCard(bool $finish, bool $ask = false)
    {
        $service = app(PriceActualizationService::class);
        abort_unless($this->requestId !== null && $this->canExport, 403);
        $bar = $this->cardBar;
        $todo = $finish ? $bar['chosen']->filter(fn ($it) => in_array(true, $this->cardWork($it), true))->values() : $bar['export'];
        if ($finish && $todo->isEmpty() && $bar['chosen']->isNotEmpty()) {
            $this->dispatch('toast', type: 'success', message: 'Уже выгружено в 1С, сбор цен завершён.');

            return null;
        }
        $positions = ($todo->isEmpty() ? $bar['chosen'] : $todo)->map(fn ($it) => PricePosition::query()->firstOrCreate(['sku' => (string) $it['sku']], ['catalog_item_id' => $it['cid'] ?: null]))->values();
        if ($positions->isEmpty()) {
            $this->dispatch('toast', type: 'error', message: 'Нет позиций с выбранным поставщиком — нажмите «Закупаем здесь» у предложения позиции.');

            return null;
        }
        if ($ask && $this->askAgentSuppliers($positions, $finish, $service)) {
            return null;
        }

        return $this->exportPositions($positions, $finish, $service, $finish
            ? 'Выгружено в 1С и сбор цен завершён: '.$positions->count().' поз. Уйдут из «Актуализации цен», вернутся с новым предложением.'
            : 'Выгружено в 1С: '.$positions->count().' поз.'.($bar['finish']->isNotEmpty() ? ' Сбор цен по ним продолжается.' : ''));
    }

    /** «Завершить сбор цен» из карточки без выгрузки: позиции заявки с выбором уходят из «Актуализации цен». */
    public function finishCard(PriceActualizationService $service): void
    {
        abort_unless($this->requestId !== null && $this->canExport, 403);
        $map = $this->cardBar['finish']->filter(fn ($it) => $it['cid'])->mapWithKeys(fn ($it) => [(int) $it['cid'] => (string) $it['sku']])->all();
        if ($map === []) {
            return;
        }
        $n = $service->finish($map, auth()->user());
        $this->exportNote = 'Сбор цен завершён: '.$n.' поз. Уйдут из «Актуализации цен», вернутся с новым предложением.';
        $this->forget();
    }

    /** Выгрузка позиций в 1С: файл для загрузки и сопроводительный (что покупаем и у кого). */
    private function exportPositions(Collection $list, bool $finish, PriceActualizationService $service, string $note)
    {
        try {
            $export = $service->export($list, $finish, auth()->user());
        } catch (Throwable $e) {
            report($e);
            $this->dispatch('toast', type: 'error', message: 'Не удалось сформировать выгрузку: '.mb_substr($e->getMessage(), 0, 300));

            return null;
        }
        $this->exportNote = $note;
        $this->companionExportId = $export->companion_path ? $export->id : null;
        if ($this->companionExportId) {
            $this->dispatch('qp-companion-download', url: route('quoteparts.price-exports.companion', $export->id));
        }
        $this->forget();

        return \Illuminate\Support\Facades\Storage::disk(config('procurement.price_export.disk', 'local'))->download($export->file_path, basename($export->file_path));
    }

    /** Действующие предложения позиции на экране — моделями. */
    private static function liveOffers(array $it): Collection
    {
        return QuotePartsOffer::query()->whereIn('id', $it['offers']->reject(fn ($r) => $r['stale'])->pluck('id'))->get();
    }

    /** Цену внесли или предложение перенесли (OfferDialog) — пересчитать разделы. */
    #[On('qp-offers-changed')]
    public function onOffersChanged(): void
    {
        $this->exportNote = null;
        unset($this->actualCids, $this->lastPurchases, $this->repeatOfferIds, $this->skuAuthors);
        $this->forget();
    }

    /** Карточка заявки: от поставщика пришло новое, пока вкладка открыта, — пересчитать; итог выгрузки в полосе остаётся. */
    #[On('supplier-news')]
    public function onSupplierNews(): void
    {
        if ($this->requestId === null) {
            $this->skipRender();

            return;
        }
        unset($this->actualCids, $this->lastPurchases, $this->repeatOfferIds, $this->skuAuthors);
        $this->forget(tellPanel: false); // панель заявки слышит то же событие сама
    }

    /** «вернуть» у перенесённого предложения: снова у позиции, на запрос по которой оно пришло. */
    public function moveOfferBack(int $offerId, HandmadeOfferService $service): void
    {
        abort_unless(PriceRequest::canSend(), 403);
        try {
            $o = $service->moveBack(QuotePartsOffer::query()->findOrFail($offerId), auth()->user());
        } catch (\DomainException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());

            return;
        }
        $this->onOffersChanged();
        $this->dispatch('toast', type: 'success', message: 'Предложение вернули к позиции '.($o->catalogItem()->value('sku') ?? $o->sku).'.');
    }

    /** «Убрать» у цены, внесённой вручную. */
    public function withdrawEntered(int $offerId, HandmadeOfferService $service): void
    {
        abort_unless(PriceRequest::canSend(), 403);
        try {
            $service->withdraw(QuotePartsOffer::query()->findOrFail($offerId), auth()->user());
        } catch (\DomainException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());

            return;
        }
        $this->onOffersChanged();
        $this->dispatch('toast', type: 'success', message: 'Внесённая вручную цена убрана.');
    }

    /** Сбросить посчитанное: решения, список выгрузки, разделы. */
    private function forget(bool $tellPanel = true): void
    {
        unset($this->rows, $this->readyRows, $this->readyModels, $this->readyItems, $this->items, $this->groups, $this->choices, $this->bestIds, $this->closedItems, $this->cardBar,
            $this->positions, $this->closedPositions, $this->skusWithNewOffer, $this->repeatOfferIds, $this->newItems, $this->readyList, $this->readyAll, $this->waitItems, $this->bar, $this->clarifications, $this->cardItems,
            $this->handmade, $this->movedOut, $this->lingering);
        // В карточке заявки: выбор поставщика — её нижней полосе («Выбрано N из M», выгрузка в 1С).
        if ($tellPanel && $this->requestId !== null) {
            $this->dispatch('price-choice-changed');
        }
    }

    /** @param  int|string  $key  карточка каталога или код новой позиции T-… */
    public function clearChoice(int|string $key, SupplierChoiceService $choices): void
    {
        if (is_string($key) && ! ctype_digit($key)) {
            $choices->clearDraft($key);
            PricePosition::query()->where('sku', $key)->update(['in_export_at' => null, 'in_export_by_user_id' => null, 'exported_at' => null]);
            $this->forget();

            return;
        }
        $catalogItemId = (int) $key;
        $choices->clear($catalogItemId);
        // Поставщик снят — в выгрузке позиции без него делать нечего.
        PricePosition::query()->where('catalog_item_id', $catalogItemId)
            ->update(['in_export_at' => null, 'in_export_by_user_id' => null, 'exported_at' => null]);
        $this->forget();
    }

    /** Комментарий к предложению в выгрузке 1С: поправка снабжения (null — снова собирается сам). */
    public function saveComment(int $offerId, ?string $text, QuotePartsPriceService $prices): void
    {
        $prices->setExportComment(QuotePartsOffer::query()->findOrFail($offerId), $text, auth()->user());
        $this->forget();
    }

    /** «Игнорировать» / «Вернуть»: предложение не о том — его цена не идёт в выгрузку 1С, в «лучшее» и в закупку. */
    /**
     * «Пересчитать на нашу единицу»: поставщик дал цену за $from, позиция — на $to (OTI: за 1 ступень, комплект на 10).
     * Пустые / равные — пересчёт снят.
     */
    public function setUnit(int $offerId, mixed $from, mixed $to, PriceActualizationService $service): void
    {
        $num = fn ($v) => is_numeric($c = str_replace([',', ' ', "\u{00A0}"], ['.', '', ''], trim((string) $v))) ? (float) $c : null;
        try {
            $service->setUnitConversion(QuotePartsOffer::query()->findOrFail($offerId), $num($from), $num($to), auth()->user());
        } catch (\DomainException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());

            return;
        }
        $this->exportNote = null;
        $this->forget();
    }

    /** «✎ цена для 1С»: правильная цена вручную (пусто — снять, снова цена поставщика). */
    public function setManualPrice(int $offerId, mixed $value, PriceActualizationService $service): void
    {
        $clean = str_replace([',', ' ', "\u{00A0}"], ['.', '', ''], trim((string) $value));
        $price = $clean === '' ? null : (is_numeric($clean) ? (float) $clean : false);
        if ($price === false) {
            $this->dispatch('toast', type: 'error', message: 'Цена — число, например 746,64.');

            return;
        }
        try {
            $service->setManualPrice(QuotePartsOffer::query()->findOrFail($offerId), $price, auth()->user());
        } catch (\DomainException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());

            return;
        }
        $this->exportNote = null;
        $this->forget();
    }

    public function ignore(int $offerId, bool $ignore, QuotePartsPriceService $prices): void
    {
        $prices->ignore(QuotePartsOffer::query()->findOrFail($offerId), $ignore, auth()->user());
        $this->forget();
        $this->dispatch('toast', type: 'success', message: $ignore ? 'Игнорируем: цена не пойдёт в выгрузку 1С.' : 'Предложение снова учитывается.');
    }

    /** Отклонение от оригинала (аналог, замена…): учитывать как цену позиции (и в выгрузке) или нет. */
    public function review(int $offerId, bool $accept, QuotePartsPriceService $prices): void
    {
        $prices->review(QuotePartsOffer::query()->findOrFail($offerId), $accept, auth()->user());
        $this->forget();
        $this->dispatch('toast', type: 'success', message: $accept ? 'Учитываем: цена идёт как цена позиции, в выгрузке — с примечанием.' : 'Не учитываем это предложение.');
    }

    /**
     * Цена «на проверке» (разбор в QuoteParts не уверен) — решение менеджера: «Учесть» (с валютой, «это наша позиция»
     * или артикулом аналога) или «Не учитывать». Учтённая становится обычным предложением поставщика.
     *
     * @param  array{currency?: ?string, as_item?: bool, part_number?: ?string, without_part_number?: bool}  $options
     */
    public function decideCandidate(int $rfqRemoteId, int $candidateId, string $action, array $options, QuotePartsRfqService $rfqs): void
    {
        $rfq = QuotePartsRfq::query()->where('remote_id', $rfqRemoteId)->first();
        if ($rfq === null) {
            $this->dispatch('toast', type: 'error', message: 'Запрос не найден — обновите страницу.');

            return;
        }
        $opts = array_filter([
            'currency' => isset($options['currency']) ? mb_strtoupper(trim((string) $options['currency'])) : null,
            'as_item' => ! empty($options['as_item']) ? true : null,
            'part_number' => isset($options['part_number']) ? trim((string) $options['part_number']) : null,
            'without_part_number' => ! empty($options['without_part_number']) ? true : null,
        ], fn ($v) => $v !== null && $v !== '');
        try {
            $rfqs->decideCandidate($rfq, $candidateId, $action === 'accept', $opts, auth()->user());
        } catch (Throwable $e) {
            $this->dispatch('toast', type: 'error', message: mb_substr($e->getMessage(), 0, 250));

            return;
        }
        $this->forget();
        unset($this->allPending, $this->pendingIndex, $this->lapsedRows, $this->lingering, $this->windowRfqs, $this->answeredCandidates);
        $this->dispatch('toast', type: 'success', message: $action === 'accept' ? 'Цена учтена — теперь это предложение поставщика.' : 'Цену не учитываем.');
    }

    /**
     * Цены «на проверке» у поставщиков, которые по этой позиции уже дали предложение или отказ (вторая цена —
     * «замена» рядом с оригиналом и т. п.): под строкой предложения / отказа. Ждущих — показывает строка «ждём ответ».
     *
     * @return array<string, list<array{rfq: int, c: array<string, mixed>}>> «sku|ключ поставщика» => цены
     */
    #[Computed]
    public function answeredCandidates(): array
    {
        $out = [];
        foreach ($this->windowRfqs as $rfq) {
            foreach ((array) ($rfq->snapshot['suppliers'] ?? []) as $s) {
                foreach ((array) ($s['lines'] ?? []) as $line) {
                    if (in_array($line['status'] ?? '', ['pending', 'question'], true) || empty($line['code'])) {
                        continue;
                    }
                    foreach ((array) ($line['candidates'] ?? []) as $c) {
                        $out[$line['code'].'|'.($s['external_id'] ?? '')][] = ['rfq' => (int) $rfq->remote_id, 'c' => $c];
                    }
                }
            }
        }

        return $out;
    }
    /** «Повторить запрос» поставщику, который молчит: напоминание в переписку запроса сейчас. */
    public function remindSupplier(string $id, QuotePartsRfqService $rfqs): void
    {
        $row = $this->allPending->firstWhere('id', $id);
        $rfq = $row ? QuotePartsRfq::query()->where('remote_id', $row['rfq_remote_id'])->first() : null;
        if ($rfq === null) {
            $this->dispatch('toast', type: 'error', message: 'Запрос не найден — обновите страницу.');

            return;
        }
        try {
            $rfqs->remind($rfq, (string) $row['key'], auth()->user());
        } catch (Throwable $e) {
            $this->dispatch('toast', type: 'error', message: mb_substr($e->getMessage(), 0, 300));

            return;
        }
        $this->dispatch('toast', type: 'success', message: 'Запрос повторён: '.$row['supplier'].'.');
        unset($this->allPending, $this->pendingIndex, $this->lapsedRows, $this->lingering, $this->windowRfqs);
        $this->forget();
    }

    /**
     * Отказы поставщиков по позициям запросов QuoteParts за окно запросов (из снимков запросов):
     * в mzCorp их нет среди предложений, а снабжению важно видеть, кто уже отказал и почему.
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function allDeclines(): Collection
    {
        $rfqs = $this->windowRfqs;
        $names = $this->supplierNames;

        $rows = collect();
        foreach ($rfqs as $rfq) {
            foreach ((array) ($rfq->snapshot['suppliers'] ?? []) as $s) {
                $key = (string) ($s['external_id'] ?? '');
                $at = $s['answered_at'] ?? $s['last_reply_at'] ?? $s['sent_at'] ?? null;
                foreach ((array) ($s['lines'] ?? []) as $line) {
                    if (($line['status'] ?? '') !== 'declined' || empty($line['code'])) {
                        continue;
                    }
                    $rows->push([
                        'id' => 'd'.$rfq->remote_id.'-'.$key.'-'.$line['code'],
                        'decline' => true,
                        'at' => $at ? \Illuminate\Support\Carbon::parse($at) : $rfq->synced_at,
                        'request_id' => $rfq->request_id,
                        'request' => $rfq->request,
                        'rfq_tag' => $rfq->tag,
                        'rfq_remote_id' => $rfq->remote_id,
                        'sku' => (string) $line['code'],
                        'line_name' => $line['name'] ?? null,
                        'supplier' => (string) ($names[$key] ?? $key),
                        'key' => $key,
                        'reason' => $line['decline_reason'] ?? null,
                    ]);
                }
            }
        }

        return $this->withCatalog($rows, fn ($r) => [$r['reason']]);
    }

    /**
     * Строки запросов QuoteParts, где поставщик ещё не ответил (ждём цену или ответ на наш
     * вопрос), за окно запросов — с датой, до которой он отложил ответ («Отвечу позже»).
     * Позиция, где не ответил никто, есть только здесь: предложений и отказов по ней нет
     * (M14140 в QP-HSX8OA, 29.10.2026).
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function allPending(): Collection
    {
        $names = $this->supplierNames;

        $rows = collect();
        foreach ($this->windowRfqs as $rfq) {
            if ($rfq->status !== 'open') {
                continue;
            }
            foreach ((array) ($rfq->snapshot['suppliers'] ?? []) as $s) {
                $key = (string) ($s['external_id'] ?? '');
                if ($key === '' || empty($s['sent'])) {
                    continue;
                }
                $at = $s['sent_at'] ?? null;
                foreach ((array) ($s['lines'] ?? []) as $line) {
                    if (! in_array($line['status'] ?? '', ['pending', 'question'], true) || empty($line['code'])) {
                        continue;
                    }
                    $rows->push([
                        'id' => 'p'.$rfq->remote_id.'-'.$key.'-'.$line['code'],
                        'at' => $at ? \Illuminate\Support\Carbon::parse($at) : $rfq->created_at,
                        'request_id' => $rfq->request_id,
                        'request' => $rfq->request,
                        'rfq_tag' => $rfq->tag,
                        'rfq_remote_id' => $rfq->remote_id,
                        'sku' => (string) $line['code'],
                        'line_name' => $line['name'] ?? null,
                        'supplier' => (string) ($names[$key] ?? $key),
                        'key' => $key,
                        'postponed_until' => ! empty($line['postponed_until']) ? \Illuminate\Support\Carbon::parse($line['postponed_until']) : null,
                        'postpone_note' => $line['postpone_note'] ?? null,
                        // Наши письма и ответы в переписке, напоминания — для строки «ждём ответ».
                        'letters' => count($s['letters'] ?? []) + count($s['thread'] ?? []),
                        'reminders' => (int) ($s['reminders_sent'] ?? 0),
                        'last_reminder_at' => ! empty($s['last_reminder_at']) ? \Illuminate\Support\Carbon::parse($s['last_reminder_at']) : null,
                        // Цены, в которых разбор не уверен, — ждут решения здесь (17.11.2026, BUENO LIFT M18409).
                        'candidates' => array_values((array) ($line['candidates'] ?? [])),
                    ]);
                }
            }
        }

        return $this->withCatalog($rows, fn ($r) => [$r['postpone_note']]);
    }

    /**
     * Строка ожидания поставщика по позиции: переписка и «Повторить запрос». Запросов несколько — тот, где цена ждёт
     * проверки. В карточке заявки позиция с T-кодом показана под M-артикулом (requestAliases).
     *
     * @return array<string, mixed>|null
     */
    public function pendingOf(string $sku, string $supplier): ?array
    {
        return $this->pendingIndex[$sku.'|'.$supplier] ?? null;
    }

    /**
     * Указатель для pendingOf(): шаблон перебирал все строки ожидания на каждого молчащего поставщика — 0,5 с
     * страницы (24.12.2026).
     *
     * @return array<string, array<string, mixed>> «артикул|поставщик» => строка allPending
     */
    #[Computed]
    public function pendingIndex(): array
    {
        $aliases = $this->requestAliases;
        $out = [];
        // Сначала запросы, которые ещё открыты; закрытые — только там, где открытого нет.
        foreach ($this->allPending->concat($this->lapsedRows) as $p) {
            foreach (array_unique(array_filter([(string) $p['sku'], (string) ($aliases[$p['sku']]['sku'] ?? '')])) as $sku) {
                $key = $sku.'|'.$p['supplier'];
                if (! isset($out[$key]) || (empty($p['lapsed']) && empty($out[$key]['candidates']) && ! empty($p['candidates']))) {
                    $out[$key] = $p;
                }
            }
        }

        return $out;
    }

    /**
     * Строки запросов, срок которых вышел, где поставщик не дал ни цены, ни отказа (QuoteParts закрывает запрос через
     * два дня после срока ответа). Переписка с ним при этом могла идти: по M33034 YuanQi назвал ориентир и ждал фото,
     * а с закрытием запроса кнопка «переписка» исчезла (24.12.2026). Где поставщик писал — первыми, дальше по дате запроса.
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function lapsedRows(): Collection
    {
        $names = $this->supplierNames;
        $rows = collect();
        foreach ($this->windowRfqs as $rfq) {
            foreach ($rfq->snapshot['suppliers'] ?? [] as $s) {
                $key = (string) ($s['external_id'] ?? '');
                if ($key === '' || empty($s['sent'])) {
                    continue;
                }
                foreach ($s['lines'] ?? [] as $line) {
                    $status = $line['status'] ?? '';
                    if (empty($line['code']) || ! ($status === 'no_answer' || ($rfq->status !== 'open' && in_array($status, ['pending', 'question'], true)))) {
                        continue;
                    }
                    $rows->push([
                        'id' => 'p'.$rfq->remote_id.'-'.$key.'-'.$line['code'],
                        'lapsed' => true,
                        // Писал ли сам (без автоответов): «молчит» и «разговор шёл, цены нет» — разное.
                        'wrote' => collect($s['thread'] ?? [])->contains(fn ($m) => ($m['direction'] ?? '') === 'in' && empty($m['auto'])),
                        'at' => ! empty($s['sent_at']) ? \Illuminate\Support\Carbon::parse($s['sent_at']) : $rfq->created_at,
                        'request_id' => $rfq->request_id,
                        'request' => $rfq->request,
                        'rfq_tag' => $rfq->tag,
                        'rfq_remote_id' => $rfq->remote_id,
                        'sku' => (string) $line['code'],
                        'line_name' => $line['name'] ?? null,
                        'supplier' => (string) ($names[$key] ?? $key),
                        'key' => $key,
                        'letters' => count($s['letters'] ?? []) + count($s['thread'] ?? []),
                        'reminders' => (int) ($s['reminders_sent'] ?? 0),
                        'last_reminder_at' => ! empty($s['last_reminder_at']) ? \Illuminate\Support\Carbon::parse($s['last_reminder_at']) : null,
                        'candidates' => array_values((array) ($line['candidates'] ?? [])),
                    ]);
                }
            }
        }

        return $rows->sortBy(fn ($r) => [$r['wrote'] ? 0 : 1, -($r['at']?->getTimestamp() ?? 0)])->values();
    }

    /**
     * Позиции, где запрос закрылся по сроку, а поставщик писал: остаются в «Ждём ответа и отказы», пока заявка в работе
     * (или запрос был без заявки — так запрашивает снабжение) и цены ещё нет (решение заказчика 24.12.2026). Период
     * раздела на них не действует: запрос закрывается через неделю и больше после отправки. В карточке заявки — все.
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function lingering(): Collection
    {
        $rows = $this->lapsedRows->filter(fn ($r) => $r['wrote']);
        if ($this->requestId !== null) {
            return $this->withCatalog($rows, fn () => []);
        }
        $open = $this->allPending->pluck('sku')->flip();
        $rows = $rows->filter(fn ($r) => ! isset($open[$r['sku']]) && ($this->readiness[$r['sku']]['offered'] ?? []) === []
            && ($r['request_id'] === null || ($r['request'] !== null && ! $r['request']->status->isTerminal())));
        if ($rows->isEmpty()) {
            return collect();
        }

        // Спрашивали под кодом T-…, а потом появилась карточка — цена и завершение сбора могут быть у M-артикула.
        $codes = $rows->pluck('sku')->unique()->filter(fn ($sku) => str_starts_with((string) $sku, 'T-'))->values();
        $cards = $codes->isEmpty() ? collect() : \App\Models\RequestItem::query()->whereIn('quoteparts_code', $codes->all())->whereNotNull('catalog_item_id')
            ->with('catalogItem:id,sku,is_price_actual')->get(['id', 'quoteparts_code', 'catalog_item_id'])->filter(fn ($i) => $i->catalogItem !== null)
            ->groupBy('quoteparts_code')->map(fn ($g) => $g->pluck('catalogItem'));
        $skus = $rows->pluck('sku')->merge($cards->flatten()->pluck('sku'))->unique()->values()->all();
        $priced = QuotePartsOffer::query()->usable()->whereIn('sku', $skus)->toBase()->distinct()->pluck('sku')->flip();
        $closed = $this->closedPositions;

        return $this->withCatalog($rows, fn () => [])->reject(fn ($r) => $r['actual'] || isset($priced[$r['sku']])
            || ($cards->get($r['sku']) ?? collect())->contains(fn ($c) => $c->is_price_actual || isset($priced[$c->sku]) || $closed->has($c->sku)))->values();
    }

    /**
     * Строкам из снимков запросов (отказы, ожидание) — карточка каталога; поиск — по тем же
     * полям, что у предложений, плюс $extra.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  callable(array<string, mixed>): list<?string>  $extra
     * @return Collection<int, array<string, mixed>>
     */
    private function withCatalog(Collection $rows, callable $extra): Collection
    {
        $catalog = CatalogItem::query()->whereIn('sku', $rows->pluck('sku')->unique())
            ->get(['id', 'sku', 'name', 'price', 'purchase_price', 'is_price_actual'])->keyBy('sku');
        $rows = $rows->map(function ($r) use ($catalog) {
            $ci = $catalog->get($r['sku']);

            return $r + [
                'cid' => $ci?->id,
                'name' => $ci?->name ?? $r['line_name'],
                'purchase' => $ci?->purchase_price !== null ? (float) $ci->purchase_price : null,
                'sale' => $ci?->price !== null ? (float) $ci->price : null,
                'actual' => (bool) ($ci?->is_price_actual ?? false),
            ];
        });

        if (($term = $this->searchTerm()) !== '') {
            // M-артикул, к которому привязан черновик T-…, — тоже для поиска.
            $linked = \Illuminate\Support\Facades\DB::table('price_draft_skus')->whereIn('draft_code', $rows->pluck('sku')->unique())->pluck('sku', 'draft_code');
            $drafts = $this->searchedDrafts;
            $rows = $rows->filter(fn ($r) => in_array((string) $r['sku'], $drafts, true) || mb_stripos(implode(' ', [
                $r['sku'], $linked[$r['sku']] ?? null, $r['name'], $r['supplier'], $r['rfq_tag'], $r['request']?->internal_code, ...$extra($r),
            ]), $term) !== false);
        }

        return $rows->sortByDesc(fn ($r) => $r['at']?->getTimestamp() ?? 0)->values();
    }

    /**
     * Цены и отказы из писем мимо QuoteParts за окно запросов (MailPriceOffers): артикул => сводка.
     *
     * @return array<string, array<string, mixed>>
     */
    #[Computed]
    public function mailBySku(): array
    {
        // Карточка заявки: и письма с её создания, если она старше окна запросов.
        $since = null;
        if ($this->requestId !== null && ($created = \App\Models\Request::query()->whereKey($this->requestId)->value('created_at')) !== null) {
            $since = \Illuminate\Support\Carbon::parse($created)->min(now()->subDays(PriceRefreshReadiness::WINDOW_DAYS));
        }

        return app(\App\Services\QuoteParts\MailPriceOffers::class)->bySku($since);
    }

    /**
     * Позиции, по которым ответили только письмом, — заготовки для «Ждём ответа» (их строки дорисует itemsFrom
     * из mailBySku), в периоде и по поиску.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function mailOnlySeeds(\Illuminate\Support\Carbon $since): Collection
    {
        $seeds = collect();
        foreach ($this->mailBySku as $sku => $m) {
            $answers = $m['offers']->merge($m['declines']);
            $last = $answers->max('at');
            if ($last === null || $last->lt($since)) {
                continue;
            }
            $first = $answers->sortByDesc('at')->first();
            $seeds->push(['id' => 'mail-'.$sku, 'at' => $last, 'request_id' => $first['request_id'], 'request' => null, 'rfq_tag' => null,
                'rfq_remote_id' => null, 'sku' => (string) $sku, 'line_name' => null, 'supplier' => $answers->pluck('supplier')->implode(' '),
                'key' => null, 'postponed_until' => null, 'postpone_note' => null]);
        }

        return $this->withCatalog($seeds, fn ($r) => [$this->mailBySku[$r['sku']]['offers']->pluck('request_code')->implode(' ')]);
    }

    /**
     * Запросы QuoteParts за окно запросов: простые объекты с полями запроса, заявкой и сводкой снимка без текстов
     * (RfqSnapshotDigest). Не модели: их ~2 900, и страница перебирает их на каждый щелчок (24.12.2026).
     *
     * @return Collection<int, object{id: int, remote_id: ?int, tag: ?string, status: ?string, request_id: ?int, request: ?\App\Models\Request, created_by_user_id: ?int, created_at: ?\Illuminate\Support\Carbon, synced_at: ?\Illuminate\Support\Carbon, snapshot: array<string, mixed>}>
     */
    #[Computed]
    public function windowRfqs(): Collection
    {
        $store = app(RfqDigestStore::class);
        $rfqs = QuotePartsRfq::query()
            ->where(fn ($q) => $q->where('created_at', '>=', now()->subDays(PriceRefreshReadiness::WINDOW_DAYS))
                // Карточка заявки: её запросы — и старше окна.
                ->when($this->requestId !== null, fn ($q) => $q->orWhere('request_id', $this->requestId)))
            // Карточка заявки: только запросы с её артикулами (и её собственные), не все ~2 тыс. снимков окна —
            // вкладка «Поставщики» падала по памяти (MZ2026-04935, 14.12.2026). Чужие запросы по тем же артикулам
            // остаются: по ним видно, кто уже ответил.
            ->when($this->requestId !== null, fn ($q) => $q->where(function ($w) {
                $w->where('request_id', $this->requestId);
                foreach (array_keys($this->requestSkus) as $sku) {
                    $w->orWhereRaw('snapshot::text like ?', ['%"'.addcslashes((string) $sku, '%_\\').'"%']);
                }
            }))
            ->toBase()->get(['id', 'remote_id', 'tag', 'status', 'request_id', 'created_by_user_id', 'created_at', 'synced_at',
                \Illuminate\Support\Facades\DB::raw(RfqDigestStore::versionSql().' as version')]);

        $digests = $this->requestId === null
            ? $store->forWindow($rfqs->pluck('version', 'id')->map(fn ($v) => (string) $v)->all())
            : $store->read($rfqs->pluck('id')->all());
        $requests = \App\Models\Request::query()->with('assignedUser:id,name')
            ->whereIn('id', $rfqs->pluck('request_id')->filter()->unique()->values())
            ->get(['id', 'internal_code', 'client_name', 'subject', 'assigned_user_id', 'status'])->keyBy('id');

        return $rfqs->each(function (object $r) use ($digests, $requests) {
            $r->snapshot = $digests[$r->id] ?? ['suppliers' => []];
            $r->request = $r->request_id !== null ? $requests->get($r->request_id) : null;
            $r->created_at = $r->created_at !== null ? \Illuminate\Support\Carbon::parse($r->created_at) : null;
            $r->synced_at = $r->synced_at !== null ? \Illuminate\Support\Carbon::parse($r->synced_at) : null;
        });
    }

    /**
     * Группы поставщиков («Китай 6 все»): ключ организации (как у QuoteParts) => кому слать — её представитель
     * (первый контакт «Расценка»). По ним позиция подсказывает, кого из группы не спросили (24.11.2026, M00866).
     *
     * @return list<array{id: int, name: string, keys: array<string, int>}>
     */
    #[Computed]
    public function supplierGroupKeys(): array
    {
        return app(\App\Services\Supplier\UnaskedSuppliers::class)->groups();
    }

    /**
     * Группы, из которых позицию спросили не у всех: поставщик группы спрошен, остальные — нет.
     *
     * @param  list<string>  $askedKeys
     * @return list<array{id: int, name: string, asked: int, total: int, missing: list<int>}>
     */
    private function groupGaps(array $askedKeys): array
    {
        return \App\Services\Supplier\UnaskedSuppliers::gaps($this->supplierGroupKeys, $askedKeys);
    }

    /**
     * «Дослать группе»: панель «Запрос поставщикам» с этой позицией и не спрошенными поставщиками группы — отмеченными.
     * Письма уходят, только когда снабженец нажмёт «Отправить».
     *
     * @param  list<int>  $supplierIds
     */
    public function requestGroup(int $cid, array $supplierIds): void
    {
        abort_unless(PriceRequest::canSend(), 403);
        $ids = array_values(array_filter(array_map('intval', $supplierIds), fn ($id) => $id > 0));
        if ($cid <= 0 || $ids === []) {
            return;
        }
        // В карточке заявки — форма «Новый запрос» её вкладки «Поставщики» (панели «Запрос поставщикам» там нет).
        if ($this->requestId !== null) {
            $this->dispatch('rs-ask-group', cid: $cid, suppliers: $ids);

            return;
        }
        $this->dispatch('qp-price-request', cids: [$cid], suppliers: $ids)->to(PriceRequest::class);
    }

    /** @return array<string, string> ключ поставщика => название */
    #[Computed]
    public function supplierNames(): array
    {
        return collect(app(QuotePartsRfqService::class)->supplierNames($this->windowRfqs))->all();
    }

    /** Отказы за выбранный период. */
    #[Computed]
    public function declines(): Collection
    {
        $since = now()->subDays(in_array($this->days, self::DAYS, true) ? $this->days : 7);

        return $this->allDeclines->filter(fn ($r) => $r['at'] && $r['at']->gte($since))->values();
    }

    /** Вкладка открыта до 24.12.2026 и зовёт прежние кнопки «переписка» — обновляем страницу. Убрать после 10.01.2027. */
    public function openDialog(): void
    {
        $this->js('window.location.reload()');
    }

    public function openDeclineDialog(): void
    {
        $this->js('window.location.reload()');
    }

    public function openMailDialog(): void
    {
        $this->js('window.location.reload()');
    }

    /** Написали поставщику в окне переписки (SupplierThread): предложение ждёт ответа, запрос изменился. */
    #[On('qp-thread-answered')]
    public function onThreadAnswered(): void
    {
        unset($this->allPending, $this->pendingIndex, $this->lapsedRows, $this->lingering, $this->allDeclines, $this->windowRfqs, $this->answeredCandidates, $this->readiness, $this->groups);
        $this->forget();
    }

    /**
     * Сколько писем в ветке запроса с поставщиком предложения (наш запрос, его ответы, наши
     * уточнения) — для кнопки «переписка» в строке.
     *
     * @return array<int, int> id предложения => писем
     */
    #[Computed]
    public function threadCounts(): array
    {
        if ($this->visibleThreadCounts !== null) {
            return $this->visibleThreadCounts;
        }

        return $this->countThreads($this->offersOnPage());
    }

    /**
     * Предложения страницы. В карточке заявки — все предложения её позиций за всё время: периода раздела (7 дней) там нет,
     * и по более старым не было видно ни выбора, ни уточнений, ни переписки (M04177, 25.12.2026).
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function offersOnPage(): Collection
    {
        return ($this->requestId !== null
            ? $this->cardItems->flatMap(fn ($i) => $i['offers'])
            : $this->rows->merge($this->readyRows)->merge($this->newItems->flatMap(fn ($i) => $i['offers'])))->unique('id');
    }

    /** @return array<int, int> предложение => писем в переписке с поставщиком */
    private function countThreads(Collection $rows): array
    {
        $snapshots = QuotePartsRfq::query()->whereIn('remote_id', $rows->pluck('rfq_remote_id')->filter()->unique()->values())
            ->get(['remote_id', 'snapshot'])->keyBy('remote_id');
        $out = [];
        foreach ($rows as $r) {
            $s = $r['rfq_remote_id'] ? collect($snapshots->get($r['rfq_remote_id'])?->snapshot['suppliers'] ?? [])->firstWhere('external_id', $r['key']) : null;
            if ($s !== null) {
                $out[$r['id']] = count($s['letters'] ?? []) + count($s['thread'] ?? []);
            }
        }

        return $out;
    }

    /** «Решить без ответа»: снять ожидание уточнения — решение по предложению можно принимать. */
    public function clearClarification(int $offerId): void
    {
        QuotePartsOffer::query()->whereKey($offerId)->update(['clarify_cleared_at' => now()]);
        unset($this->rows, $this->readyRows, $this->readyModels, $this->clarifications, $this->readyItems, $this->items, $this->groups);
    }

    /**
     * Уточнения по предложениям на экране: ждём ответа / ответил / не ответил в срок.
     *
     * @return array<int, array{state:string, asked_at:\Illuminate\Support\Carbon, until:\Illuminate\Support\Carbon, answered_at:?\Illuminate\Support\Carbon}>
     */
    #[Computed]
    public function clarifications(): array
    {
        // Снимки запросов — уже разобранные для страницы (windowRfqs): заново грузить и разбирать — 0,3 с (30.11.2026).
        return app(OfferClarifications::class)->states($this->offersOnPage()->values(),
            null, $this->windowRfqs->filter(fn ($r) => $r->remote_id)->mapWithKeys(fn ($r) => [$r->remote_id => $r->snapshot])->all());
    }

    /**
     * Лучшее предложение каждой позиции на экране: самое дешёвое в рублях среди действующих и
     * годных к закупке (оригинал или отклонение, которое решили учитывать).
     *
     * @return list<int>
     */
    #[Computed]
    public function bestIds(): array
    {
        return $this->rows->merge($this->readyItems->flatMap(fn ($i) => $i['offers']))
            ->filter(fn ($r) => $r['sku'] && $r['rub'] !== null && ! $r['stale'] && $r['counts'])
            ->groupBy('sku')
            // Выделять есть из чего, когда предложений на позицию хотя бы два.
            ->filter(fn ($g) => $g->pluck('id')->unique()->count() > 1)
            ->map(fn ($g) => $g->sortBy('rub')->first()['id'])
            ->values()->all();
    }

    /** Выбранные поставщики позиций на экране (ключ позиции — catalog_item_id или код T-… => выбор). */
    #[Computed]
    public function choices(): Collection
    {
        $keys = ($this->requestId !== null
            ? $this->cardItems->map(fn ($i) => $i['ckey'] ?? $i['cid'])
            : $this->rows->pluck('cid')->merge($this->readyItems->pluck('ckey'))->merge($this->newItems->pluck('ckey'))
                ->merge(array_keys($this->draftSkus)))->filter()->unique()->values()->all();

        return app(SupplierChoiceService::class)->forKeys($keys);
    }

    /**
     * M-артикулы новых позиций, которых ещё нет в каталоге (код T-… => M-артикул). Таблица маленькая:
     * привязанные к карточке сюда не входят.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function draftSkus(): array
    {
        return \App\Models\PriceDraftSku::query()->whereNull('catalog_item_id')->pluck('sku', 'draft_code')->all();
    }

    /** M-артикул новой позиции (T-…): есть в каталоге — позиция привязывается к карточке, нет — выгружается под ним. */
    public function setDraftSku(string $draftCode, string $sku, \App\Services\QuoteParts\PriceDraftSkuService $drafts): void
    {
        try {
            $res = $drafts->assign($draftCode, $sku, auth()->user());
        } catch (\DomainException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());

            return;
        }
        $this->dispatch('toast', type: 'success', message: $res['catalog_item_id'] !== null
            ? $draftCode.' → '.$res['sku'].': позиция есть в каталоге, привязана к карточке.'
            : $draftCode.' → '.$res['sku'].': в каталоге пока нет — цены выгрузятся под этим артикулом, к карточке привяжется сама.');
        unset($this->draftSkus);
        $this->forget();
    }

    public function clearDraftSku(string $draftCode, \App\Services\QuoteParts\PriceDraftSkuService $drafts, SupplierChoiceService $choices): void
    {
        $drafts->clear($draftCode);
        // Без M-артикула позиция выгружаться не может — выбор и место в выгрузке снимаем.
        $choices->clearDraft($draftCode);
        PricePosition::query()->where('sku', $draftCode)->whereNull('closed_at')
            ->update(['in_export_at' => null, 'in_export_by_user_id' => null, 'exported_at' => null]);
        unset($this->draftSkus);
        $this->forget();
    }

    /** Последняя закупка из 1С (цена, поставщик, дата) по позициям на экране. */
    #[Computed]
    public function lastPurchases(): Collection
    {
        $ids = ($this->requestId !== null
            ? $this->cardItems->pluck('cid')
            : $this->rows->pluck('cid')->merge($this->readyItems->pluck('cid'))->merge($this->newItems->pluck('cid')))->filter()->unique()->values()->all();

        return $ids === [] ? collect() : \App\Models\CatalogSupplierPrice::query()->whereIn('catalog_item_id', $ids)->where('kind', 'last')
            ->orderByDesc('priced_at')->get()->unique('catalog_item_id')->keyBy('catalog_item_id');
    }

    public function toggleItem(int $catalogItemId): void
    {
        $this->openItems = in_array($catalogItemId, $this->openItems, true)
            ? array_values(array_diff($this->openItems, [$catalogItemId]))
            : [...$this->openItems, $catalogItemId];
    }

    /** @return Collection<int, array<string, mixed>> */
    #[Computed]
    public function rows(): Collection
    {
        $since = now()->subDays(in_array($this->days, self::DAYS, true) ? $this->days : 7);

        return $this->query()
            ->where(fn ($q) => $q->where('remote_updated_at', '>=', $since)->orWhere('created_at', '>=', $since)->orWhere('moved_at', '>=', $since))
            ->limit(500)
            ->get()
            ->pipe(fn (Collection $offers) => self::rowsOf($offers));
    }

    /**
     * Строки предложений; новому товару без M-артикула (предварительная позиция T-…) — его
     * название из заявки: в каталоге его ещё нет, а без названия строка ни о чём (21.10, T-VZQ4BU).
     *
     * @param  Collection<int, QuotePartsOffer>  $offers
     * @return Collection<int, array<string, mixed>>
     */
    private static function rowsOf(Collection $offers): Collection
    {
        $draftNames = self::draftNamesOf($offers);

        // toBase: пустая выборка иначе остаётся Eloquent-коллекцией, и её merge() со строками-массивами падает (getKey() on array).
        return $offers->toBase()->map(fn (QuotePartsOffer $o) => self::row($o, $draftNames->get((string) $o->sku)))->values();
    }

    /** Новый товар (T-…) — название из заявки. @return Collection<string, string> код => название */
    private static function draftNamesOf(Collection $offers): Collection
    {
        $draftCodes = $offers->filter(fn (QuotePartsOffer $o) => $o->catalogItem === null && $o->sku)->pluck('sku')->unique()->values();

        return $draftCodes->isEmpty() ? collect() : \App\Models\RequestItem::query()
            ->whereIn('quoteparts_code', $draftCodes)->whereNotNull('parsed_name')
            ->orderBy('id')->get(['quoteparts_code', 'parsed_name'])->unique('quoteparts_code')->pluck('parsed_name', 'quoteparts_code');
    }

    /**
     * Лёгкие строки предложений: только то, что нужно счётчикам разделов, решению по позиции (stateOf), лучшей цене,
     * уточнениям, переписке и порядку. 'light' — details() заменит строку полной, когда позиция на экране.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private static function lightRowsOf(Collection $offers): Collection
    {
        $draftNames = self::draftNamesOf($offers);

        return $offers->toBase()->map(function (QuotePartsOffer $o) use ($draftNames) {
            $ci = $o->catalogItem;
            $rub = IqotCurrencyConverter::toRub($o->exportPrice(), $o->currency);

            return [
                'id' => $o->id,
                'light' => true,
                'at' => $o->remote_updated_at ?? $o->created_at,
                'created' => $o->arrivedAt(),
                'handmade' => $o->isHandmade(),
                'request_id' => $o->request_id,
                'request' => $o->request,
                'rfq_tag' => $o->rfq_tag,
                'rfq_remote_id' => $o->rfq_remote_id,
                'cid' => $o->catalog_item_id,
                'sku' => $ci?->sku ?? $o->sku,
                'name' => $ci?->name ?? $draftNames->get((string) $o->sku) ?? ($o->product_name ?: null),
                'supplier' => (string) ($o->supplier_name ?: $o->supplier_key),
                'key' => $o->supplier_key,
                'counts' => $o->countsAsItemPrice(),
                'clarify_asked_at' => $o->clarify_asked_at,
                'clarify_cleared_at' => $o->clarify_cleared_at,
                'kind' => $o->kind ?? 'original',
                'ignored' => $o->ignored_at !== null,
                'rub' => $rub['known'] ? $rub['rub'] : null,
                'stale' => ! $o->isUsable(),
                'purchase' => $ci?->purchase_price !== null ? (float) $ci->purchase_price : null,
                'sale' => $ci?->price !== null ? (float) $ci->price : null,
                'actual' => (bool) ($ci?->is_price_actual ?? false),
            ];
        })->values();
    }

    /** Поиск — M-артикул целиком (и с русской «М»): тогда показываем и архив позиции (archiveOf). */
    public function searchedSku(): ?string
    {
        return \App\Services\QuoteParts\PriceDraftSkuService::normalize($this->q);
    }

    /** @return list<string> коды T-…, под которыми искомую позицию спрашивали до привязки к карточке */
    #[Computed]
    public function searchedDrafts(): array
    {
        $id = ($sku = $this->searchedSku()) !== null ? CatalogItem::query()->where('sku', $sku)->value('id') : null;

        return $id === null ? [] : \App\Models\RequestItem::query()->where('catalog_item_id', $id)->whereNotNull('quoteparts_code')->pluck('quoteparts_code')
            ->merge(QuotePartsOffer::query()->where('catalog_item_id', $id)->where('sku', '!=', $sku)->pluck('sku'))
            ->map(fn ($c) => (string) $c)->filter(fn ($c) => str_starts_with($c, 'T-'))->unique()->values()->all();
    }

    private function searchTerm(): string
    {
        return $this->searchedSku() ?? trim($this->q);
    }

    private function query()
    {
        $term = $this->searchTerm();

        return QuotePartsOffer::query()
            ->with(['catalogItem:id,sku,name,brand,price,purchase_price,is_price_actual', 'request:id,internal_code,client_name,subject,assigned_user_id', 'request.assignedUser:id,name'])
            ->when(! $this->withStale, fn ($q) => $q->usable())
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('sku', 'ilike', '%'.$term.'%')
                ->orWhere('supplier_name', 'ilike', '%'.$term.'%')
                ->orWhere('part_number', 'ilike', '%'.$term.'%')
                ->orWhere('rfq_tag', 'ilike', '%'.$term.'%')
                // И по артикулу карточки: предложение осталось под кодом T-…, а на экране оно у M-артикула (M09562, 24.12.2026).
                ->orWhereHas('catalogItem', fn ($c) => $c->where('name', 'ilike', '%'.$term.'%')->orWhere('sku', 'ilike', '%'.$term.'%'))
                ->orWhereHas('request', fn ($r) => $r->where('internal_code', 'ilike', '%'.$term.'%'))
                // Черновик T-… с M-артикулом: ищется и по нему (17.11.2026: по M34826 не находился T-1RHLOU).
                ->orWhereIn('sku', \Illuminate\Support\Facades\DB::table('price_draft_skus')->where('sku', 'ilike', '%'.$term.'%')->select('draft_code'))))
            ->orderByDesc('remote_updated_at');
    }

    /** Кого о позиции спросили и кто ответил — по запросам QuoteParts (артикул => сводка). */
    #[Computed]
    public function readiness(): array
    {
        // Те же запросы, что уже загружены для страницы (снимки разобраны один раз), — только окно запросов.
        $since = now()->subDays(PriceRefreshReadiness::WINDOW_DAYS);

        return app(PriceRefreshReadiness::class)->stats($this->windowRfqs->filter(fn ($r) => $r->created_at >= $since));
    }

    /**
     * Позиции, по которым предложений достаточно для актуализации цены: со всеми их действующими
     * предложениями за окно запросов, не только за выбранный период.
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function readyItems(): Collection
    {
        // Ждём ответа на уточнение — позиция остаётся здесь, её решение — «запрошено уточнение».
        $skus = $this->readyRows->pluck('sku')->filter()->unique()->all();

        return $this->itemsFrom($this->readyRows, $this->allDeclines->whereIn('sku', $skus))->values();
    }

    /**
     * Предложения позиций, где предложений уже достаточно (PriceRefreshReadiness), за окно запросов.
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function readyRows(): Collection
    {
        // Лёгкие строки: для счётчиков, решения по позиции, лучшей цены и порядка. Строку целиком (фото, переводы,
        // ступени цен, комментарий для 1С) собирает details() для позиций на экране — по всем 1 757 предложениям
        // это было 0,6 с открытия, и с ростом очереди нерешённого время росло бы (30.11.2026).
        return self::lightRowsOf($this->readyModels->values());
    }

    /**
     * Предложения «Готово к актуализации» моделями (со связями) — источник строк, лёгких и полных.
     *
     * @return Collection<int, QuotePartsOffer> id => предложение
     */
    #[Computed]
    public function readyModels(): Collection
    {
        $checker = app(PriceRefreshReadiness::class);
        $ready = array_keys(array_filter($this->readiness, fn ($st) => $checker->isReady($st)));
        // Цену внесли вручную или перенесли с другой позиции, а через QuoteParts эту не спрашивали: ждать некого.
        $ready = array_values(array_unique(array_merge(array_map('strval', $ready), array_map('strval', array_keys(array_diff_key($this->handmade, $this->readiness))))));
        if ($ready === []) {
            return collect();
        }

        return $this->query()->whereIn('sku', $ready)
            ->whereRaw(QuotePartsOffer::ARRIVED_SQL.' >= ?', [now()->subDays(PriceRefreshReadiness::WINDOW_DAYS)])
            // Сбор цен по позиции завершён и выгружен — пришедшие до этого предложения не нужны (новые после — раздел
            // «Новое предложение», он грузит их сам).
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('price_positions as pp')
                ->whereColumn('pp.sku', 'quoteparts_offers.sku')->whereNotNull('pp.closed_at')
                ->whereRaw(QuotePartsOffer::ARRIVED_SQL.' <= pp.closed_at'))
            ->get()->keyBy('id');
    }

    /** @return Collection<int, array<string, mixed>> позиция и все предложения на неё */
    #[Computed]
    public function items(): Collection
    {
        $ready = $this->readyItems->pluck('sku')->all();
        $rows = $this->rows->merge($this->readyRows->reject(fn ($r) => in_array($r['sku'], $ready, true)))->unique('id');
        $declines = $this->declines->reject(fn ($r) => in_array($r['sku'], $ready, true));

        // «в т.ч. где никто не ответил»: запрошенные за период позиции, где ни цены, ни отказа.
        $since = now()->subDays(in_array($this->days, self::DAYS, true) ? $this->days : 7);
        $answered = array_merge($ready, $rows->pluck('sku')->all(), $declines->pluck('sku')->all());
        $unanswered = collect();
        if ($this->withUnanswered) {
            $unanswered = $this->allPending->filter(fn ($r) => $r['at'] && $r['at']->gte($since))
                ->reject(fn ($r) => in_array($r['sku'], $answered, true));
        }
        // Ответили только письмом мимо QuoteParts — позиция тоже здесь, со строками писем (12.11.2026, M15073).
        $unanswered = $unanswered->merge($this->mailOnlySeeds($since)->reject(fn ($r) => in_array($r['sku'], $answered, true)
            || $unanswered->contains('sku', $r['sku'])));

        // Запрос закрылся по сроку, а поставщик писал — позиция не пропадает.
        $unanswered = $unanswered->merge($this->lingering->reject(fn ($r) => in_array($r['sku'], $answered, true) || $unanswered->contains('sku', $r['sku'])));

        // Единственное предложение перенесли на другую позицию: эта — без цены, но с экрана не пропадает.
        $unanswered = $unanswered->merge($this->movedOut->filter(fn ($r) => $r['at']->gte($since) && ! in_array($r['sku'], $answered, true)
            && ! $unanswered->contains('sku', $r['sku'])));

        return $this->itemsFrom($rows->reject(fn ($r) => in_array($r['sku'], $ready, true)), $declines, $unanswered)->values();
    }

    /**
     * Позиции из предложений и отказов: позиция, где поставщики только отказали, тоже в списке.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  Collection<int, array<string, mixed>>|null  $declines
     * @param  Collection<int, array<string, mixed>>|null  $unanswered  позиции, где ещё никто не ответил (строки allPending)
     * @return Collection<int, array<string, mixed>>
     */
    /**
     * @param  array<string, string>  $aliases  M-артикул => код новой позиции T-…, под которым её спрашивали (карточка заявки):
     *                                         сводка «кого спросили» и «отложил ответ» — по T-коду
     */
    private function itemsFrom(Collection $rows, ?Collection $declines = null, ?Collection $unanswered = null, array $aliases = []): Collection
    {
        $declinesBySku = ($declines ?? collect())->groupBy('sku');
        $unansweredBySku = ($unanswered ?? collect())->groupBy('sku');
        $movedOut = $this->movedOut->groupBy('sku');
        $bySku = $rows->groupBy(fn ($r) => $r['sku'] ?: 'offer-'.$r['id']);
        foreach ($declinesBySku->keys()->merge($unansweredBySku->keys()) as $sku) {
            if (! $bySku->has($sku)) {
                $bySku->put($sku, collect());
            }
        }

        return $bySku
            ->map(function (Collection $offers, string $sku) use ($declinesBySku, $unansweredBySku, $aliases, $movedOut) {
                $itemDeclines = $declinesBySku->get($sku, collect())->values();
                $first = $offers->first() ?? $itemDeclines->first() ?? $unansweredBySku->get($sku)?->first();
                // Сначала оригиналы, потом копии и аналоги; внутри — дешевле выше.
                $sorted = $offers->sortBy(fn ($r) => [($r['kind'] ?? 'original') === 'original' ? 0 : 1, $r['rub'] ?? PHP_FLOAT_MAX])->values();
                // Цены из писем мимо QuoteParts (MailPriceOffers) — для выбора «Закупаем здесь».
                $mail = $this->mailBySku[$sku] ?? null;
                $mailOffers = $mail['offers'] ?? collect();

                // Новая позиция (T-…) с M-артикулом от снабжения: выбор и выгрузка — по коду T-…, в 1С — под M-артикулом.
                $draftSku = $first['cid'] === null && str_starts_with((string) $first['sku'], 'T-') ? ($this->draftSkus[$first['sku']] ?? null) : null;

                // Только то, что нужно счётчикам разделов, решению по позиции и сортировке. Поля строки — «ждём ответ»,
                // «отложил», «дослать группе», «ответили N из M», сроки — считает details() для позиций на экране:
                // 774 позиции целиком — 1 с из 2,8 с открытия «Актуализации цен» (30.11.2026).
                return [
                    'sku' => $first['sku'],
                    'cid' => $first['cid'],
                    'alias' => $aliases[$sku] ?? null,
                    'draft_sku' => $draftSku,
                    // Ключ выбора «Закупаем здесь»: карточка каталога, иначе код T-… (когда указан M-артикул).
                    'ckey' => $first['cid'] ?? ($draftSku !== null ? $first['sku'] : null),
                    'name' => $first['name'],
                    'purchase' => $first['purchase'],
                    'sale' => $first['sale'],
                    'actual' => $first['actual'],
                    'offers' => $sorted,
                    'declines' => $itemDeclines,
                    'best' => $sorted->first(fn ($r) => $r['rub'] !== null && ! $r['stale'] && $r['counts']),
                    'mail' => $mailOffers,
                    'moved_out' => $movedOut->get($sku, collect()),
                    'at' => $offers->merge($itemDeclines)->merge($mailOffers)->max('at') ?? $unansweredBySku->get($sku)?->max('at'),
                    'detailed' => false,
                ];
            })
            ->sortByDesc(fn ($i) => $i['at']?->getTimestamp() ?? 0);
    }

    /**
     * Кого по позиции ещё ждём через QuoteParts. itemsFrom этого не считает (скорость страницы), поэтому решения по
     * позициям вне экрана — «убрать, где отказали все», «снова запросили» — спрашивают здесь, а не $it['waiting']:
     * без него позиция с одним отказом и одним молчащим поставщиком считалась «отказали все» (24.12.2026).
     *
     * @param  array<string, mixed>  $it
     * @return list<string>
     */
    private function waitingFor(array $it): array
    {
        $sku = (string) $it['sku'];
        $alias = $it['alias'] ?? null;
        $st = ($alias !== null ? ($this->readiness[$alias] ?? null) : null) ?? $this->readiness[$sku] ?? null;
        if ($st === null) {
            return [];
        }
        $mail = $this->mailBySku[$sku] ?? null;

        return self::waitingSuppliers(
            array_map(fn ($k) => $this->supplierNames[$k] ?? $k,
                array_diff($st['asked'], $st['offered'], $st['declined'], $it['offers']->pluck('key')->filter()->all(), $mail['offered'] ?? [], $mail['declined'] ?? [])),
            $this->allPending->whereIn('sku', array_filter([$sku, $alias])),
        );
    }

    /**
     * Поля строки позиции — только для тех, что на экране (itemsFrom их не считает): кого спросили и кто ответил,
     * «ждём ответ», «отложил ответ», «дослать группе», сроки, отказы из писем.
     *
     * @param  array<string, mixed>  $it
     * @return array<string, mixed>
     */
    public function details(array $it): array
    {
        if ($it['detailed'] ?? true) {
            return $it;
        }
        // Предложения «Готово» лёгкие — для позиции на экране строим полные из уже загруженных моделей (порядок тот же).
        if ($it['offers']->contains(fn ($r) => $r['light'] ?? false)) {
            $models = $this->readyModels;
            $full = self::rowsOf(collect($it['offers']->filter(fn ($r) => $r['light'] ?? false)->map(fn ($r) => $models->get($r['id']))->filter()->values()))->keyBy('id');
            $it['offers'] = $it['offers']->map(fn ($r) => ($r['light'] ?? false) ? ($full[$r['id']] ?? $r) : $r)->values();
        }
        $sku = (string) $it['sku'];
        $alias = $it['alias'] ?? null;
        $st = $alias !== null ? ($this->readiness[$alias] ?? $this->readiness[$sku] ?? null) : ($this->readiness[$sku] ?? null);
        $mail = $this->mailBySku[$sku] ?? null;
        $offerKeys = $it['offers']->pluck('key')->filter()->all();
        $count = function (string $what) use ($st, $mail, $offerKeys) {
            if ($st === null && $mail === null) {
                return null;
            }
            $keys = array_unique(array_merge($st[$what] ?? [], $mail[$what] ?? []));
            if ($what === 'declined') {
                $keys = array_diff($keys, $st['offered'] ?? [], $mail['offered'] ?? [], $offerKeys);
            }

            return count($keys);
        };
        $postponed = $this->postponedBySku;

        return array_merge($it, [
            'mail_declines' => ($mail['declines'] ?? collect())->reject(fn ($d) => in_array($d['key'], $offerKeys, true))->values(),
            'asked' => $count('asked'),
            'offered' => $count('offered'),
            'declined' => $count('declined'),
            'requested_at' => $st['requested_at'] ?? $mail['requested_at'] ?? null,
            'wait_until' => $st ? app(PriceRefreshReadiness::class)->waitUntil($st['requested_at']) : null,
            'rfqs' => $st['rfqs'] ?? [],
            // Спросили, а он ни цены, ни отказа: строка «ждём ответ».
            'waiting' => $this->waitingFor($it),
            'postponed' => $postponed[$sku] ?? ($alias !== null ? ($postponed[$alias] ?? []) : []),
            // Спросили у части группы — подсказка «дослать остальным» (только каталожной позиции).
            'group_gaps' => $it['cid'] !== null ? $this->groupGaps(array_values(array_unique(array_merge($st['asked'] ?? [], $mail['asked'] ?? [])))) : [],
            'detailed' => true,
        ]);
    }

    /**
     * Строки «ждём ответ» позиции: кто молчит, и кто ответил ценой «на проверке» — даже если на прежний запрос он
     * уже отвечал (EVE, QP-Z4G52J, 21.12.2026: «0.66/pcs» без валюты не было видно нигде — поставщик считался ответившим).
     *
     * @param  iterable<string>  $silent
     * @param  iterable<array<string, mixed>>  $pending  строки allPending позиции
     * @return list<string>
     */
    public static function waitingSuppliers(iterable $silent, iterable $pending): array
    {
        return collect($silent)
            ->merge(collect($pending)->filter(fn ($r) => ! empty($r['candidates']))->pluck('supplier'))
            ->unique()->values()->all();
    }

    /**
     * Кто отложил ответ («Отвечу позже»): артикул => поставщик => до какого дня и почему.
     *
     * @return array<string, array<string, array{until: mixed, note: ?string}>>
     */
    #[Computed]
    public function postponedBySku(): array
    {
        return $this->allPending->filter(fn ($r) => $r['postponed_until'] !== null)->groupBy('sku')
            ->map(fn (Collection $g) => $g->mapWithKeys(fn ($r) => [$r['supplier'] => ['until' => $r['postponed_until'], 'note' => $r['postpone_note']]])->all())->all();
    }

    /**
     * Сколько писем в переписке у предложений на экране — для значка у предложения; threadCounts иначе разбирал
     * снимки запросов по всем предложениям страницы.
     *
     * @param  iterable<array<string, mixed>>  $items
     */
    public function preloadThreads(iterable $items): void
    {
        $rows = collect($items)->flatMap(fn ($it) => $it['offers'])->unique('id');
        $this->visibleThreadCounts = $this->countThreads($rows);
        unset($this->threadCounts);
    }

    /** @var array<int, int>|null */
    private ?array $visibleThreadCounts = null;

    /** Сколько заявок в работе с каждой позицией на экране — одним запросом. @param iterable<array<string, mixed>> $items */
    public function preloadOpenRequests(iterable $items): void
    {
        $this->openRequests = app(\App\Services\Requests\PositionOpenRequests::class)->counts($items, auth()->user());
    }

    /**
     * Ссылка «Заявки в работе» у позиции «Актуализации цен»: список заявок с отбором по позиции. Менеджер видит в списке
     * только свои — так и подписана.
     *
     * @return array{count: int, label: string, url: string}|null
     */
    public function openRequestsLink(array $it): ?array
    {
        if ($this->requestId !== null || empty($it['sku'])) {
            return null;
        }

        return [
            'count' => $this->openRequests[$it['sku']] ?? 0,
            'label' => \App\Livewire\Requests\Pool::seesAll(auth()->user()) ? 'Заявки в работе' : 'Мои заявки в работе',
            'url' => route('requests.index', ['position' => $it['sku'], 'scope' => 'all']),
        ];
    }

    /** @var array<string, int> */
    private array $openRequests = [];

    /**
     * Группы по заявкам: свежий ответ — выше, «Без заявки» — последней. Внутри — позиции с их
     * предложениями, как в «Готово к актуализации» (те позиции здесь не повторяются).
     *
     * @return Collection<int, array{key:string, request:?\App\Models\Request, rfqs:list<string>, rows:Collection, items:Collection, at:mixed}>
     */
    #[Computed]
    public function groups(): Collection
    {
        $ready = $this->readyItems->pluck('sku')->all();
        $groupKey = fn ($r) => $r['request_id'] ? 'r'.$r['request_id'] : 'none';
        $offers = $this->rows->reject(fn ($r) => in_array($r['sku'], $ready, true))->groupBy($groupKey);
        $declines = $this->declines->reject(fn ($r) => in_array($r['sku'], $ready, true))->groupBy($groupKey);

        return $offers->keys()->merge($declines->keys())->unique()->values()
            ->map(function (string $key) use ($offers, $declines) {
                $rows = $offers->get($key, collect());
                $refused = $declines->get($key, collect());
                $all = $rows->merge($refused);

                return [
                    'key' => $key,
                    'request' => $all->first()['request'],
                    'rfqs' => $all->pluck('rfq_tag')->filter()->unique()->values()->all(),
                    'rows' => $rows,
                    'declines' => $refused,
                    'items' => $this->itemsFrom($rows, $refused)->values(),
                    'at' => $all->max('at'),
                ];
            })
            ->sortBy(fn ($g) => [$g['key'] === 'none' ? 1 : 0, -($g['at']?->getTimestamp() ?? 0)])
            ->values();
    }

    /**
     * Позиции, где предложение появилось руками снабжения — внесённая цена или перенос с другой позиции — за окно
     * запросов: артикул => кто это сделал.
     *
     * @return array<string, list<int>>
     */
    #[Computed]
    public function handmade(): array
    {
        return QuotePartsOffer::query()->usable()->where(fn ($q) => $q->whereNotNull('entered_by_user_id')->orWhereNotNull('moved_at'))
            ->whereRaw(QuotePartsOffer::ARRIVED_SQL.' >= ?', [now()->subDays(PriceRefreshReadiness::WINDOW_DAYS)])
            ->get(['sku', 'entered_by_user_id', 'moved_by_user_id'])->groupBy('sku')
            ->map(fn ($g) => $g->flatMap(fn ($o) => [(int) $o->entered_by_user_id, (int) $o->moved_by_user_id])->filter()->unique()->values()->all())->all();
    }

    /**
     * Предложения, перенесённые с позиции на другую: у прежней остаётся строка «перенесено на M…» с возможностью вернуть.
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function movedOut(): Collection
    {
        $offers = QuotePartsOffer::query()->with('catalogItem:id,sku,name')->usable()->whereNotNull('moved_at')
            ->when($this->requestId === null, fn ($q) => $q->where('moved_at', '>=', now()->subDays(PriceRefreshReadiness::WINDOW_DAYS)))
            ->orderByDesc('moved_at')->get();
        $from = CatalogItem::query()->whereIn('id', $offers->pluck('moved_from_catalog_item_id')->filter()->unique())->pluck('sku', 'id');

        return $this->withCatalog($offers->toBase()->map(fn (QuotePartsOffer $o) => [
            'id' => $o->id,
            'at' => $o->moved_at,
            'request_id' => $o->request_id,
            'request' => null,
            'rfq_tag' => $o->rfq_tag,
            'sku' => (string) ($from[$o->moved_from_catalog_item_id] ?? $o->moved_from_sku),
            'line_name' => null,
            'supplier' => (string) ($o->supplier_name ?: $o->supplier_key),
            'key' => $o->supplier_key,
            'kind' => $o->moved_from_kind ?? 'original',
            'price' => $o->price !== null ? (float) $o->price : null,
            'currency' => $o->currency,
            'to_sku' => (string) ($o->catalogItem?->sku ?? $o->sku),
            'to_name' => $o->catalogItem?->name,
        ]), fn ($r) => [$r['to_sku']]);
    }

    /** Позиции в работе снабжения (список выгрузки, выгружено, завершено): артикул => позиция. */
    #[Computed]
    public function positions(): Collection
    {
        return PricePosition::query()->with('inExportBy:id,name')->get()->keyBy('sku');
    }

    /** Артикулы, по которым сбор цен завершён. */
    private function closedSkus(): array
    {
        return $this->closedPositions->keys()->all();
    }

    /**
     * Завершённые позиции по артикулу. Новая позиция T-…, уже привязанная к карточке, — и под её M-артикулом: предложения
     * в базе остаются с T-кодом, а на экране они у M-артикула, и сбор, прекращённый под T-кодом, ронял страницу
     * (T-N8ZXP4 → M35157, 24.12.2026). Своя строка у M-артикула главнее.
     *
     * @return Collection<string, PricePosition>
     */
    #[Computed]
    public function closedPositions(): Collection
    {
        $closed = $this->positions->filter(fn (PricePosition $p) => $p->closed_at !== null);
        if ($closed->isEmpty()) {
            return $closed;
        }
        $linked = QuotePartsOffer::query()->join('catalog_items as ci', 'ci.id', '=', 'quoteparts_offers.catalog_item_id')
            ->whereIn('quoteparts_offers.sku', $closed->keys()->all())->whereColumn('ci.sku', '!=', 'quoteparts_offers.sku')
            ->distinct()->toBase()->get(['quoteparts_offers.sku as code', 'ci.sku as sku']);
        foreach ($linked as $l) {
            if (! $this->positions->has($l->sku) && ! $closed->has($l->sku)) {
                $closed->put($l->sku, $closed[$l->code]);
            }
        }

        return $closed;
    }

    /** Строка снабжения по позиции на экране: своя, иначе завершённая под прежним кодом T-…. */
    public function positionOf(string $sku): ?PricePosition
    {
        return $this->positions->get($sku) ?? $this->closedPositions->get($sku);
    }

    /**
     * «Новое предложение по обработанной позиции»: сбор цен завершён, а после этого пришло
     * предложение. Новые — отмечены «новое».
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function newItems(): Collection
    {
        $closed = $this->closedPositions;
        if ($closed->isEmpty()) {
            return collect();
        }
        $skus = $this->skusWithNewOffer;
        if ($skus === []) {
            return collect();
        }
        $rows = $this->query()->whereIn('sku', $skus)
            ->whereRaw(QuotePartsOffer::ARRIVED_SQL.' >= ?', [now()->subDays(PriceRefreshReadiness::WINDOW_DAYS)])
            ->get()->pipe(fn (Collection $offers) => self::rowsOf($offers));

        return $this->byAuthor($this->itemsFrom($rows, $this->allDeclines->whereIn('sku', $skus))
            ->filter(fn ($it) => $it['offers']->contains(fn ($r) => $r['created'] && ($at = $closed->get($it['sku'])?->closed_at) !== null && $r['created']->gt($at) && ! isset($this->repeatOfferIds[$r['id']])))
            ->values());
    }

    /**
     * Завершённые позиции, по которым что-то пришло после завершения, — артикулы всех их предложений. Одни даты, без
     * моделей: ради нескольких таких позиций страница загружала целиком 3 555 предложений всех 1 963 завершённых —
     * ~86 МБ и 1,7 с (24.12.2026). Повторы и поиск проверяет newItems().
     *
     * @return list<string>
     */
    #[Computed]
    public function skusWithNewOffer(): array
    {
        $closed = $this->closedPositions;
        $offers = QuotePartsOffer::query()->whereIn('sku', $closed->keys()->all())
            ->whereRaw(QuotePartsOffer::ARRIVED_SQL.' >= ?', [now()->subDays(PriceRefreshReadiness::WINDOW_DAYS)])
            ->toBase()->get(['sku', 'catalog_item_id', 'created_at', 'moved_at']);
        $cards = CatalogItem::query()->whereIn('id', $offers->pluck('catalog_item_id')->filter()->unique()->values())->toBase()->pluck('sku', 'id');
        $out = [];
        // Предложения под кодом T-… и под M-артикулом карточки — одна позиция: берём все её артикулы.
        foreach ($offers->groupBy(fn ($o) => $o->catalog_item_id !== null ? 'c'.$o->catalog_item_id : 's'.$o->sku) as $group) {
            $codes = $group->pluck('sku')->push($cards[$group->first()->catalog_item_id ?? 0] ?? null)->filter()->unique();
            $since = $codes->map(fn ($code) => $closed->get($code)?->closed_at)->filter()->min();
            if ($since !== null && $group->contains(fn ($o) => \Illuminate\Support\Carbon::parse($o->moved_at ?? $o->created_at)->gt($since))) {
                array_push($out, ...$codes->all());
            }
        }

        return array_values(array_unique(array_map('strval', $out)));
    }

    /**
     * Предложения после завершения сбора цен, которые ничего не меняют: у того же поставщика по той же позиции до
     * завершения уже было такое же — та же цена, валюта и вид (OTI, M02348, 11.12.2026: письмо об отказе по другой
     * позиции повторило цитатой прежнюю цену, позиция вернулась в «Новое предложение»). Позицию они не возвращают.
     *
     * @return array<int, true> id предложения
     */
    #[Computed]
    public function repeatOfferIds(): array
    {
        $closed = $this->closedPositions;
        if ($closed->isEmpty() || $this->skusWithNewOffer === []) {
            return [];
        }
        $cols = ['id', 'sku', 'supplier_key', 'price', 'currency', 'kind', 'created_at'];
        // Внесённое вручную и перенесённое сюда — не повтор письма: человек добавил его намеренно.
        $after = QuotePartsOffer::query()->whereIn('sku', array_values(array_filter($this->skusWithNewOffer, fn ($sku) => $closed->has($sku))))->whereNull('moved_at')->whereNull('entered_by_user_id')
            ->where('created_at', '>=', now()->subDays(PriceRefreshReadiness::WINDOW_DAYS))->get($cols)
            ->filter(fn (QuotePartsOffer $o) => $o->created_at->gt($closed[$o->sku]->closed_at));
        if ($after->isEmpty()) {
            return [];
        }
        $before = QuotePartsOffer::query()->whereIn('sku', $after->pluck('sku')->unique()->all())->get($cols)->groupBy('sku');
        $out = [];
        foreach ($after as $o) {
            $cut = $closed[$o->sku]->closed_at;
            $same = ($before[$o->sku] ?? collect())->contains(fn (QuotePartsOffer $b) => $b->id !== $o->id && $b->created_at->lte($cut)
                && $b->supplier_key === $o->supplier_key && (string) ($b->kind ?? 'original') === (string) ($o->kind ?? 'original')
                && $b->currency === $o->currency && abs((float) $b->price - (float) $o->price) < 0.005);
            if ($same) {
                $out[$o->id] = true;
            }
        }

        return $out;
    }

    /**
     * Кто запрашивал позицию у поставщиков: артикул => авторы запросов QuoteParts за окно.
     *
     * @return array<string, list<int>>
     */
    #[Computed]
    public function skuAuthors(): array
    {
        $out = [];
        foreach ($this->windowRfqs as $rfq) {
            if ($rfq->created_by_user_id === null) {
                continue;
            }
            foreach ((array) ($rfq->snapshot['suppliers'] ?? []) as $s) {
                foreach ((array) ($s['lines'] ?? []) as $line) {
                    if (! empty($line['code'])) {
                        $out[(string) $line['code']][(int) $rfq->created_by_user_id] = true;
                    }
                }
            }
        }

        // Внёс цену или перенёс предложение сам — позиция «моя», хотя запроса не было.
        foreach ($this->handmade as $sku => $userIds) {
            foreach ($userIds as $userId) {
                $out[(string) $sku][$userId] = true;
            }
        }

        return array_map('array_keys', $out);
    }

    /** Фильтр «Чьи запросы»: позиции, которые запрашивал выбранный сотрудник (без запроса — только во «Всех»). */
    private function byAuthor(Collection $items): Collection
    {
        $id = $this->authorId();

        return $id === null ? $items : $items->filter(fn ($it) => in_array($id, $this->skuAuthors[(string) $it['sku']] ?? [], true))->values();
    }

    /**
     * «Сбор цен завершён» — только при поиске: завершённая позиция уходит с экрана, и по артикулу её было не
     * найти, хотя счётчик предложений её считал (12.11.2026, M23123). Без вернувшихся с новым предложением.
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function closedItems(): Collection
    {
        if (($sku = $this->searchedSku()) !== null) {
            return $this->archiveOf($sku);
        }
        $closed = $this->closedPositions;
        if (trim($this->q) === '' || $closed->isEmpty()) {
            return collect();
        }
        $shown = $this->newItems->pluck('sku')->all();
        $rows = $this->query()->whereIn('sku', $closed->keys()->all())
            ->whereRaw(QuotePartsOffer::ARRIVED_SQL.' >= ?', [now()->subDays(PriceRefreshReadiness::WINDOW_DAYS)])
            ->get()->pipe(fn (Collection $offers) => self::rowsOf($offers));

        // С отказами, как в «Готово»: «ответили 2 из 3 · отказ 1» без строки отказа сбивало с толку (M23123).
        $declines = $this->allDeclines->whereIn('sku', $closed->keys()->all());

        return $this->byAuthor($this->itemsFrom($rows, $declines)->reject(fn ($it) => in_array($it['sku'], $shown, true))->values());
    }

    /**
     * Архив позиции, которую ищут по M-артикулу: её нет ни в одном разделе — сбор завершён, ответы старше периода или
     * окна, предложения истекли или заменены. Показываем всё, что есть, за всё время, в том числе спрошенное под кодом
     * T-… до привязки к карточке (заказчик, 24.12.2026: M09562 с ценой ПромСнаба поиском не находилась).
     *
     * @return Collection<int, array<string, mixed>> ни одной или одна позиция
     */
    private function archiveOf(string $sku): Collection
    {
        $closed = $this->closedPositions->has($sku);
        // В работе — не архив, даже если её скрывает фильтр раздела.
        if ($this->newItems->contains('sku', $sku)
            || (! $closed && ($this->readyItems->contains('sku', $sku) || $this->items->contains('sku', $sku)))
            || ($closed && $this->waitItems->contains('sku', $sku))) {
            return collect();
        }
        $card = CatalogItem::query()->where('sku', $sku)->first(['id', 'sku', 'name', 'price', 'purchase_price', 'is_price_actual']);
        $codes = [$sku, ...$this->searchedDrafts];

        // Чужие запросы прячет фильтр «Чьи запросы»; кто спрашивал давно, неизвестно — не прячем.
        $authors = array_merge([], ...array_values(array_intersect_key($this->skuAuthors, array_flip($codes))));
        if (($me = $this->authorId()) !== null && $authors !== [] && ! in_array($me, $authors, true)) {
            return collect();
        }

        $own = ['sku' => $sku, 'cid' => $card?->id, 'name' => $card?->name, 'purchase' => $card?->purchase_price !== null ? (float) $card->purchase_price : null,
            'sale' => $card?->price !== null ? (float) $card->price : null, 'actual' => (bool) ($card?->is_price_actual ?? false)];
        $mine = fn (Collection $rows) => $rows->whereIn('sku', $codes)->map(fn ($r) => $own + $r)->values();

        $offers = QuotePartsOffer::query()
            ->with(['catalogItem:id,sku,name,brand,price,purchase_price,is_price_actual', 'request:id,internal_code,client_name,subject,assigned_user_id', 'request.assignedUser:id,name'])
            ->where(fn ($q) => $q->whereIn('sku', $codes)->when($card !== null, fn ($w) => $w->orWhere('catalog_item_id', $card->id)))
            ->orderByDesc('remote_updated_at')->get();
        $declines = $mine($this->allDeclines);
        // Отказы раньше окна запросов — из журнала отказов QuoteParts.
        $old = \App\Models\QuotePartsItemDecline::query()->whereIn('sku', $codes)->whereNull('restored_at')->orderByDesc('declined_at')->get()
            ->reject(fn ($d) => $declines->contains('key', $d->supplier_key) || $offers->contains('supplier_key', $d->supplier_key))->unique('supplier_key')->toBase()
            ->map(fn ($d) => $own + ['id' => 'dj'.$d->id, 'decline' => true, 'at' => $d->declined_at, 'request_id' => null, 'request' => null, 'rfq_tag' => null,
                'rfq_remote_id' => null, 'supplier' => (string) ($d->supplier_name ?: $d->supplier_key), 'key' => $d->supplier_key, 'reason' => $d->reason]);
        // Без цен и отказов: спрошенные промолчали, ответили письмом — или есть только отметка о завершении.
        $seeds = $mine($this->allPending)->concat($mine($this->lapsedRows))->concat($mine($this->mailOnlySeeds(\Illuminate\Support\Carbon::createFromTimestamp(0))))
            ->concat($mine($this->movedOut));
        if ($closed) {
            $seeds->push($own + ['id' => 'closed-'.$sku, 'at' => $this->closedPositions[$sku]->closed_at]);
        }

        return $this->itemsFrom(self::rowsOf($offers)->map(fn ($r) => $card !== null ? $own + $r : $r), $declines->concat($old), $seeds,
            $this->searchedDrafts === [] ? [] : [$sku => $this->searchedDrafts[0]])->values();
    }

    /** «Вернуть в работу»: позиция с завершённым сбором цен снова в «Готово» / «Ждём». */
    public function reopen(string $sku): void
    {
        if (! app(PriceActualizationService::class)->reopen((string) ($this->positionOf($sku)?->sku ?? $sku), auth()->user())) {
            return;
        }
        unset($this->positions, $this->closedPositions, $this->skusWithNewOffer, $this->repeatOfferIds, $this->newItems, $this->readyList, $this->readyAll, $this->waitItems, $this->closedItems, $this->bar);
        $this->dispatch('toast', type: 'success', message: $sku.': сбор цен снова открыт — позиция вернулась в список.');
    }

    /**
     * «Готово к актуализации» без завершённых позиций; «Скрыть с актуальной ценой» — и без позиций, чья цена в каталоге
     * уже актуальна (поиск ищет по всем). Фильтр по решению, порядок вида.
     */
    #[Computed]
    public function readyList(): Collection
    {
        $all = $this->readyAll;
        // Выбран поставщик или позиция в чьей-то выгрузке — работа идёт, не прячем (как «Завершить сбор по ним»).
        $list = $this->hideActual && trim($this->q) === '' ? $all->reject(fn ($it) => $this->idleActual($it))->values() : $all;

        return $this->toTransfer ? $list->filter(fn ($it) => in_array($this->stateOf($it)['state'], ['open', 'buy'], true))->values() : $list;
    }

    /** «Готово к актуализации» без завершённых позиций, по фильтру «Чьи запросы» — до «Скрыть с актуальной ценой». */
    #[Computed]
    public function readyAll(): Collection
    {
        $closed = $this->closedSkus();

        return $this->byAuthor($this->readyItems->reject(fn ($it) => in_array($it['sku'], $closed, true))->values());
    }

    /**
     * «Завершить сбор по ним»: позиции «Готово к актуализации» с актуальной ценой в каталоге 1С — как отработанные
     * (сбор цен завершён, без файла выгрузки): цену в 1С уже перенесли руками, второй раз ту же работу не делаем
     * (заказчик, 02.12.2026). По фильтру «Чьи запросы», как подпись переключателя. Вернутся с новым предложением.
     */
    public function finishActual(PriceActualizationService $service): void
    {
        $map = $this->closableActual()->mapWithKeys(fn ($it) => [(int) $it['cid'] => (string) $it['sku']])->all();
        if ($map === []) {
            return;
        }
        $n = $service->finish($map, auth()->user());
        $this->exportNote = 'Сбор цен завершён по '.$n.' поз. с актуальной ценой в 1С. Вернутся, если придёт новое предложение.';
        $this->forget();
    }

    /**
     * Что закроет «Завершить сбор по ним»: позиции с актуальной ценой, по которым никто не работает — без выбора
     * «Закупаем здесь» и не в чьём-то списке выгрузки (их решает тот, кто ими занят; 02.12.2026: 18 и 1 из 770).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function closableActual(): Collection
    {
        return $this->readyAll->filter(fn ($it) => $this->idleActual($it))->values();
    }

    /**
     * Цена в 1С актуальна, и по позиции никто не работает (нет выбора «Закупаем здесь», не в чьей-то выгрузке) —
     * такую «скрыть с актуальной ценой» прячет и «Завершить сбор по ним» закрывает. Позицию с выбранным поставщиком
     * не прячем: её как раз и выгружать (02.12.2026: «Закупаем 1» вместо 19 — 18 выбранных были спрятаны).
     */
    private function idleActual(array $it): bool
    {
        return $this->priceActual($it) && $this->stateOf($it)['chosen'] === null && ! $this->positions->get($it['sku'])?->in_export_at
            // Цену внесли или перенесли сюда руками — по позиции работают: иначе она пропадала бы сразу после ввода.
            && ! isset($this->handmade[$it['sku']]);
    }

    /** Сколько позиций «Готово к актуализации» с уже актуальной ценой — подпись переключателя. */
    public function actualCount(): int
    {
        return $this->readyAll->filter(fn ($it) => $this->idleActual($it))->count();
    }

    /** Цена позиции в каталоге 1С актуальна (is_price_actual). Новая позиция без карточки — нет. */
    private function priceActual(array $it): bool
    {
        return $it['cid'] && isset($this->actualCids[(int) $it['cid']]);
    }

    /** @return array<int, true> карточки позиций «Готово к актуализации» с актуальной ценой */
    #[Computed]
    public function actualCids(): array
    {
        $cids = $this->readyItems->pluck('cid')->filter()->map(fn ($c) => (int) $c)->unique()->values()->all();

        return $cids === [] ? [] : array_fill_keys(CatalogItem::query()->whereIn('id', $cids)->where('is_price_actual', true)->pluck('id')->all(), true);
    }

    /** «Ждём ответа и отказы»: остальные позиции периода — мало цен, ждём или все отказали. */
    #[Computed]
    public function waitItems(): Collection
    {
        $closed = $this->closedSkus();
        // Убрана потому, что отказали все, а потом снова запросили (есть кого ждать) — снова ждём ответа.
        $reasked = fn ($it) => ($this->positionOf((string) $it['sku'])?->closed_offer['reason'] ?? null) === PriceActualizationService::REFUSED
            && $this->waitingFor($it) !== [];

        return $this->sorted($this->byAuthor($this->items->reject(fn ($it) => in_array($it['sku'], $closed, true) && ! $reasked($it))->values()));
    }

    /** Все спрошенные отказали: цен нет (ни QuoteParts, ни писем), отказы есть, ждать некого — как красная шапка позиции. */
    public static function refusedAll(array $it): bool
    {
        return $it['offers']->isEmpty() && ($it['mail'] ?? collect())->isEmpty() && ($it['moved_out'] ?? collect())->isEmpty()
            && ($it['declines']->isNotEmpty() || ($it['mail_declines'] ?? collect())->isNotEmpty()) && ($it['waiting'] ?? []) === [];
    }

    /** «Ждём ответа и отказы»: позиции, где отказали все, — для «убрать, где отказали все». */
    public function refusedItems(): Collection
    {
        return $this->waitItems->filter(function ($it) {
            // Дешёвая проверка первой; «кого ждём» — только у позиций, где есть отказы и нет цен.
            $mail = $this->mailBySku[(string) $it['sku']] ?? null;
            if (! self::refusedAll(['waiting' => [], 'mail_declines' => $mail['declines'] ?? collect()] + $it)) {
                return false;
            }

            // Спрошенный письмом и промолчавший — тоже «ждём»: разом такую позицию не убираем.
            return $this->waitingFor($it) === [] && array_diff($mail['asked'] ?? [], $mail['offered'] ?? [], $mail['declined'] ?? []) === [];
        })->values();
    }

    /** «Убрать · отказали все» у позиции. */
    public function closeRefused(string $sku, PriceActualizationService $service): void
    {
        $it = $this->waitItems->firstWhere('sku', $sku);
        if ($it === null || ! self::refusedAll($this->details($it))) {
            return;
        }
        $service->closeRefused([$sku => $it['cid'] ? (int) $it['cid'] : null], auth()->user());
        $this->exportNote = null;
        $this->forget();
    }

    /** «Прекратить сбор» у позиции: работа с поставщиками завершена, в 1С ничего не переносим. */
    public function stopCollection(string $sku, PriceActualizationService $service): void
    {
        $it = $this->screenItems()->firstWhere('sku', $sku);
        if ($it === null) {
            $this->dispatch('toast', type: 'error', message: 'Позиция не найдена — обновите страницу.');

            return;
        }
        $service->stop($sku, $it['cid'] ? (int) $it['cid'] : null, auth()->user());
        $this->exportNote = null;
        $this->forget();
        $this->dispatch('toast', type: 'success', message: $sku.': сбор цен прекращён, в 1С ничего не выгружено. Вернётся, если придёт новое предложение.');
    }

    /** «Убрать, где отказали все» — все такие позиции раздела «Ждём ответа и отказы» (по фильтру «Чьи запросы»). */
    public function closeAllRefused(PriceActualizationService $service): void
    {
        $map = $this->refusedItems()->mapWithKeys(fn ($it) => [(string) $it['sku'] => $it['cid'] ? (int) $it['cid'] : null])->all();
        if ($map === []) {
            return;
        }
        $n = $service->closeRefused($map, auth()->user());
        $this->exportNote = 'Убрано '.$n.' поз., где отказали все поставщики. Вернутся, если придёт предложение или их запросят снова.';
        $this->forget();
    }

    /** Все позиции на экране: новое, готово, ждём. */
    public function screenItems(): Collection
    {
        return $this->newItems->merge($this->readyList)->merge($this->waitItems);
    }

    /** Вид «по запросам»: позиции одной заявки рядом. */
    public function sorted(Collection $items): Collection
    {
        if ($this->view !== 'request') {
            return $items;
        }

        return $items->sortBy(fn ($it) => $it['offers']->map(fn ($r) => $r['request']?->internal_code)->filter()->min() ?? 'я')->values();
    }

    /**
     * Решение по позиции: buy — выбран поставщик из её предложений, ignore — все предложения
     * отмечены «Игнорировать», ask — задан уточняющий вопрос, open — решения нет.
     *
     * @return array{state:string, chosen:?int}
     */
    public function stateOf(array $it): array
    {
        $key = $it['ckey'] ?? $it['cid'];
        $choice = $key ? $this->choices->get($key) : null;
        $ids = $it['offers']->pluck('id')->all();
        $chosen = $choice && $choice->source === 'quoteparts' && in_array((int) $choice->offer_ref, $ids, true) ? (int) $choice->offer_ref : null;
        // Выбрана цена из письма (MailPriceOffers): «m{id}» — не путается с номерами предложений QuoteParts.
        if ($chosen === null && $choice && $choice->source === 'email' && ($it['mail'] ?? collect())->contains('id', (int) $choice->offer_ref)) {
            $chosen = 'm'.(int) $choice->offer_ref;
        }
        $live = $it['offers']->reject(fn ($r) => $r['stale']);

        return ['chosen' => $chosen, 'state' => match (true) {
            $chosen !== null => 'buy',
            $live->isNotEmpty() && $live->every(fn ($r) => $r['ignored']) => 'ignore',
            $live->contains(fn ($r) => isset($this->clarifications[$r['id']])) => 'ask',
            default => 'open',
        }];
    }

    /**
     * Нижняя панель: сколько решено в «Готово», МОЙ список выгрузки и его сумма, что выгружать.
     * Позиции в чужих списках в «Добавить все» не попадают — их добавляют по одной.
     *
     * @return array{done:int, total:int, inList:int, sum:float, addable:Collection}
     */
    #[Computed]
    public function bar(): array
    {
        $ready = $this->readyList;
        $list = $this->positions->filter(fn (PricePosition $p) => $p->inExportOf(auth()->id()));
        $choices = app(SupplierChoiceService::class)->forKeys($list->map(fn (PricePosition $p) => SupplierChoiceService::itemKey($p->catalog_item_id, $p->sku)));
        $sum = $list->sum(function (PricePosition $p) use ($choices) {
            $c = $choices->get(SupplierChoiceService::itemKey($p->catalog_item_id, $p->sku));
            $rub = $c ? IqotCurrencyConverter::toRub($c->price !== null ? (float) $c->price : null, $c->currency) : null;

            return $rub && $rub['known'] ? (float) $rub['rub'] : 0.0;
        });

        return [
            'done' => $ready->filter(fn ($it) => $this->stateOf($it)['state'] !== 'open')->count(),
            'total' => $ready->count(),
            'inList' => $list->count(),
            'sum' => $sum,
            'addable' => $this->newItems->merge($ready)
                ->filter(fn ($it) => ($it['ckey'] ?? $it['cid']) && $this->stateOf($it)['chosen'] !== null && ! ($this->positions->get($it['sku'])?->in_export_at))
                ->values(),
        ];
    }

    /** Раскрытые карточки: позиция каталога и последнее изменение её цены. */
    #[Computed]
    public function openCards(): array
    {
        if ($this->openItems === []) {
            return [];
        }
        $cards = CatalogItem::query()->whereIn('id', $this->openItems)->get()->keyBy('id');
        $pcs = \App\Models\CatalogPriceChange::query()->whereIn('catalog_item_id', $this->openItems)
            ->orderByDesc('changed_at')->orderByDesc('id')->get()->unique('catalog_item_id')->keyBy('catalog_item_id');

        return $cards->map(fn ($c) => ['cat' => $c, 'pc' => $pcs->get($c->id)])->all();
    }

    /** @return array<string, mixed> */
    private static function row(QuotePartsOffer $o, ?string $draftName = null): array
    {
        $ci = $o->catalogItem;
        // Цена нашей единицы (пересчёт снабжения, M31632) и с НДС — в сравнение, «лучшее», метку единицы и выгрузку.
        $factor = $o->unitFactor() * $o->vatFactor();
        $rub = IqotCurrencyConverter::toRub($o->exportPrice(), $o->currency);
        $purchase = $ci?->purchase_price !== null ? (float) $ci->purchase_price : null;

        return [
            'id' => $o->id,
            'at' => $o->remote_updated_at ?? $o->created_at,
            // Перенесённое с другой позиции — когда перенесли: у завершённой позиции оно «новое».
            'created' => $o->arrivedAt(),
            'handmade' => $o->isHandmade(),
            // Перенесено с другой позиции / внесено вручную (24.12.2026).
            'moved' => $o->movedNote(),
            'entered' => $o->isEntered(),
            'request_id' => $o->request_id,
            'request' => $o->request,
            'rfq_tag' => $o->rfq_tag,
            'cid' => $o->catalog_item_id,
            'sku' => $ci?->sku ?? $o->sku,
            // Новый товар (T-…) — название из заявки, иначе как назвал поставщик.
            'name' => $ci?->name ?? $draftName ?? ($o->product_name ?: null),
            'supplier' => (string) ($o->supplier_name ?: $o->supplier_key),
            // Цена агента — от какого реального поставщика (UniSystem → Sicor).
            'origin' => $o->origin_supplier,
            // Под каким поставщиком цена агента уйдёт в 1С; null — не указан.
            'export_supplier' => $o->export_supplier_key !== null ? ['name' => (string) $o->export_supplier_name, 'agent' => ! $o->hasConcreteSupplier()] : null,
            // Рублёвая цена без НДС: прибавлен ли НДС для 1С и что назвал поставщик.
            'vat' => $o->isQuotedWithoutVat() ? ['percent' => $o->vat_percent !== null ? (float) $o->vat_percent : null, 'supplier_price' => $o->hasVatAdded() && $o->price !== null ? (float) $o->price : null] : null,
            'key' => $o->supplier_key,
            'counts' => $o->countsAsItemPrice(),
            'rfq_remote_id' => $o->rfq_remote_id,
            'clarify_asked_at' => $o->clarify_asked_at,
            'clarify_cleared_at' => $o->clarify_cleared_at,
            'source' => $o->source_type,
            'kind' => $o->kind ?? 'original',
            'product' => $o->offeredWhat(),
            'review' => $o->review_status,
            'ignored' => $o->ignored_at !== null,
            // Комментарий в выгрузке 1С: поправленный снабжением или собранный.
            // Собранный комментарий строится в строке на экране (_po-offer): по всем 1 757 предложениям — зря (30.11.2026).
            'export_comment' => $o->export_comment,
            'offer' => $o,
            'comment_edited' => $o->export_comment !== null,
            'tiers' => array_map(fn ($t) => isset($t['price']) ? ['price' => (float) $t['price'] * $factor] + $t : $t, (array) ($o->tiers ?? [])),
            'price' => $o->exportPrice(),
            // Пересчёт на нашу единицу: цена поставщика как есть и «за from — нужна за to».
            'unit' => $o->hasUnitConversion() ? ['from' => (float) $o->unit_from_qty, 'to' => (float) $o->unit_to_qty, 'supplier_price' => (float) $o->price] : null,
            // Цена для 1С вручную: в строке — она, цена поставщика — строкой ниже.
            'manual' => $o->hasManualPrice() ? ['supplier_price' => $o->price !== null ? (float) $o->price : null] : null,
            'price_for_qty' => $o->price_for_qty !== null ? (float) $o->price_for_qty : null,
            'currency' => $o->currency,
            'rub' => $rub['known'] ? $rub['rub'] : null,
            'lead' => $o->lead_time_days,
            'valid' => $o->valid_until,
            'note' => $o->note,
            // Как поставщик называет предлагаемый товар (любой вид), 11.11.2026.
            'description' => $o->description,
            // Фото товара от поставщика (лежат в QuoteParts, сотруднику — через mzcorp).
            'photos' => $o->remote_id && (int) $o->photos > 0
                ? array_map(fn ($i) => route('quoteparts.offer-photo', [$o->remote_id, $i]), range(0, (int) $o->photos - 1))
                : [],
            // Поставщик писал по-китайски — выше перевод; оригинал по наведению.
            'original' => array_filter((array) ($o->original_texts ?? [])),
            'stale' => ! $o->isUsable(),
            // Цена за кусок / упаковку («цена за 135 m (≈ 239,67 RUB за m)») и базис поставки («EXW Europe»).
            'price_for' => $o->priceForNote(),
            'incoterm' => trim($o->incoterm.' '.$o->incoterm_place) ?: null,
            // Отличается от последней закупки больше чем в 5 раз — похоже на цену за упаковку, кусок или не тот товар.
            'unit_check' => self::unitCheck($rub['known'] ? (float) $rub['rub'] : null, $purchase, ! $o->hasUnitConversion() && $o->price_for_qty !== null ? (float) $o->price_for_qty : null),
            'purchase' => $purchase,
            'sale' => $ci?->price !== null ? (float) $ci->price : null,
            'actual' => (bool) ($ci?->is_price_actual ?? false),
            // С закупкой не сравниваем: в ней логистика и таможня, цена поставщика — без них.
        ];
    }

    /**
     * Метка «проверьте единицу»: цена в ₽ (за единицу, если поставщик дал цену за кусок / упаковку) отличается от
     * последней закупки больше чем в 5 раз. Канат Драко M24638 — 32 355 ₽ за кусок 135 м при закупке 286 ₽/м (17.11.2026).
     * Закупка — с логистикой и таможней, поэтому порог грубый: ловим ошибку единицы, а не разницу цен.
     */
    public static function unitCheck(?float $rub, ?float $purchase, ?float $forQty): ?string
    {
        if ($rub === null || $rub <= 0 || $purchase === null || $purchase <= 0) {
            return null;
        }
        $ratio = ($forQty !== null && $forQty > 1 ? $rub / $forQty : $rub) / $purchase;

        return match (true) {
            $ratio > self::UNIT_CHECK_RATIO => 'в '.number_format($ratio, 0, ',', ' ').' раз дороже последней закупки',
            $ratio < 1 / self::UNIT_CHECK_RATIO => 'в '.number_format(1 / $ratio, 0, ',', ' ').' раз дешевле последней закупки',
            default => null,
        };
    }

    public function render()
    {
        if ($this->requestId !== null) {
            return view('livewire.quoteparts.price-offers-card');
        }
        if (! array_key_exists($this->view, self::VIEWS)) {
            $this->view = $this->view === 'list' ? 'item' : 'request';
        }

        return view('livewire.quoteparts.price-offers');
    }
}
