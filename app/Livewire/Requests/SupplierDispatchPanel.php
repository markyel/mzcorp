<?php

namespace App\Livewire\Requests;

use App\Livewire\Concerns\AnswersQuotePartsSuppliers;
use App\Models\QuotePartsRfq;
use App\Services\Procurement\RequestSupplierOverview;
use App\Services\Supplier\SupplierOrganizationService;
use App\Enums\Role;
use App\Models\CatalogItem;
use App\Models\Request as RequestModel;
use App\Models\RequestItem;
use App\Models\Supplier;
use App\Services\Supplier\SupplierDispatchService;
use App\Services\Supplier\SupplierMatchService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Таб «Поставщики» карточки заявки (Фаза 3.2, по образцу LazyLift SmartDispatch).
 * Список позиций (неактуальные цены выделены) → чекбоксы выбора → подобранные
 * поставщики по матрице + ручное добавление любых из реестра → превью письма
 * (каталожное название при M-SKU + OEM) + вложения (файлы заявки / с диска) →
 * рассылка. Каждому поставщику — письмо с его позициями из ящика менеджера.
 */
class SupplierDispatchPanel extends Component
{
    use AnswersQuotePartsSuppliers;
    use WithFileUploads;

    public int $requestId;

    /** item_id => bool — позиции для запроса. */
    public array $selectedItems = [];

    /** request_item_id => bool — прикрепить фото каталожной позиции к RFQ. */
    public array $attachPhoto = [];

    /** supplier_id => bool — кому слать. */
    public array $selectedSuppliers = [];

    /** Доп. поставщики, добавленные вручную (вне матча). */
    public array $addedSupplierIds = [];

    public string $supplierSearch = '';

    /** Развёрнутые карточки товара (catalog_item_id) — с историей поставщиков. */
    public array $openCards = [];

    /** Обращение в начале письма (рус.); {поставщик} подставляется персонально. */
    public string $greeting = 'Здравствуйте, {поставщик}!';

    /** Обращение для англоязычных поставщиков. */
    public string $greetingEn = 'Hello {поставщик},';

    /** Вступительная фраза перед таблицей позиций (рус., редактируемая). */
    public string $intro = \App\Services\QuoteParts\QuotePartsRfqService::LETTER_INTRO_RU;

    public string $introEn = \App\Services\QuoteParts\QuotePartsRfqService::LETTER_INTRO_EN;

    /** Заключительная фраза после позиций (рус., редактируемая). */
    public string $closing = \App\Services\QuoteParts\QuotePartsRfqService::LETTER_CLOSING_RU;

    public string $closingEn = \App\Services\QuoteParts\QuotePartsRfqService::LETTER_CLOSING_EN;

    /** item_id => отредактированное название позиции для письма (рус. версия). */
    public array $editedNames = [];

    /** item_id => название для письма на английском (каталог → name_en, иначе LLM-перевод). */
    public array $editedNamesEn = [];

    /** item_id => артикул/OEM (распознанный бывает некорректным — правится). */
    public array $editedOem = [];

    /** item_id => количество строкой (число + ед., рус.). */
    public array $editedQty = [];

    /** item_id => количество строкой для англоязычных (ед. переведена: pcs. и т.п.). */
    public array $editedQtyEn = [];

    public string $note = '';

    /** attachment_id => bool — файлы заявки для вложения. */
    public array $selectedAttachments = [];

    /** @var array<int, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile> */
    public array $newFiles = [];

    /**
     * Что из формы хранит черновик (SupplierDispatchDraft). Загруженные с
     * компьютера файлы (newFiles) — временные, в черновик не попадают.
     */
    private const DRAFT_FIELDS = [
        'selectedItems', 'attachPhoto', 'selectedSuppliers', 'addedSupplierIds',
        'greeting', 'greetingEn', 'intro', 'introEn', 'closing', 'closingEn',
        'editedNames', 'editedNamesEn', 'editedOem', 'editedQty', 'editedQtyEn',
        'note', 'selectedAttachments',
    ];

    /** Отпечаток формы на момент последнего сохранения черновика: изменилась — сохраняем. */
    public string $draftHash = '';

    /** Когда черновик сохранён (для подписи в форме), null — черновика нет. */
    public ?string $draftSavedAt = null;

    public function mount(RequestModel $request): void
    {
        $this->requestId = $request->id;

        // Персональные тексты письма поставщику: если менеджер их сохранял —
        // подставляем вместо системного дефолта (NULL = дефолт остаётся).
        $user = auth()->user();
        if ($user !== null) {
            if (filled($user->supplier_intro_ru)) {
                $this->intro = $user->supplier_intro_ru;
            }
            if (filled($user->supplier_intro_en)) {
                $this->introEn = $user->supplier_intro_en;
            }
            if (filled($user->supplier_closing_ru)) {
                $this->closing = $user->supplier_closing_ru;
            }
            if (filled($user->supplier_closing_en)) {
                $this->closingEn = $user->supplier_closing_en;
            }
        }

        // По умолчанию: выбираем позиции с НЕАКТУАЛЬНОЙ ценой (основной кейс
        // refresh) + заполняем редактируемые названия (каталог/клиент).
        foreach ($this->items() as $it) {
            if ($it['price_stale']) {
                $this->selectedItems[$it['id']] = true;
            }
            $this->editedNames[$it['id']] = $it['name'];
            $this->editedNamesEn[$it['id']] = $it['en_name'];
            $this->editedOem[$it['id']] = (string) ($it['oem'] ?? '');
            // Количество по умолчанию НЕ подставляем из заявки — RFQ поставщику
            // просит цену/наличие без привязки к количеству. Пустая строка =
            // override в «пусто» → itemQty вернёт null (в письме кол-ва нет).
            // Менеджер при желании впишет количество вручную. (Фидбэк 2026-08.)
            $this->editedQty[$it['id']] = '';
            $this->editedQtyEn[$it['id']] = '';
        }

        $this->restoreDraft();
        // Черновик с англоязычным поставщиком: английские названия — сразу, а не только при смене выбора.
        if ($this->englishNameGaps !== []) {
            $this->autoTranslateIfEnglish();
        }
        $this->draftHash = $this->draftFingerprint();
    }

    /* ------------------------------ Черновик ------------------------------ */

    /**
     * Черновик запроса: переход на другую вкладку заявки удаляет компонент, и
     * всё выбранное и написанное пропадало (заказчик, 13.10.2026). Сохраняем
     * форму после каждого запроса, где она изменилась, и восстанавливаем при
     * возврате. Позиции, которых в заявке больше нет, отбрасываем.
     */
    public function dehydrate(): void
    {
        if (auth()->id() === null) {
            return;
        }
        $hash = $this->draftFingerprint();
        if ($hash === $this->draftHash) {
            return;
        }
        $draft = \App\Models\SupplierDispatchDraft::query()->updateOrCreate(
            ['request_id' => $this->requestId, 'user_id' => auth()->id()],
            ['payload' => $this->draftPayload()],
        );
        $this->draftHash = $hash;
        $this->draftSavedAt = $draft->updated_at?->timezone('Europe/Moscow')->format('d.m H:i');
    }

    /** Сбросить черновик — форма вернётся к начальному виду. */
    public function resetDraft()
    {
        \App\Models\SupplierDispatchDraft::query()
            ->where('request_id', $this->requestId)->where('user_id', auth()->id())->delete();

        return $this->redirect(route('requests.show', ['request' => $this->requestId, 'tab' => 'suppliers']), navigate: false);
    }

    private function restoreDraft(): void
    {
        $draft = \App\Models\SupplierDispatchDraft::query()
            ->where('request_id', $this->requestId)->where('user_id', auth()->id())->first();
        if ($draft === null) {
            return;
        }
        $data = (array) $draft->payload;
        $itemIds = array_flip(array_map('intval', array_column($this->items(), 'id')));
        $perItem = ['selectedItems', 'attachPhoto', 'editedNames', 'editedNamesEn', 'editedOem', 'editedQty', 'editedQtyEn'];
        // Название позиции поменяли в карточке после черновика — названия из черновика (и их перевод) устарели:
        // MZ2026-04803 (09.12.2026) — менеджер исправил «Отводной блок…», а письмо уходило со старым английским.
        $renamed = self::renamedSinceDraft($data, array_column($this->items(), 'name', 'id'));
        $renamedEn = self::englishChangedSinceDraft($data, array_column($this->items(), 'en_name', 'id'));
        foreach (self::DRAFT_FIELDS as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            $value = $data[$field];
            if (in_array($field, $perItem, true)) {
                $value = array_intersect_key((array) $value, $itemIds);
                if (in_array($field, ['editedNames', 'editedNamesEn'], true)) {
                    $value = array_diff_key($value, array_flip($renamed), $field === 'editedNamesEn' ? array_flip($renamedEn) : []);
                }
                $this->{$field} = array_replace($this->{$field}, $value);
                if ($field === 'selectedItems') {
                    // Снятые в черновике галочки — тоже выбор менеджера.
                    $this->selectedItems = array_replace(array_fill_keys(array_keys($this->selectedItems), false), $value);
                }

                continue;
            }
            $this->{$field} = is_array($this->{$field}) ? (array) $value : (string) $value;
        }
        $this->draftSavedAt = $draft->updated_at?->timezone('Europe/Moscow')->format('d.m H:i');
    }

    /**
     * Позиции, чьё английское название подготовили или поправили в карточке после черновика: действует новое.
     * Черновик, сохранённый до этой отметки (без baseNamesEn), своих английских названий не теряет.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<int|string, string>  $current  item_id => английское название позиции сейчас
     * @return list<int>
     */
    public static function englishChangedSinceDraft(array $draft, array $current): array
    {
        $base = (array) ($draft['baseNamesEn'] ?? []);
        $out = [];
        foreach ($current as $id => $name) {
            if (array_key_exists($id, $base) && trim((string) $base[$id]) !== trim((string) $name) && \App\Support\EnglishText::isEnglish($name)) {
                $out[] = (int) $id;
            }
        }

        return $out;
    }

    /**
     * Позиции, чьё название в карточке изменилось после черновика: черновик помнит название, от которого сделан
     * (baseNames). Черновик старше этой отметки — по его русскому названию: не совпадает с карточкой — устарело.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<int|string, string>  $current  item_id => название позиции сейчас
     * @return list<int>
     */
    public static function renamedSinceDraft(array $draft, array $current): array
    {
        $base = (array) ($draft['baseNames'] ?? $draft['editedNames'] ?? []);
        $out = [];
        foreach ($current as $id => $name) {
            if (array_key_exists($id, $base) && trim((string) $base[$id]) !== trim((string) $name)) {
                $out[] = (int) $id;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function draftPayload(): array
    {
        $out = [];
        foreach (self::DRAFT_FIELDS as $field) {
            $out[$field] = $this->{$field};
        }
        // От какого названия позиции сделан черновик (renamedSinceDraft).
        $out['baseNames'] = array_column($this->items(), 'name', 'id');
        $out['baseNamesEn'] = array_column($this->items(), 'en_name', 'id');

        return $out;
    }

    private function draftFingerprint(): string
    {
        return md5((string) json_encode($this->draftPayload()));
    }

    /**
     * Сохранить текущий вступительный/завершающий текст как персональный
     * дефолт менеджера. В следующий раз он подставится в mount() вместо
     * системного. Пустое значение сбрасывает персональный (вернёт дефолт).
     *
     * @param  'intro'|'closing'  $which
     * @param  'ru'|'en'  $lang
     */
    public function savePersonalText(string $which, string $lang): void
    {
        $user = auth()->user();
        if ($user === null) {
            return;
        }
        $lang = $lang === 'en' ? 'en' : 'ru';

        $map = [
            'intro' => [
                'prop' => $lang === 'en' ? 'introEn' : 'intro',
                'col' => $lang === 'en' ? 'supplier_intro_en' : 'supplier_intro_ru',
            ],
            'closing' => [
                'prop' => $lang === 'en' ? 'closingEn' : 'closing',
                'col' => $lang === 'en' ? 'supplier_closing_en' : 'supplier_closing_ru',
            ],
        ];
        if (! isset($map[$which])) {
            return;
        }

        $value = trim((string) $this->{$map[$which]['prop']});
        $user->update([$map[$which]['col'] => $value === '' ? null : $value]);

        $this->dispatch('toast', message: $value === ''
            ? 'Текст сброшен к системному по умолчанию'
            : 'Сохранено как ваш текст по умолчанию', type: 'success');
    }

    /* ------------------------ Фоновая рассылка ------------------------ */

    /**
     * Ход фоновой рассылки по заявке (SendSupplierDispatchJob): показываем, пока идёт, и два
     * часа после — чтобы было видно, что ушло и что отсеяно как повтор.
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function dispatchRun(): ?array
    {
        $run = app(\App\Services\Supplier\SupplierDispatchRuns::class)->current($this->requestId);
        if ($run === null) {
            return null;
        }
        $active = in_array($run['status'], ['queued', 'running'], true);

        return $active || \Illuminate\Support\Carbon::parse($run['updated_at'])->gt(now()->subHours(2)) ? $run + ['active' => $active] : null;
    }

    /* -------------- Обзор вкладки (дизайн «Request — Поставщики») -------------- */

    /** Сводка, сравнение цен, поставщики и переписка, вопросы — письма и QuoteParts вместе. */
    #[Computed]
    public function overview(): RequestSupplierOverview
    {
        return RequestSupplierOverview::for($this->requestId);
    }

    /** Цену внесли вручную или предложение перенесли (OfferDialog): блок цен мог только что появиться. */
    #[\Livewire\Attributes\On('qp-offers-changed')]
    public function onOffersChanged(): void
    {
        unset($this->overview, $this->handmadePrices);
    }

    /** Поставщик прислал цену, фото или вопрос, пока вкладка открыта (SupplierNewsWatch): форму запроса не трогаем. */
    #[\Livewire\Attributes\On('supplier-news')]
    public function onSupplierNews(): void
    {
        unset($this->overview, $this->handmadePrices, $this->quotePartsSent, $this->sentInquiries, $this->supplierCorrespondence, $this->offersByPosition);
    }

    /**
     * Артикулы позиций заявки (M-… и коды новых позиций T-…) и есть ли по ним внесённые вручную или перенесённые
     * предложения: поставщиков по заявке могли не спрашивать вовсе, а цена известна (24.12.2026).
     *
     * @return array{skus: list<string>, any: bool}
     */
    #[Computed]
    public function handmadePrices(): array
    {
        $skus = RequestItem::query()->where('request_id', $this->requestId)->where('is_active', true)->with('catalogItem:id,sku')->get()
            ->flatMap(fn (RequestItem $i) => [(string) $i->catalogItem?->sku, (string) $i->quoteparts_code])->filter()->unique()->values()->all();

        return ['skus' => $skus, 'any' => $skus !== [] && \App\Models\QuotePartsOffer::query()->usable()
            ->where(fn ($q) => $q->whereNotNull('entered_by_user_id')->orWhereNotNull('moved_at'))
            ->where(fn ($q) => $q->whereIn('sku', $skus)->orWhereIn('moved_from_sku', $skus))->exists()];
    }

    /**
     * «Выбрать» в сравнении цен: цена этой строки — для 1С (выбор снабжения по позиции, общий с
     * «Актуализацией цен»). Повторное нажатие на выбранную — снять. Копия / аналог из QuoteParts
     * при выборе принимаются как цена позиции.
     */
    public function pickPrice(int $itemId, string $rowId): void
    {
        abort_unless($this->canDispatch, 403);
        $pos = collect($this->overview->comparison())->firstWhere('item_id', $itemId);
        $row = $pos ? collect($pos['rows'])->firstWhere('id', $rowId) : null;
        if ($pos === null || $row === null || ($row['state'] ?? '') !== 'priced' || ! $pos['cid'] || ! ($row['key'] ?? null)) {
            return;
        }
        $choices = app(\App\Services\Procurement\SupplierChoiceService::class);
        if ($pos['chosen'] === $rowId) {
            $choices->clear((int) $pos['cid']);
        } elseif ($row['source'] === 'quoteparts' && $row['ref']) {
            try {
                app(\App\Services\QuoteParts\PriceActualizationService::class)->choose(\App\Models\QuotePartsOffer::query()->findOrFail($row['ref']), auth()->user());
            } catch (\DomainException $e) {
                $this->dispatch('toast', type: 'error', message: $e->getMessage());

                return;
            }
        } else {
            $choices->choose((int) $pos['cid'], (string) $row['key'], [
                'supplier' => (string) $row['supplier'], 'price' => (float) $row['price'], 'currency' => $row['currency'],
                'source' => 'email', 'ref' => (int) $row['ref'],
            ], auth()->user());
        }
        unset($this->overview);
    }

    /** В блоке предложений (PriceOffers в режиме заявки) выбрали / сняли поставщика — пересчитать нижнюю полосу. */
    #[\Livewire\Attributes\On('price-choice-changed')]
    public function onPriceChoiceChanged(): void
    {
        unset($this->overview);
        $this->exportNote = null;
    }

    /** Итог последней выгрузки в 1С — в нижней панели. */
    public ?string $exportNote = null;

    /**
     * «Выгрузить в 1С»: позиции заявки с выбранной ценой — все цены поставщиков по ним, выбранная — 1
     * в колонке «Выбор» (тот же формат, что «Актуализация цен»). Файл сразу скачивается и остаётся в истории.
     */
    public function exportPrices(\App\Services\Procurement\PriceExportService $exports, bool $finish = false)
    {
        abort_unless($this->canDispatch, 403);
        $rows = $this->overview->exportPrices();
        if ($rows->isEmpty()) {
            $this->dispatch('toast', type: 'error', message: 'Нет позиций с выбранной ценой — нажмите «Закупаем здесь» у предложения позиции.');

            return null;
        }
        try {
            $export = $exports->exportRequestPrices($rows, (string) RequestModel::query()->whereKey($this->requestId)->value('internal_code'), auth()->user());
        } catch (\Throwable $e) {
            report($e);
            $this->dispatch('toast', type: 'error', message: 'Не удалось сформировать выгрузку: '.mb_substr($e->getMessage(), 0, 300));

            return null;
        }
        $this->exportNote = 'Выгружено в 1С: '.$rows->pluck('sku')->unique()->count().' поз., '.$rows->count().' цен · '.now()->timezone(config('app.timezone'))->format('H:i');
        if ($finish) {
            $n = app(\App\Services\QuoteParts\PriceActualizationService::class)->finish($this->overview->chosenPositions(), auth()->user(), $export);
            $this->exportNote = 'Выгружено в 1С и сбор цен завершён: '.$n.' поз. · '.now()->timezone(config('app.timezone'))->format('H:i');
            unset($this->overview);
        }

        return Storage::disk(config('procurement.price_export.disk', 'local'))->download($export->file_path, basename($export->file_path));
    }

    /**
     * «Завершить сбор цен» без выгрузки: позиции с выбранной ценой уходят из «Актуализации цен»
     * (вернутся с новым предложением). В заявке цены остаются.
     */
    public function finishPrices(\App\Services\QuoteParts\PriceActualizationService $service): void
    {
        abort_unless($this->canDispatch, 403);
        $positions = $this->overview->chosenPositions();
        if ($positions === []) {
            $this->dispatch('toast', type: 'error', message: 'Нет позиций с выбранной ценой — нажмите «Закупаем здесь» у предложения позиции.');

            return;
        }
        $n = $service->finish($positions, auth()->user());
        $this->exportNote = 'Сбор цен завершён: '.$n.' поз. убрано из «Актуализации цен» · '.now()->timezone(config('app.timezone'))->format('H:i');
        unset($this->overview);
    }

    /** «Обновить» у поставщика QuoteParts: свежий снимок запроса. */
    public function refreshQuotePartsRfq(int $id, \App\Services\QuoteParts\QuotePartsRfqService $service): void
    {
        try {
            $service->refresh($this->quotePartsRfqForAnswer($id));
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'QuoteParts не ответил: '.mb_substr($e->getMessage(), 0, 150));
        }
        unset($this->overview);
    }

    /** «Спросить клиента»: черновик письма клиенту с открытыми вопросами поставщиков — в редакторе. */
    public function askClientAboutQuotePartsQuestions(int $rfqId, \App\Services\QuoteParts\QuotePartsRfqService $service): void
    {
        abort_unless($this->canAnswerQuoteParts(), 403);
        try {
            $draft = $service->clientDraft($this->quotePartsRfqForAnswer($rfqId), [], auth()->user());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: mb_substr($e->getMessage(), 0, 300));

            return;
        }
        $this->dispatch('open-draft', draftId: $draft->id, requestId: $this->requestId);
    }

    protected function quotePartsRfqForAnswer(int $id): QuotePartsRfq
    {
        return QuotePartsRfq::query()->where('request_id', $this->requestId)->findOrFail($id);
    }

    protected function afterQuotePartsAnswer(): void
    {
        unset($this->overview);
    }

    /* ----------------------- Уже отправленные запросы --------------------- */

    /**
     * Поставщики, которым по заявке ушёл запрос через QuoteParts: строкой на поставщика, как
     * запросы рассылки в «Запросы отправлены».
     *
     * @return \Illuminate\Support\Collection<int, array{key:string, rfq_id:int, tag:?string, supplier:string, items:int, letters:int, status:string, by:?string, at:mixed}>
     */
    #[Computed]
    public function quotePartsSent(): \Illuminate\Support\Collection
    {
        $rfqs = \App\Models\QuotePartsRfq::query()->where('request_id', $this->requestId)->with('createdBy:id,name')->latest('id')->get();
        $names = app(\App\Services\QuoteParts\QuotePartsRfqService::class)->supplierNames($rfqs);

        return $rfqs->flatMap(fn ($rfq) => collect($rfq->snapshot['suppliers'] ?? [])->map(fn ($s) => [
            'key' => $rfq->id.'-'.($s['external_id'] ?? ''),
            'rfq_id' => $rfq->id,
            'tag' => $rfq->tag,
            'supplier' => (string) ($names[$s['external_id'] ?? ''] ?? ($s['external_id'] ?? '—')),
            'items' => count($s['lines'] ?? []),
            'letters' => count($s['letters'] ?? []) + count($s['thread'] ?? []),
            'status' => ($rfq->snapshot['status'] ?? $rfq->status) === 'closed' ? 'closed' : (string) ($s['status'] ?? 'pending'),
            'asked' => collect($s['lines'] ?? [])->contains('status', 'question'),
            'by' => $rfq->createdBy?->name,
            'at' => ! empty($s['sent_at']) ? \Illuminate\Support\Carbon::parse($s['sent_at']) : $rfq->created_at,
        ]))->values();
    }

    /**
     * Запросы расценки по этой заявке (кому уже отправлено + сколько позиций).
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\SupplierInquiry>
     */
    #[Computed]
    public function sentInquiries()
    {
        return \App\Models\SupplierInquiry::query()
            ->where('related_request_id', $this->requestId)
            ->withCount(['items', 'messages'])
            ->with('createdBy:id,name')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Лента всей переписки с поставщиками по заявке — она живёт здесь, а не в
     * клиентском треде: письма запросов этой заявки, ответы поставщиков и
     * копии на rfq@, в том числе не привязанные к запросу. Одно письмо,
     * пойманное в двух ящиках (rfq@ и «Отправленные»), — одной строкой.
     *
     * @return list<array{id:int, at:?\Illuminate\Support\Carbon, ours:bool, who:string, subject:string, snippet:string, body:string, inquiry_id:?int, attachments:list<array{id:int, name:string}>}>
     */
    #[Computed]
    public function supplierCorrespondence(): array
    {
        $inquiryIds = $this->sentInquiries->pluck('id')->map(fn ($id) => (int) $id)->all();
        $ccEmail = app(\App\Services\Mail\SupplierCcInboxService::class)->inboxEmail();
        $ccMailboxIds = \App\Models\Mailbox::query()->whereRaw('LOWER(email) = ?', [$ccEmail])->pluck('id')->all() ?: [0];

        // Без raw_source: письма с крупными вложениями весят десятки МБ — вкладка падала по памяти (MZ2026-04935,
        // 6 писем, 66 МБ исходников, 14.12.2026).
        $messages = \App\Models\EmailMessage::query()
            ->withoutRawSource()
            ->where('is_draft', false)
            ->where(function ($q) use ($inquiryIds, $ccMailboxIds) {
                if ($inquiryIds !== []) {
                    $q->whereIn('supplier_inquiry_id', $inquiryIds);
                }
                $q->orWhere(fn ($w) => $w->where('related_request_id', $this->requestId)
                    ->where(fn ($c) => $c->where('category', \App\Enums\EmailCategory::SupplierReply->value)
                        ->orWhereIn('mailbox_id', $ccMailboxIds)));
            })
            ->whereRaw("(detected_artifacts->>'cross_mailbox_copy_of') IS NULL")
            ->with(['attachments' => fn ($a) => $a->select('id', 'email_message_id', 'filename', 'mime_type', 'size_bytes', 'content_id', 'is_inline')])
            ->orderByRaw('sent_at IS NULL, sent_at DESC')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        $internal = app(\App\Services\Mail\InternalSenderDetector::class);
        $cleaner = app(\App\Services\Mail\EmailTextCleanerService::class);

        return $messages
            ->groupBy(fn ($m) => $m->message_id ? mb_strtolower((string) $m->message_id) : 'id'.$m->id)
            ->map(fn ($copies) => $copies->sortByDesc(fn ($m) => $m->supplier_inquiry_id !== null ? 1 : 0)->first())
            ->sortByDesc(fn ($m) => $m->sent_at?->getTimestamp() ?? 0)
            ->values()
            ->map(function ($m) use ($internal, $cleaner) {
                // Копия ответа поставщика, пересланная QuoteParts с нашего ящика (orders@ / myzip@quoteparts.net),
                // — письмо поставщика, не наше: «Eve.candice@evelevator.com через orders@» (M-2026-20764).
                $qpCopyOf = self::quotePartsCopySender($m);
                $ours = $qpCopyOf === null && ($m->direction === \App\Enums\MailDirection::Outbound || $internal->detect($m) !== null);
                $to = (array) (($m->to_recipients ?? [])[0] ?? []);
                $who = $qpCopyOf ?? ($ours
                    ? trim((string) (($to['name'] ?? '') ?: ($to['email'] ?? '')))
                    : trim((string) ($m->from_name ?: $m->from_email)));
                // Текстовая часть письма бывает обрубком («Hello?» вместо «How many meters you need?» —
                // Jiefeng, запрос #7937): тогда текст из HTML, как в карточке запроса поставщику.
                $body = trim((string) $m->body_plain);
                if ($cleaner->bodyPlainLooksBroken($body) && trim((string) $m->body_html) !== '') {
                    $body = trim($cleaner->htmlToText((string) $m->body_html)) ?: $body;
                }

                return [
                    'id' => (int) $m->id,
                    'at' => $m->sent_at,
                    'ours' => $ours,
                    'who' => trim($who, " \"'") ?: '—',
                    'subject' => (string) ($m->subject ?: '(без темы)'),
                    'snippet' => Str::limit(preg_replace('/\s+/u', ' ', $body) ?? '', 140),
                    'body' => Str::limit($body, 6000),
                    'inquiry_id' => $m->supplier_inquiry_id !== null ? (int) $m->supplier_inquiry_id : null,
                    'attachments' => $m->attachments
                        ->filter(fn ($a) => self::visibleAttachment($a))
                        ->map(fn ($a) => ['id' => (int) $a->id, 'name' => (string) $a->filename, 'kind' => self::attachmentKind($a)])->values()->all(),
                ];
            })
            ->all();
    }

    /**
     * Поставщик, чей ответ QuoteParts переслал копией с нашего ящика: входящее письмо с ящика
     * внесистемных (orders@) или платформы (myzip@quoteparts.net), в имени — «<поставщик> через <ящик>».
     * Не копия — null.
     */
    public static function quotePartsCopySender(\App\Models\EmailMessage $m): ?string
    {
        if ($m->direction !== \App\Enums\MailDirection::Inbound) {
            return null;
        }
        $relays = array_filter(array_map(fn ($v) => mb_strtolower(trim((string) $v)), [
            config('services.quoteparts.offsystem_mailbox'), config('services.quoteparts.platform_mailbox'),
        ]));
        if (! in_array(mb_strtolower(trim((string) $m->from_email)), $relays, true)) {
            return null;
        }
        // Имя бывает разорвано переносом заголовка: «… ч ерез orders@».
        if (preg_match('/^(.+?)\s+ч\s?ерез\s+\S+\s*$/u', trim((string) $m->from_name), $mm) !== 1) {
            return null;
        }

        return trim($mm[1], " \"'") ?: null;
    }

    /** Меньше — значок подписи (логотип, иконки соцсетей), а не фото детали. */
    private const SIGNATURE_IMAGE_BYTES = 15 * 1024;

    /**
     * Показывать ли вложение в ленте переписки с поставщиками.
     *
     * Пометка «встроенное» (Content-Disposition: inline) не значит «часть
     * подписи»: Outlook и Apple Mail помечают так и документы. Кейс
     * M-2026-19160 (14.10.2026): предложение PaulSchaab A_2604319.PDF пришло
     * inline и в ленте не показывалось. Правило как у разбора цен
     * (SupplierOfferParser::extractAttachments): документ — всегда; картинка —
     * если это не значок подписи. Лента показывает письмо текстом, поэтому
     * фото, вставленное поставщиком прямо в текст, иначе не увидеть совсем.
     */
    private static function visibleAttachment(\App\Models\EmailAttachment $a): bool
    {
        if (! $a->is_inline || ! str_starts_with(mb_strtolower((string) $a->mime_type), 'image/')) {
            return true;
        }

        return (int) $a->size_bytes >= self::SIGNATURE_IMAGE_BYTES;
    }

    /** image | pdf | file — по типу или расширению (часть писем приходит без типа). */
    private static function attachmentKind(\App\Models\EmailAttachment $a): string
    {
        $mime = mb_strtolower((string) $a->mime_type);
        $ext = mb_strtolower(Str::afterLast((string) $a->filename, '.'));
        if (str_starts_with($mime, 'image/') || in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true)) {
            return 'image';
        }

        return str_contains($mime, 'pdf') || $ext === 'pdf' ? 'pdf' : 'file';
    }

    /* --------------------------- Расценки (офферы) ------------------------ */

    /**
     * Сводка предложений поставщиков по позициям этой заявки (блок «Расценки»):
     * по каждой запрошенной позиции — лучшая цена + разбивка по поставщикам
     * (цена/срок | отказ | ждём).
     *
     * @return array<int, array{id:int, name:string, oem:?string, best:?float, currency:?string, offers:array<int, array<string,mixed>>, received:int}>
     */
    #[Computed]
    public function offersByPosition(): array
    {
        $items = RequestItem::query()
            ->where('request_id', $this->requestId)
            ->whereHas('supplierInquiryItems')
            ->with([
                'catalogItem:id,name',
                'supplierInquiryItems.inquiry:id,supplier_email,supplier_name',
                'supplierInquiryItems.offers',
            ])
            ->orderBy('position')->get();

        $out = [];
        foreach ($items as $it) {
            $offers = [];
            foreach ($it->supplierInquiryItems as $sii) {
                $o = $sii->offers->first();
                $offers[] = [
                    'supplier' => (string) ($sii->inquiry?->supplier_name ?: $sii->inquiry?->supplier_email ?: '—'),
                    'inquiry_id' => $sii->supplier_inquiry_id,
                    'outcome' => $o?->outcome, // quoted|refused|null(ждём)
                    'price' => $o && $o->outcome === 'quoted' ? $o->price : null,
                    'currency' => $o?->currency,
                    'lead' => $o?->valid_until_text,
                    'refusal' => $o?->refusal_reason,
                ];
            }
            $quoted = collect($offers)->where('outcome', 'quoted')->filter(fn ($x) => $x['price'] !== null);
            $best = $quoted->sortBy('price')->first();
            $out[] = [
                'id' => $it->id,
                'name' => (string) (($it->catalog_item_id ? ($it->catalogItem?->name ?: $it->parsed_name) : $it->parsed_name) ?: '—'),
                'oem' => $it->parsed_article,
                'best' => $best['price'] ?? null,
                'currency' => $best['currency'] ?? null,
                'offers' => $offers,
                'received' => collect($offers)->filter(fn ($x) => $x['outcome'] !== null)->count(),
            ];
        }

        return $out;
    }

    /* ----------------------------- Позиции -------------------------------- */

    /**
     * @return array<int, array{id:int, name:string, client_name:?string, oem:?string, brand:?string, qty:?string, has_catalog:bool, price_stale:bool}>
     */
    #[Computed]
    public function requestedItemIds(): array
    {
        return \App\Models\SupplierInquiryItem::query()
            ->whereHas('inquiry', fn ($q) => $q->where('related_request_id', $this->requestId))
            ->where('status', 'pending')
            ->pluck('request_item_id')->filter()->unique()->values()->all();
    }

    #[Computed]
    public function items(): array
    {
        $requested = $this->requestedItemIds;
        $items = RequestItem::query()
            ->where('request_id', $this->requestId)->where('is_active', true)
            ->with(['brand:id,name', 'catalogItem:id,sku,name,name_en,is_price_actual,brand,brand_article,articles,brands'])
            ->orderBy('position')->get();

        $svc = app(SupplierDispatchService::class);

        return $items->map(function (RequestItem $it) use ($requested, $svc) {
            $catName = $it->catalog_item_id ? ($it->catalogItem?->name ?: null) : null;
            $catNameEn = $it->catalog_item_id ? ($it->catalogItem?->name_en ?: $catName) : null;

            return [
                'id' => $it->id,
                'name' => (string) ($catName ?: $it->parsed_name ?: '—'),
                // EN-дефолт: каталожный name_en, для позиции без карточки — подготовленное во вкладке «Позиции»,
                // иначе формулировка клиента (менеджер переведёт в превью English).
                'en_name' => (string) ($catNameEn ?: $it->englishName() ?: $it->parsed_name ?: '—'),
                'client_name' => $catName && $catName !== $it->parsed_name ? $it->parsed_name : null,
                // Артикул для письма: позиция сматчена с каталогом — OEM из нашей базы (первый
                // внешний, не M-код), иначе распознанный у клиента (SupplierDispatchService::itemOem).
                'oem' => $svc->itemOem($it),
                // Бренд — как артикул: сматчена с каталогом — из нашей базы (SupplierDispatchService::itemBrand).
                'brand' => $svc->itemBrand($it),
                'qty' => $svc->itemQty($it, [], 'ru'),
                'qty_en' => $svc->itemQty($it, [], 'en'),
                'has_catalog' => (bool) $it->catalog_item_id,
                'catalog_item_id' => $it->catalog_item_id ? (int) $it->catalog_item_id : null,
                'price_stale' => $it->catalog_item_id ? ($it->catalogItem && ! $it->catalogItem->is_price_actual) : false,
                'requested' => in_array($it->id, $requested, true),
                'watched' => (bool) $it->price_refresh_watched,
                'discontinued' => (bool) $it->possibly_discontinued,
            ];
        })->all();
    }

    /**
     * Позиции без карточки, у которых M-артикул назван в самом тексте или артикул производителя есть в каталоге, —
     * предложить привязку: иначе запрос уйдёт поставщикам текстом (24.12.2026, CatalogHintService).
     *
     * @return array<int, list<array{card: CatalogItem, by: string, code: string}>>
     */
    #[Computed]
    public function catalogHints(): array
    {
        $ids = array_column(array_filter($this->items, fn ($it) => ! $it['has_catalog']), 'id');

        return $ids === [] ? [] : app(\App\Services\Catalog\CatalogHintService::class)->exact(RequestItem::query()->whereIn('id', $ids)->get());
    }

    /** @return list<int> выбранные позиции без карточки и без точной подсказки — к ним ищем похожие (CatalogSimilar) */
    #[Computed]
    public function similarFor(): array
    {
        return array_values(array_map(fn ($it) => (int) $it['id'], array_filter($this->items,
            fn ($it) => ! $it['has_catalog'] && ! empty($this->selectedItems[$it['id']]) && ! isset($this->catalogHints[$it['id']]))));
    }

    /** «Привязать» у подсказки: позиция получает карточку, письмо — её название и артикул. */
    #[On('supplier-link-card')]
    public function linkCard(int $itemId, int $cardId, \App\Services\Catalog\RequestItemEditor $editor): void
    {
        abort_unless($this->canDispatch, 403);
        $item = RequestItem::query()->where('request_id', $this->requestId)->where('is_active', true)->whereNull('catalog_item_id')->find($itemId);
        $card = CatalogItem::query()->where('is_active', true)->find($cardId);
        if ($item === null || $card === null) {
            return;
        }
        try {
            $editor->linkToCatalog($item, $card, auth()->user());
        } catch (\Throwable $e) {
            $this->dispatch('toast', message: 'Не удалось привязать: '.$e->getMessage(), type: 'error');

            return;
        }
        unset($this->items, $this->catalogHints, $this->similarFor, $this->oemOptions, $this->supplierOptions);
        foreach ($this->items as $it) {
            if ($it['id'] === $itemId) {
                $this->editedNames[$itemId] = $it['name'];
                $this->editedNamesEn[$itemId] = $it['en_name'];
                $this->editedOem[$itemId] = (string) ($it['oem'] ?? '');
            }
        }
        $this->autoTranslateIfEnglish();
        $this->dispatch('item-relinked');
        $this->dispatch('toast', message: "Позиция привязана к {$card->sku} — запрос уйдёт по M-артикулу. Отвязать можно во вкладке «Позиции».", type: 'success');
    }

    /**
     * OEM-артикулы каталога по каждой ВЫБРАННОЙ позиции — для попапа быстрого
     * добавления в поле «Артикул/OEM» письма поставщику. Ключ — request_item_id.
     * Внутренние M-коды (M####, МЗ-, = sku) исключаем — поставщику не нужны.
     * Зеркалит Procurement\Index::oemOptions (тот же UX добавления множества OEM).
     *
     * @return array<int, array{sku: string, name: string, options: array<int, array{article: string, brand: string}>}>
     */
    #[Computed]
    public function oemOptions(): array
    {
        $ids = array_keys(array_filter($this->selectedItems));
        if ($ids === []) {
            return [];
        }

        $items = RequestItem::query()->whereIn('id', $ids)
            ->with(['catalogItem:id,sku,name,brand,brand_article,articles,brands'])
            ->get();

        $out = [];
        foreach ($items as $it) {
            $ci = $it->catalogItem;
            if ($ci === null) {
                $out[$it->id] = ['sku' => '', 'name' => '', 'options' => []];

                continue;
            }
            $articles = array_merge([$ci->brand_article], (array) ($ci->articles ?? []));
            $brands = array_merge([$ci->brand], (array) ($ci->brands ?? []));
            $seen = [];
            $list = [];
            foreach ($articles as $idx => $art) {
                $art = trim((string) $art);
                if ($art === '' || CatalogItem::isInternalCode($art, $ci->sku)) {
                    continue;
                }
                $key = mb_strtolower($art);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $list[] = ['article' => $art, 'brand' => trim((string) ($brands[$idx] ?? ''))];
            }
            $out[$it->id] = ['sku' => (string) $ci->sku, 'name' => (string) $ci->name, 'options' => $list];
        }

        return $out;
    }

    /**
     * Клик по OEM-чипу в попапе: добавить артикул в поле «Артикул/OEM» позиции
     * либо убрать, если уже добавлен (идемпотентный тумблер — под подсветку чипа).
     * Множественное добавление: артикулы копятся через запятую.
     */
    public function toggleOem(int $itemId, string $article): void
    {
        $article = trim($article);
        if ($article === '') {
            return;
        }
        $current = trim((string) ($this->editedOem[$itemId] ?? ''));
        $parts = array_values(array_filter(array_map('trim', explode(',', $current)), fn ($p) => $p !== ''));
        $lower = mb_strtolower($article);
        $without = array_values(array_filter($parts, fn ($p) => mb_strtolower($p) !== $lower));

        // Уже был в списке → убираем (тумблер). Иначе — добавляем в конец.
        $this->editedOem[$itemId] = count($without) !== count($parts)
            ? implode(', ', $without)
            : implode(', ', [...$parts, $article]);
    }

    /**
     * Менеджер подтверждает/снимает «Возможно более не поставляется» по позиции.
     * После — пересчёт цикла обновления цен (статус заявки может смениться).
     */
    public function toggleDiscontinued(int $itemId, \App\Services\Supplier\PriceRefreshReconciler $reconciler): void
    {
        $item = RequestItem::query()->where('request_id', $this->requestId)->find($itemId);
        if ($item === null) {
            return;
        }
        $item->forceFill(['possibly_discontinued' => ! $item->possibly_discontinued])->save();
        unset($this->items);

        $req = RequestModel::find($this->requestId);
        if ($req !== null) {
            $reconciler->reconcile($req);
        }
    }

    public function selectStale(): void
    {
        foreach ($this->items() as $it) {
            $this->selectedItems[$it['id']] = $it['price_stale'];
        }
        $this->autoTranslateIfEnglish();
    }

    /* --------------------------- Поставщики ------------------------------- */

    /**
     * Поставщики, от которых мы УЖЕ ждём ответ по выбранным позициям
     * (pending SupplierInquiryItem). email(lower) => число позиций.
     * Защита от повторного запроса той же позиции тому же поставщику.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function awaitingByEmail(): array
    {
        $selIds = array_values(array_map('intval', array_keys(array_filter($this->selectedItems))));
        if ($selIds === []) {
            return [];
        }

        $rows = \App\Models\SupplierInquiryItem::query()
            ->where('status', 'pending')
            ->whereIn('request_item_id', $selIds)
            ->with('inquiry:id,supplier_email')
            ->get();

        $map = []; // email => [request_item_id => true]
        foreach ($rows as $sii) {
            $email = mb_strtolower(trim((string) ($sii->inquiry?->supplier_email ?? '')));
            if ($email === '') {
                continue;
            }
            $map[$email][$sii->request_item_id] = true;
        }

        return array_map('count', $map);
    }

    /**
     * Подобранные (по выбранным позициям) + добавленные вручную.
     *
     * @return array<int, array{id:int, name:string, email:?string, matched:bool, item_count:int, already_awaiting:int, topics:list<string>}>
     */
    #[Computed]
    public function supplierOptions(): array
    {
        $matcher = app(SupplierMatchService::class);
        $selectedIds = array_keys(array_filter($this->selectedItems));
        $items = RequestItem::query()->whereIn('id', $selectedIds)
            ->with(['brand:id,name', 'kbCategory:id,name,synonyms', 'catalogItem:id,brand,equipment_category_id', 'catalogItem.equipmentCategory:id,name,synonyms'])
            ->get();

        $coverage = []; // supplier_id => count covered selected items
        foreach ($items as $it) {
            foreach ($matcher->relevantSuppliers($it) as $s) {
                $coverage[$s->id] = ($coverage[$s->id] ?? 0) + 1;
            }
        }

        $ids = array_unique(array_merge(array_keys($coverage), array_map('intval', $this->addedSupplierIds)));
        if ($ids === []) {
            return [];
        }
        $suppliers = Supplier::query()->whereIn('id', $ids)->get()->keyBy('id');
        $awaiting = $this->awaitingByEmail;

        $out = [];
        foreach ($ids as $id) {
            $s = $suppliers->get($id);
            if (! $s) {
                continue;
            }
            $out[] = [
                'id' => $s->id,
                'name' => (string) ($s->name ?: $s->email ?: ('#' . $s->id)),
                'email' => $s->email,
                'matched' => isset($coverage[$id]),
                'item_count' => $coverage[$id] ?? 0,
                'already_awaiting' => $awaiting[mb_strtolower(trim((string) $s->email))] ?? 0,
                // Роли адреса у поставщика: видно, что ящик — не для расценки (20.11.2026, alex@unisystem.si — «Логистика»).
                'topics' => array_values(array_intersect_key(\App\Livewire\Suppliers\SupplierCard::TOPICS, array_flip((array) ($s->contact_topics ?: [])))),
            ];
        }
        usort($out, fn ($a, $b) => $b['item_count'] <=> $a['item_count']);

        // Адреса одной организации — подряд, под её названием.
        return \App\Services\Supplier\SupplierOrganizationService::withOrganizations($out);
    }

    /**
     * Поиск поставщиков для ручного добавления (вне матча): одна строка на поставщика, по клику —
     * его представитель; конкретный адрес — опцией (SupplierManualSearch).
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function searchResults(): array
    {
        return app(\App\Services\Supplier\SupplierManualSearch::class)
            ->search($this->supplierSearch, collect($this->supplierOptions)->pluck('id')->map(fn ($v) => (int) $v)->all());
    }

    /** Развернуть / свернуть карточку товара с историей поставщиков. */
    public function toggleCard(int $catalogItemId): void
    {
        $this->openCards = in_array($catalogItemId, $this->openCards, true)
            ? array_values(array_diff($this->openCards, [$catalogItemId]))
            : [...$this->openCards, $catalogItemId];
        unset($this->productCards);
    }

    /**
     * Данные развёрнутых карточек: товар каталога, последнее изменение цены,
     * история поставщиков (наши запросы + закупки из 1С).
     *
     * @return array<int, array{cat: CatalogItem, pc: ?\App\Models\CatalogPriceChange, history: ?array}>
     */
    #[Computed]
    public function productCards(): array
    {
        $ids = array_values(array_unique(array_map('intval', $this->openCards)));
        if ($ids === []) {
            return [];
        }
        $cats = CatalogItem::query()->whereIn('id', $ids)->get()->keyBy('id');
        $pcs = \App\Models\CatalogPriceChange::query()->whereIn('catalog_item_id', $ids)
            ->orderByDesc('changed_at')->orderByDesc('id')->get()->unique('catalog_item_id')->keyBy('catalog_item_id');
        $history = app(\App\Services\Supplier\CatalogSupplierHistoryService::class)->forCatalogIds($ids);

        $out = [];
        foreach ($ids as $id) {
            if (isset($cats[$id])) {
                $out[$id] = ['cat' => $cats[$id], 'pc' => $pcs[$id] ?? null, 'history' => $history[$id] ?? null];
            }
        }

        return $out;
    }

    /**
     * Группы поставщиков для быстрого выбора: «Китай» — отмечены все поставщики
     * группы (с e-mail), остальных добавляют поштучно.
     *
     * @return list<array{id: int, name: string, ids: list<int>, selected: bool}>
     */
    #[Computed]
    public function supplierGroups(): array
    {
        return \App\Models\SupplierGroup::query()->with(['suppliers' => fn ($q) => $q->whereNotNull('email')->where('email', '!=', '')->notArchived()])
            ->orderBy('sort_order')->orderBy('name')->get()
            ->map(function ($g) {
                $ids = $g->suppliers->pluck('id')->map(fn ($v) => (int) $v)->all();

                return [
                    'id' => (int) $g->id,
                    'name' => (string) $g->name,
                    'ids' => $ids,
                    // Выбрана, если от каждой организации группы отмечен хоть один адрес:
                    // по умолчанию от организации отмечаем один (onePerOrganization).
                    'selected' => $ids !== [] && SupplierOrganizationService::everyOrganizationSelected($g->suppliers, $this->selectedSuppliers),
                ];
            })
            ->filter(fn ($g) => $g['ids'] !== [])
            ->values()->all();
    }

    /** Выбрать / снять всю группу поставщиков. */
    /**
     * Отметить / снять все адреса организации из списка разом: письмо уходит
     * на каждый адрес, а решает снабженец обычно про компанию целиком.
     */
    public function toggleOrganizationSuppliers(int $organizationId): void
    {
        $ids = array_values(array_map(fn ($o) => (int) $o['id'], array_filter(
            $this->supplierOptions,
            fn ($o) => ($o['org_id'] ?? null) === $organizationId,
        )));
        if ($ids === []) {
            return;
        }
        $all = array_reduce($ids, fn ($c, $id) => $c && ! empty($this->selectedSuppliers[$id]), true);
        foreach ($ids as $id) {
            if ($all) {
                unset($this->selectedSuppliers[$id]);
            } else {
                $this->selectedSuppliers[$id] = true;
            }
        }
        unset($this->supplierGroups);
        if (! $all) {
            $this->autoTranslateIfEnglish();
        }
    }

    public function toggleSupplierGroup(int $groupId): void
    {
        $group = collect($this->supplierGroups)->firstWhere('id', $groupId);
        if ($group === null) {
            return;
        }
        if ($group['selected']) {
            foreach ($group['ids'] as $id) {
                unset($this->selectedSuppliers[$id]);
            }
        } else {
            // От организации — один адрес: уже отмеченный, подходящий под позиции
            // или чаще всех присылавший цены. Остальные адреса попадают в список
            // неотмеченными — их можно добавить вручную или «отметить всех».
            $prefer = array_merge(
                array_values(array_filter($group['ids'], fn ($id) => ! empty($this->selectedSuppliers[$id]))),
                array_map(fn ($o) => (int) $o['id'], array_filter($this->supplierOptions, fn ($o) => ! empty($o['matched']))),
            );
            // Поставщик — организация (06.11.2026): от неё — уже отмеченный адрес или представитель
            // (первый контакт «Расценка»); остальные адреса — по кнопке «все адреса».
            $rows = Supplier::query()->whereIn('id', $group['ids'])->whereNotNull('email')->get();
            $pick = $rows->groupBy(fn ($s) => $s->supplier_organization_id ? 'o'.$s->supplier_organization_id : 's'.$s->id)
                ->map(fn ($g) => $g->first(fn ($s) => in_array((int) $s->id, $prefer, true))?->id ?? SupplierMatchService::representatives($g)->first()?->id)
                ->filter()->map(fn ($id) => (int) $id)->values()->all();
            foreach ($pick as $id) {
                $this->selectedSuppliers[$id] = true;
                if (! in_array($id, $this->addedSupplierIds, true)) {
                    $this->addedSupplierIds[] = $id;
                }
            }
        }
        unset($this->supplierOptions, $this->supplierGroups);
        if (! $group['selected']) {
            $this->autoTranslateIfEnglish();
        }
    }

    /** Показать все адреса поставщика — чтобы отметить, кому именно отправить. */
    public function showOrganizationAddresses(int $organizationId): void
    {
        foreach (Supplier::query()->where('supplier_organization_id', $organizationId)->whereNotNull('email')
            ->orderByRaw('contact_position nulls last')->orderBy('id')->limit(30)->pluck('id') as $id) {
            if (! in_array((int) $id, $this->addedSupplierIds, true)) {
                $this->addedSupplierIds[] = (int) $id;
            }
        }
        unset($this->supplierOptions);
    }

    /**
     * Адреса, выбранные человеком: у поставщика отмечен не только представитель (или не он) —
     * запрос уходит на отмеченные ящики. Отмечен один представитель — получателя выбирает QuoteParts.
     *
     * @param  list<int>  $supplierIds
     * @return list<int>
     */
    private function explicitAddresses(array $supplierIds): array
    {
        $explicit = [];
        foreach (Supplier::query()->whereIn('id', $supplierIds)->get(['id', 'supplier_organization_id'])
            ->groupBy(fn ($s) => (int) $s->supplier_organization_id) as $orgId => $rows) {
            $ids = $rows->pluck('id')->map(fn ($v) => (int) $v)->all();
            if ($orgId === 0 || $ids !== [SupplierMatchService::representativeId($orgId)]) {
                array_push($explicit, ...$ids);
            }
        }

        return $explicit;
    }

    public function addSupplier(int $supplierId): void
    {
        if (! in_array($supplierId, $this->addedSupplierIds, true)) {
            $this->addedSupplierIds[] = $supplierId;
        }
        $this->selectedSuppliers[$supplierId] = true;
        $this->supplierSearch = '';
        unset($this->supplierOptions);
        $this->autoTranslateIfEnglish();
    }

    /* --------------- Авто-перевод письма для en-поставщиков --------------- */

    public function updatedSelectedSuppliers(): void
    {
        $this->autoTranslateIfEnglish();
    }

    public function updatedSelectedItems(): void
    {
        $this->autoTranslateIfEnglish();
    }

    /**
     * Если среди отмеченных есть англоязычный поставщик — сразу готовим
     * английскую версию названий (каталог → name_en, остальное → LLM), чтобы
     * превью показывало готовое письмо без нажатия кнопки. Тихо (без тоста),
     * переводит только ещё не переведённые (кириллица/пусто) позиции.
     */
    private function autoTranslateIfEnglish(): void
    {
        if (! $this->hasEnglishSupplierSelected()) {
            return;
        }
        $this->runEnglishTranslation(app(\App\Services\Supplier\SupplierItemTranslator::class), silent: true);
    }

    /**
     * Отмеченные позиции без английского названия, когда среди получателей есть англоязычный поставщик: пока они есть,
     * «Отправить запросы» неактивна, а автор видит, что перевести (решение заказчика 19.11.2026 после MZ2026-02350 —
     * PaulSchaab получил «Ключевина (замок)…»: тихий автоперевод не вышел).
     *
     * @return list<string> названия позиций, как в заявке
     */
    #[Computed]
    public function englishNameGaps(): array
    {
        if (! $this->hasEnglishSupplierSelected()) {
            return [];
        }
        $ids = array_keys(array_filter($this->selectedItems));

        return $ids === [] ? [] : RequestItem::query()->whereIn('id', $ids)->orderBy('position')->get(['id', 'parsed_name'])
            ->filter(fn (RequestItem $it) => ! \App\Support\EnglishText::isEnglish($this->editedNamesEn[$it->id] ?? null))
            ->map(fn (RequestItem $it) => mb_strimwidth(trim((string) ($this->editedNames[$it->id] ?? '')) ?: (string) $it->parsed_name, 0, 60, '…'))
            ->values()->all();
    }

    /**
     * Отмеченные ящики не для расценки (SupplierMatchService::nonQuotingPicks) — предупреждение над отправкой.
     *
     * @return list<array{email: string, topics: list<string>, default: ?string}>
     */
    #[Computed]
    public function nonQuotingPicks(): array
    {
        $ids = array_values(array_map('intval', array_keys(array_filter($this->selectedSuppliers))));
        $selected = $ids === [] ? collect() : Supplier::query()->whereIn('id', $ids)->whereNotNull('supplier_organization_id')
            ->get(['id', 'email', 'supplier_organization_id', 'contact_topics', 'contact_position']);
        if ($selected->isEmpty()) {
            return [];
        }
        $org = Supplier::query()->whereIn('supplier_organization_id', $selected->pluck('supplier_organization_id')->unique())
            ->whereNotNull('email')->get(['id', 'email', 'supplier_organization_id', 'contact_topics', 'contact_position']);

        return SupplierMatchService::nonQuotingPicks($selected, $org);
    }

    private function hasEnglishSupplierSelected(): bool
    {
        $ids = array_values(array_map('intval', array_keys(array_filter($this->selectedSuppliers))));
        if ($ids === []) {
            return false;
        }

        return Supplier::query()->whereIn('id', $ids)->where('language', 'en')->exists();
    }

    /* --------------------------- Вложения --------------------------------- */

    /** Картинки меньше порога — обычно логотипы/иконки подписи, не фото. */
    private const MIN_PHOTO_BYTES = 8192;

    /**
     * Вложения из ВСЕЙ входящей переписки с клиентом (не только 1-е письмо):
     * заказчики часто досылают нужные фото в процессе. Берём вложения всех
     * inbound-писем заявки (кроме супплаерных). Шум подписей режем: мелкие
     * картинки (<порога) отсекаем, а повторы одной и той же картинки-подписи
     * (в каждом письме, но с РАЗНЫМИ хеш-именами) дедупим по mime+размеру.
     * Документы (не картинки) — любого размера, они бывают нужны поставщику.
     */
    #[Computed]
    public function requestAttachments()
    {
        return \App\Models\EmailAttachment::query()
            ->whereHas('emailMessage', function ($q) {
                $q->where('related_request_id', $this->requestId)
                    ->where('direction', \App\Enums\MailDirection::Inbound->value)
                    ->whereNull('supplier_inquiry_id');
            })
            ->where(function ($q) {
                // не-картинки — любые; картинки — только от порога.
                $q->where('mime_type', 'not ilike', 'image/%')
                    ->orWhereNull('mime_type')
                    ->orWhere('size_bytes', '>=', self::MIN_PHOTO_BYTES);
            })
            ->orderBy('email_message_id')
            ->orderBy('id')
            ->get(['id', 'email_message_id', 'filename', 'mime_type', 'size_bytes', 'is_inline'])
            // Дедуп повторов (подпись в каждом письме): для картинок по mime+size
            // (имена бывают хешированы), для документов по имени+size.
            ->unique(function ($a) {
                $mime = mb_strtolower((string) $a->mime_type);
                $isImg = str_starts_with($mime, 'image/');

                return $isImg
                    ? 'img|' . $mime . '|' . (int) $a->size_bytes
                    : 'doc|' . mb_strtolower(trim((string) $a->filename)) . '|' . (int) $a->size_bytes;
            })
            ->values();
    }

    /**
     * Каталожные фото ВЫБРАННЫХ позиций — для второго ряда превью в блоке
     * вложений (менеджер отмечает, какие фото прикрепить к RFQ). thumb — через
     * прокси catalog.photo (то же фото, что в каталоге). Обновляется live при
     * смене набора позиций.
     *
     * @return array<int, array{item_id:int, name:string, thumb:string, full:string}>
     */
    #[Computed]
    public function selectedCatalogPhotos(): array
    {
        $selIds = array_values(array_map('intval', array_keys(array_filter($this->selectedItems))));
        if ($selIds === []) {
            return [];
        }

        return RequestItem::query()
            ->whereIn('id', $selIds)
            ->whereNotNull('catalog_item_id')
            ->with('catalogItem:id,name,photo_url')
            ->orderBy('position')
            ->get()
            ->filter(fn (RequestItem $ri) => (bool) $ri->catalogItem?->photo_url)
            ->map(fn (RequestItem $ri) => [
                'item_id' => $ri->id,
                'name' => (string) ($ri->catalogItem?->name ?: $ri->parsed_name ?: '—'),
                'thumb' => \App\Services\Catalog\CatalogPhotoCache::proxyUrl((int) $ri->catalog_item_id, $ri->catalogItem?->photo_url),
                'full' => (string) $ri->catalogItem?->photo_url,
            ])
            ->values()
            ->all();
    }

    public function removeNewFile(int $idx): void
    {
        unset($this->newFiles[$idx]);
        $this->newFiles = array_values($this->newFiles);
    }

    /* --------------------------- Отправка --------------------------------- */

    /**
     * «Не всех спросили → дослать остальным» из «Предложений поставщиков» (PriceOffers::requestGroup): в форме
     * «Новый запрос» отмечены позиция и поставщики группы, кого не спрашивали. Письма уходят, когда менеджер нажмёт
     * «Отправить» (01.12.2026: подсказка была только в «Актуализации цен»).
     *
     * @param  list<int>  $suppliers
     */
    #[\Livewire\Attributes\On('rs-ask-group')]
    public function askGroupRest(int $cid, array $suppliers): void
    {
        abort_unless($this->canDispatch, 403);
        $items = RequestItem::query()->where('request_id', $this->requestId)->where('is_active', true)->with('catalogItem:id,sku')->get();
        $ids = $items->where('catalog_item_id', $cid)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            // Позиция отвязана или перепривязана: цены спрашивали по её прежней карточке.
            $sku = mb_strtoupper((string) CatalogItem::query()->whereKey($cid)->value('sku'));
            $prev = RequestSupplierOverview::previousSkus($items);
            $ids = isset($prev[$sku]) ? [(int) $prev[$sku]] : [];
        }
        $suppliers = array_values(array_filter(array_map('intval', $suppliers), fn ($id) => $id > 0));
        if ($ids === [] || $suppliers === []) {
            return;
        }
        $this->selectedItems = array_fill_keys($ids, true);
        $this->selectedSuppliers = array_fill_keys($suppliers, true);
        foreach ($suppliers as $id) {
            if (! in_array($id, $this->addedSupplierIds, true)) {
                $this->addedSupplierIds[] = $id;
            }
        }
        unset($this->supplierOptions, $this->supplierGroups);
        $this->autoTranslateIfEnglish();
        $this->js("document.getElementById('rs-new')?.scrollIntoView({ behavior: 'smooth', block: 'start' })");
        $this->dispatch('toast', message: 'В «Новом запросе» отмечены позиция и '.count($suppliers).' поставщ. — проверьте и нажмите «Отправить»');
    }

    /**
     * Может ли пользователь отправлять запросы поставщикам по этой заявке —
     * то же правило, что в send(). Форму запроса остальным не показываем.
     */
    #[Computed]
    public function canDispatch(): bool
    {
        $user = auth()->user();
        if ($user === null || $user->hasRole(Role::Secretary->value)) {
            return false;
        }
        // Снабжение ведёт поставщиков по любой заявке (заказчик, 2026-09-29):
        // запрос уходит с ящика менеджера заявки, ответы ложатся в её тред.
        if ($user->hasAnyRole([Role::HeadOfSales->value, Role::Director->value, Role::Admin->value, Role::Procurement->value])) {
            return true;
        }

        return RequestModel::find($this->requestId)?->isAccessibleBy($user) ?? false;
    }

    /**
     * Заявка закрыта, а сбор цен по новой номенклатуре ещё идёт (OpenPriceCollection) — плашка с кнопкой «Остановить».
     * У открытой заявки — ничего.
     *
     * @return array{quoteparts: list<array>, email: list<array>}|null
     */
    #[Computed]
    public function openPriceCollection(): ?array
    {
        $r = RequestModel::find($this->requestId);
        if ($r === null || ! in_array($r->status->value, ['closed_won', 'closed_lost'], true)) {
            return null;
        }
        $open = app(\App\Services\Supplier\OpenPriceCollection::class)->forRequest($r);

        return \App\Services\Supplier\OpenPriceCollection::isEmpty($open) ? null : $open;
    }

    /** «Остановить сбор цен»: QuoteParts снимает позиции и пишет не ответившим поставщикам; запросы письмом — письмо и закрытие. */
    public function stopPriceCollection(): void
    {
        abort_unless($this->canDispatch, 403);
        $r = RequestModel::findOrFail($this->requestId);
        $res = app(\App\Services\Supplier\OpenPriceCollection::class)->stop($r, auth()->user());
        unset($this->openPriceCollection);
        $this->dispatch('toast', message: "Сбор цен остановлен: позиций {$res['items']}, писем поставщикам {$res['letters']}".($res['failed'] ? '. Не удалось: '.implode(', ', $res['failed']) : ''),
            type: $res['failed'] ? 'error' : 'success');
    }

    public function send(SupplierDispatchService $dispatcher)
    {
        $req = RequestModel::findOrFail($this->requestId);
        $user = auth()->user();
        if ($user === null) {
            abort(403);
        }
        if (! $this->canDispatch) {
            abort(403, 'Доступно назначенному менеджеру, acting, РОПу или снабжению.');
        }

        $itemIds = array_values(array_map('intval', array_keys(array_filter($this->selectedItems))));
        $supplierIds = array_values(array_map('intval', array_keys(array_filter($this->selectedSuppliers))));
        if ($itemIds === []) {
            $this->addError('send', 'Выберите хотя бы одну позицию.');

            return null;
        }
        if ($supplierIds === []) {
            $this->addError('send', 'Отметьте хотя бы одного поставщика.');

            return null;
        }

        $this->validate(['newFiles.*' => 'file|max:25600']);

        // Англоязычному поставщику — только английские названия. Тихий автоперевод при выборе поставщика мог не
        // выйти, и письмо уходило с русским названием (MZ2026-02350, PaulSchaab, 19.11.2026: «Ключевина (замок)…»).
        // Переводим ещё раз; не вышло — не отправляем.
        if ($this->hasEnglishSupplierSelected()) {
            $this->runEnglishTranslation(app(\App\Services\Supplier\SupplierItemTranslator::class), silent: true);
            $missing = $this->englishNameGaps;
            if ($missing !== []) {
                $this->addError('send', 'Нет английского названия: «'.implode('», «', $missing).'». Нажмите «Перевести» или впишите название по-английски — '
                    .'англоязычному поставщику письмо с русским названием не уйдёт.');

                return null;
            }
        }

        // Сохраняем загруженные файлы в staging на local; сервис скопирует
        // их в черновик каждого поставщика.
        $extraFiles = [];
        foreach ($this->newFiles as $tmp) {
            $name = $tmp->getClientOriginalName();
            $path = sprintf('mail/dispatch-staging/%d/%s', $this->requestId, Str::random(10) . '_' . $name);
            Storage::disk('local')->put($path, $tmp->get());
            $extraFiles[] = ['path' => $path, 'name' => $name, 'mime' => $tmp->getMimeType() ?: 'application/octet-stream', 'size' => $tmp->getSize() ?: 0];
        }

        // Опционально: фото каталожной позиции (галочка «📷» у позиции). Берём
        // то же полноразмерное фото, что и в каталоге (CatalogPhotoCache), кладём
        // в local-staging — attachToDraft скопирует его в черновик каждого
        // поставщика. Недоступное/без фото — тихо пропускаем.
        $photoItemIds = array_values(array_filter($itemIds, fn ($id) => ! empty($this->attachPhoto[$id])));
        if ($photoItemIds !== []) {
            $cache = app(\App\Services\Catalog\CatalogPhotoCache::class);
            $rows = RequestItem::query()
                ->whereIn('id', $photoItemIds)
                ->whereNotNull('catalog_item_id')
                ->with('catalogItem:id,name,photo_url')
                ->get();
            foreach ($rows as $ri) {
                $ci = $ri->catalogItem;
                if ($ci === null || ! $ci->photo_url) {
                    continue;
                }
                $cached = $cache->ensure((int) $ci->id);
                if ($cached === null) {
                    continue;
                }
                $bytes = Storage::disk('public')->get($cached['rel']);
                if ($bytes === null || $bytes === '') {
                    continue;
                }
                $ext = str_contains($cached['mime'], 'png') ? 'png' : (str_contains($cached['mime'], 'webp') ? 'webp' : 'jpg');
                $base = Str::slug(mb_substr((string) ($ci->name ?: 'foto'), 0, 40)) ?: 'foto';
                $name = 'foto_' . $base . '.' . $ext;
                $path = sprintf('mail/dispatch-staging/%d/%s', $this->requestId, Str::random(10) . '_' . $name);
                Storage::disk('local')->put($path, $bytes);
                $extraFiles[] = ['path' => $path, 'name' => $name, 'mime' => $cached['mime'], 'size' => strlen($bytes)];
            }
        }

        $reqAttIds = array_values(array_map('intval', array_keys(array_filter($this->selectedAttachments))));

        $edits = [
            'names_ru' => $this->editedNames,
            'names_en' => array_map(fn ($n) => \App\Support\EnglishText::fold((string) $n), $this->editedNamesEn),
            'oem' => $this->editedOem,
            'qty' => $this->editedQty,
            'qty_en' => $this->editedQtyEn,
            'greeting_ru' => $this->greeting,
            'greeting_en' => $this->greetingEn,
            'intro_ru' => $this->intro,
            'intro_en' => $this->introEn,
            'closing_ru' => $this->closing,
            'closing_en' => $this->closingEn,
        ];
        // Поставщики, принявшие приглашение QuoteParts, — через платформу; остальным письмо.
        $route = app(\App\Services\QuoteParts\QuotePartsRouting::class)->split($supplierIds);
        $runs = app(\App\Services\Supplier\SupplierDispatchRuns::class);
        if (($route['mail'] !== [] || $route['offsystem'] !== []) && ($active = $runs->active($req->id)) !== null) {
            $this->addError('send', 'По заявке уже идёт рассылка ('.$active['user_name'].': отправлено '.$active['sent'].' из '.$active['total'].') — дождитесь, она видна выше.');

            return null;
        }
        // Отправки по одной заявке — по очереди: из двух окон сразу оба запроса шли параллельно (~14 с каждый) и
        // не видели друг друга — проверка повтора смотрит на сохранённые запросы (MZ2026-00125, 10.11.2026).
        $qpLock = \Illuminate\Support\Facades\Cache::lock('supplier-dispatch-qp:'.$req->id, 180);
        if (! $qpLock->block(60)) {
            $this->addError('send', 'По заявке сейчас отправляется другой запрос — повторите через минуту.');

            return null;
        }
        try {
        // Повтор — те же позиции тому же поставщику по этой заявке недавно — через QuoteParts не шлём, как и письмом:
        // MZ2026-00296 10.11.2026 ушёл Elevatorcommerce дважды за 53 секунды и получил два отказа.
        $skipped = [];
        $codes = $this->quotePartsCodes($itemIds);
        foreach (['quoteparts', 'offsystem'] as $way) {
            $keep = [];
            foreach (Supplier::query()->with('organization:id,name,qp_key')->whereIn('id', $route[$way])->get() as $s) {
                $dup = $codes === null ? null : \App\Services\QuoteParts\QuotePartsRfqService::recentDuplicate($req->id, $s->quotepartsKey(), $codes);
                if ($dup !== null) {
                    $skipped[$s->quotepartsKey()] = ['supplier' => (string) ($s->organization?->name ?: $s->name ?: $s->email), 'at' => $dup->created_at->timezone('Europe/Moscow')->format('H:i')];

                    continue;
                }
                $keep[] = (int) $s->id;
            }
            $route[$way] = $keep;
        }
        $skipped = array_values($skipped);
        // В QuoteParts — те же вложения, что и в письмо: фото позиций, загруженные файлы, отмеченные файлы заявки.
        $qpFiles = $extraFiles;
        foreach (\App\Models\EmailAttachment::query()->whereIn('id', $reqAttIds)->get() as $a) {
            $qpFiles[] = ['path' => (string) $a->file_path, 'disk' => (string) ($a->disk ?: 'local'), 'name' => (string) $a->filename, 'mime' => (string) ($a->mime_type ?: 'application/octet-stream')];
        }
        $qpMsg = $route['quoteparts'] !== [] ? $this->routeToQuoteParts($req, $itemIds, $route['quoteparts'], $user, $qpFiles, [], $edits) : null;
        // Внесистемные — наше же письмо через QuoteParts (orders@). Не принял — не отправлено, человек видит
        // причину: письмо с ящика менеджера вместо этого три дня прятало сбой (ключи поставщиков, 06–09.11.2026).
        if ($route['offsystem'] !== []) {
            $letters = [];
            foreach (Supplier::query()->whereIn('id', $route['offsystem'])->get() as $s) {
                $letters[(int) $s->id] = $dispatcher->composeLetter($req, $s, $itemIds, $this->note, $edits);
            }
            $offMsg = $this->routeToQuoteParts($req, $itemIds, $route['offsystem'], $user, $qpFiles, $letters, $edits);
            $qpMsg = trim(($qpMsg ?? '').' '.$offMsg);
        }
        } finally {
            $qpLock->release();
        }
        // Письма — фоновой рассылкой (письмо уходит до минуты, страница ждёт 60 с: по таймауту
        // менеджер жал ещё раз и поставщики получали дубли). Повторы отсеиваем сразу.
        $toSend = [];
        $names = [];
        foreach (Supplier::query()->whereIn('id', $route['mail'])->get(['id', 'name', 'email']) as $s) {
            if (($dup = $dispatcher->recentDuplicate($req, (string) $s->email, $itemIds)) !== null) {
                $skipped[] = ['supplier' => (string) ($s->name ?: $s->email), 'at' => $dup->created_at->timezone('Europe/Moscow')->format('H:i')];

                continue;
            }
            $toSend[] = (int) $s->id;
            $names[] = (string) ($s->name ?: $s->email);
        }
        if ($toSend !== []) {
            $run = $runs->start($req->id, (int) $user->id, (string) $user->name, $names, $skipped);
            \App\Jobs\Suppliers\SendSupplierDispatchJob::dispatch($run['id'], $req->id, $toSend, $itemIds, $this->note, (int) $user->id, $reqAttIds, $extraFiles, $edits);
        }
        // Отказ QuoteParts — черновик оставляем: выбор позиций и поставщиков вернётся, человек повторит.
        if ($qpMsg !== null && $route['mail'] === [] && ! str_contains($qpMsg, 'QuoteParts не принял')) {
            \App\Models\SupplierDispatchDraft::query()->where('request_id', $this->requestId)->where('user_id', $user->id)->delete();
        }

        $msg = ($qpMsg ? $qpMsg.' ' : '')
            .($toSend !== [] ? 'Рассылка запущена: '.count($toSend).' '.trans_choice('поставщику|поставщикам|поставщикам', count($toSend)).' — письма уходят в фоне, ход виден выше.' : '')
            .($skipped !== [] ? ' Повторно не отправлено (эти позиции уже ушли): '.collect($skipped)->map(fn ($x) => $x['supplier'].' в '.$x['at'])->implode(', ').'.' : '');
        session()->flash('status', trim($msg));

        return $this->redirect(route('requests.show', ['request' => $req, 'tab' => 'suppliers']), navigate: false);
    }

    /**
     * Коды позиций в QuoteParts — M-артикул или код черновика. Позиция без кода туда ещё не уходила,
     * значит повтора быть не может (null).
     *
     * @param  list<int>  $itemIds
     * @return list<string>|null
     */
    private function quotePartsCodes(array $itemIds): ?array
    {
        $codes = [];
        foreach (RequestItem::query()->whereIn('id', $itemIds)->with('catalogItem:id,sku')->get(['id', 'catalog_item_id', 'quoteparts_code']) as $it) {
            $code = (string) ($it->catalogItem?->sku ?: $it->quoteparts_code);
            if ($code === '') {
                return null;
            }
            $codes[] = $code;
        }

        return $codes === [] ? null : $codes;
    }

    /**
     * Часть рассылки поставщикам, принявшим приглашение QuoteParts: один запрос через платформу.
     * Позиции с M-артикулом — позициями пула, без него — предварительными (новый товар).
     *
     * @param  list<int>  $itemIds
     * @param  list<int>  $supplierIds
     */
    private function routeToQuoteParts(RequestModel $req, array $itemIds, array $supplierIds, \App\Models\User $user, array $files = [], array $letters = [], array $edits = []): string
    {
        $quantities = [];
        $drafts = [];
        $notes = [];
        $draftNames = ['ru' => [], 'en' => []];
        // Как спросили — те же строки и порядок, что в письме: ответ поставщика сверяется с ними (12.11.2026).
        $asked = [];
        foreach (app(SupplierDispatchService::class)->askedRows($req, $itemIds, $edits) as $requestItemId => $row) {
            $asked[$row['catalog_item_id'] === null ? 'd:'.$requestItemId : 'c:'.$row['catalog_item_id']] ??= $row;
        }
        $rows = RequestItem::query()->whereIn('id', $itemIds)->with('catalogItem:id,sku,name,name_en,brand_article')
            ->get(['id', 'catalog_item_id', 'parsed_qty', 'parsed_length', 'parsed_length_unit']);
        foreach ($rows as $it) {
            // Кол-во — свободный текст, как в письме по старому алгоритму («21,710 mm»): поставщикам
            // QuoteParts он уходит примечанием к позиции. Английское поле — первым (они иностранцы).
            $typed = trim((string) ($this->editedQtyEn[$it->id] ?? '')) ?: trim((string) ($this->editedQty[$it->id] ?? ''));
            $line = \App\Services\QuoteParts\QuotePartsRfqService::quantityAndNote(
                $typed, (float) ($it->parsed_qty ?: 1), $it->parsed_length !== null ? (float) $it->parsed_length : null, $it->parsed_length_unit,
            );
            $key = $it->catalog_item_id === null ? 'd:'.$it->id : 'c:'.$it->catalog_item_id;
            if ($line['note'] !== null) {
                $notes[$key] = isset($notes[$key]) ? $notes[$key].'; '.$line['note'] : $line['note'];
            }
            if ($it->catalog_item_id === null) {
                $drafts[(int) $it->id] = $line['quantity'];
                // Название — в редакции менеджера, как в письмах: черновик в QuoteParts обновится им.
                $draftNames['ru'][(int) $it->id] = (string) ($this->editedNames[$it->id] ?? '');
                $draftNames['en'][(int) $it->id] = (string) ($this->editedNamesEn[$it->id] ?? '');
            } else {
                $quantities[(int) $it->catalog_item_id] = ($quantities[(int) $it->catalog_item_id] ?? 0) + $line['quantity'];
                // Карточку каталога под один запрос не переименовать — правку менеджера показываем примечанием.
                $wording = \App\Services\QuoteParts\QuotePartsRfqService::wordingNote($this->editedNamesEn[$it->id] ?? null, $it->catalogItem?->name_en);
                if ($wording !== null) {
                    $notes[$key] = isset($notes[$key]) ? $wording.'; '.$notes[$key] : $wording;
                }
                // Правленый артикул: системным письмо пишет QuoteParts по карточке — строкой «Part No.: …»
                // под позицией, как в закупке из каталога (MZ2026-01830: ушёл артикул карточки 18245 вместо 000720).
                // Внесистемным артикул уже в нашем письме.
                if ($letters === [] && $it->catalogItem !== null && array_key_exists($it->id, $this->editedOem)) {
                    $edited = (string) app(SupplierDispatchService::class)->itemOem($it, $this->editedOem);
                    foreach (\App\Services\QuoteParts\QuotePartsRfqService::articleNotes(collect([$it->catalogItem]), [(int) $it->catalog_item_id => $edited]) as $articleNote) {
                        $notes[$key] = isset($notes[$key]) ? $articleNote.'; '.$notes[$key] : $articleNote;
                    }
                }
            }
        }
        try {
            // Поставщикам в кабинете письма нет — дописанное во вступление и заключение идёт сообщением запроса.
            $message = $letters === [] ? \App\Services\QuoteParts\QuotePartsRfqService::cabinetMessage($this->note, [
                'intro_ru' => $this->intro, 'intro_en' => $this->introEn, 'closing_ru' => $this->closing, 'closing_en' => $this->closingEn,
            ]) : $this->note;
            $rfq = app(\App\Services\QuoteParts\QuotePartsRfqService::class)->send($req, $quantities, $supplierIds, null, $message, $user, $drafts, routed: true, files: $files, notes: $notes, letters: $letters,
                explicitSupplierIds: $this->explicitAddresses($supplierIds), draftNames: $draftNames, asked: $asked);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('QuoteParts RFQ refused', ['request_id' => $req->id, 'offsystem' => $letters !== [], 'error' => $e->getMessage()]);

            return 'QuoteParts не принял запрос ('.mb_substr($e->getMessage(), 0, 200).') — этим поставщикам не отправлено.';
        }
        if ($letters !== []) {
            return 'Внесистемным через QuoteParts (письмо с orders@): запрос '.$rfq->tag.', поставщиков '.count($supplierIds).' — ответы придут копией вам и в блок QuoteParts ниже.'
                .\App\Services\QuoteParts\QuotePartsRfqService::skippedNote($rfq);
        }

        return 'Через QuoteParts: запрос '.$rfq->tag.', поставщиков '.count($supplierIds).' (приняли приглашение) — ответы в блоке QuoteParts ниже.'
            .\App\Services\QuoteParts\QuotePartsRfqService::skippedNote($rfq);
    }

    /* ------------------------ Превью письма (модалка) --------------------- */

    public bool $previewOpen = false;

    public ?int $previewSupplierId = null;

    /**
     * Открыть полное превью письма — ровно то, что уйдёт поставщику
     * (та же view emails.supplier-rfq, те же правки/обращение/язык).
     */
    public function openEmailPreview(): void
    {
        $supplierIds = array_values(array_map('intval', array_keys(array_filter($this->selectedSuppliers))));
        if (array_keys(array_filter($this->selectedItems)) === []) {
            $this->addError('send', 'Выберите хотя бы одну позицию.');

            return;
        }
        if ($supplierIds === []) {
            $this->addError('send', 'Отметьте хотя бы одного поставщика.');

            return;
        }
        $this->resetErrorBag('send');
        if (! in_array((int) $this->previewSupplierId, $supplierIds, true)) {
            $this->previewSupplierId = $supplierIds[0];
        }
        $this->previewOpen = true;
    }

    public function setPreviewSupplier(int $supplierId): void
    {
        $this->previewSupplierId = $supplierId;
    }

    public function closeEmailPreview(): void
    {
        $this->previewOpen = false;
    }

    /**
     * Табы модалки превью — отмеченные поставщики (письмо у каждого своё:
     * язык + персональное обращение).
     *
     * @return array<int, array{id:int, label:string, lang:string}>
     */
    #[Computed]
    public function previewSupplierTabs(): array
    {
        $ids = array_values(array_map('intval', array_keys(array_filter($this->selectedSuppliers))));
        if ($ids === []) {
            return [];
        }

        return Supplier::query()->whereIn('id', $ids)->orderBy('name')->get()
            ->map(fn (Supplier $s) => [
                'id' => $s->id,
                'label' => (string) ($s->name ?: $s->email ?: ('#' . $s->id)),
                'lang' => in_array($s->language, ['ru', 'en'], true) ? $s->language : 'ru',
            ])->all();
    }

    /**
     * Собранное письмо для выбранного в модалке поставщика. Использует ТОТ ЖЕ
     * код, что и dispatch(): itemRows с правками менеджера, personalGreeting,
     * view emails.supplier-rfq — превью не может разойтись с реальным письмом.
     *
     * @return array{supplier:string, to:string, lang:string, subject:string, html:string, attachments:array<int,string>}|null
     */
    #[Computed]
    public function emailPreview(): ?array
    {
        if (! $this->previewOpen || ! $this->previewSupplierId) {
            return null;
        }
        $supplier = Supplier::find($this->previewSupplierId);
        $req = RequestModel::find($this->requestId);
        if (! $supplier || ! $req) {
            return null;
        }

        $itemIds = array_values(array_map('intval', array_keys(array_filter($this->selectedItems))));
        $items = RequestItem::query()
            ->where('request_id', $this->requestId)->where('is_active', true)
            ->when($itemIds !== [], fn ($q) => $q->whereIn('id', $itemIds))
            ->with(['brand:id,name', 'catalogItem:id,name,name_en'])
            ->orderBy('position')->get();

        $svc = app(SupplierDispatchService::class);
        $lang = in_array($supplier->language, ['ru', 'en'], true) ? $supplier->language : 'ru';
        $edits = [
            'names_ru' => $this->editedNames,
            'names_en' => array_map(fn ($n) => \App\Support\EnglishText::fold((string) $n), $this->editedNamesEn),
            'oem' => $this->editedOem,
            'qty' => $this->editedQty,
            'qty_en' => $this->editedQtyEn,
        ];
        $rows = $svc->itemRows($items, $lang, $edits);
        $greeting = $svc->personalGreeting($lang === 'en' ? $this->greetingEn : $this->greeting, $supplier, $lang);
        // Держим формат темы в синхроне с SupplierDispatchService::dispatch():
        // код заявки MZC + номер запроса 1С (onec_number), если он внесён.
        $onecSuffix = filled($req->onec_number)
            ? ' / [' . trim((string) $req->onec_number) . ']'
            : '';
        $subject = $lang === 'en'
            ? 'Price request — [' . $req->internal_code . ']' . $onecSuffix
            : 'Запрос расценки — [' . $req->internal_code . ']' . $onecSuffix;
        $html = view('emails.supplier-rfq', [
            'request' => $req,
            'supplier' => $supplier,
            'rows' => $rows,
            'note' => trim($this->note),
            'greeting' => $greeting,
            'lang' => $lang,
            'intro' => trim($lang === 'en' ? $this->introEn : $this->intro),
            'closing' => trim($lang === 'en' ? $this->closingEn : $this->closing),
        ])->render();

        $attNames = [];
        foreach (array_keys(array_filter($this->selectedAttachments)) as $aid) {
            $a = $this->requestAttachments->firstWhere('id', (int) $aid);
            if ($a) {
                $attNames[] = (string) $a->filename;
            }
        }
        foreach ($this->newFiles as $f) {
            try {
                $attNames[] = (string) $f->getClientOriginalName();
            } catch (\Throwable) {
                // temp-файл мог протухнуть — не валим превью
            }
        }

        return [
            'supplier' => (string) ($supplier->name ?: $supplier->email),
            'to' => (string) $supplier->email,
            'lang' => $lang,
            'subject' => $subject,
            'html' => $html,
            'attachments' => $attNames,
        ];
    }

    /**
     * Языковые блоки превью: по одному на каждый язык среди ОТМЕЧЕННЫХ
     * поставщиков (ru перед en). Письмо уходит per supplier, поэтому при
     * выборе поставщиков из разных языковых групп показываем 2 превью —
     * каждое на том языке, на котором реально улетит. Пока поставщики не
     * выбраны — один RU-блок по умолчанию.
     *
     * @return array<int, array{lang:string, label:string, suppliers:array<int,string>, greeting_model:string, intro_model:string, closing_model:string}>
     */
    #[Computed]
    public function previewLanguages(): array
    {
        $ids = array_values(array_map('intval', array_keys(array_filter($this->selectedSuppliers))));
        $suppliers = $ids === [] ? collect() : Supplier::query()->whereIn('id', $ids)->orderBy('name')->get();

        /** @var array<string, array<int, Supplier>> $groups */
        $groups = [];
        foreach ($suppliers as $s) {
            $lang = in_array($s->language, ['ru', 'en'], true) ? $s->language : 'ru';
            $groups[$lang][] = $s;
        }
        if ($groups === []) {
            $groups['ru'] = []; // дефолтное превью до выбора поставщиков
        }

        $out = [];
        foreach (['ru', 'en'] as $lang) {
            if (! array_key_exists($lang, $groups)) {
                continue;
            }
            $list = $groups[$lang];
            $out[] = [
                'lang' => $lang,
                'label' => $lang === 'en' ? 'English' : 'Русский',
                'suppliers' => array_map(fn (Supplier $s) => (string) ($s->name ?: $s->email ?: ('#' . $s->id)), $list),
                'greeting_model' => $lang === 'en' ? 'greetingEn' : 'greeting',
                'intro_model' => $lang === 'en' ? 'introEn' : 'intro',
                'closing_model' => $lang === 'en' ? 'closingEn' : 'closing',
            ];
        }

        return $out;
    }

    /**
     * Строки превью на конкретном языке. Все три поля редактируемые: название
     * (RU → editedNames, EN → editedNamesEn), артикул (editedOem) и кол-во
     * (editedQty) — артикул/кол-во общие для языков. Флаг cyrillic — для
     * EN-строк, оставшихся кириллицей (не отправить русское англоязычному).
     *
     * @return array<int, array{id:int, name_model:string, cyrillic:bool}>
     */
    public function previewRowsForLang(string $lang): array
    {
        $lang = $lang === 'en' ? 'en' : 'ru';
        $ids = array_keys(array_filter($this->selectedItems));
        if ($ids === []) {
            return [];
        }
        $items = RequestItem::query()->whereIn('id', $ids)
            ->with(['catalogItem:id,name,name_en'])->orderBy('position')->get();
        $overrides = $lang === 'en' ? $this->editedNamesEn : $this->editedNames;
        $svc = app(SupplierDispatchService::class);

        $out = [];
        foreach ($items as $it) {
            $name = $svc->itemName($it, $overrides, $lang);
            $out[] = [
                'id' => $it->id,
                'name_model' => $lang === 'en' ? 'editedNamesEn' : 'editedNames',
                'qty_model' => $lang === 'en' ? 'editedQtyEn' : 'editedQty',
                'cyrillic' => $lang === 'en' && ! \App\Support\EnglishText::isEnglish($name),
            ];
        }

        return $out;
    }

    /**
     * Ручная (по кнопке) перегенерация английских названий выбранных позиций.
     */
    public function translateToEnglish(\App\Services\Supplier\SupplierItemTranslator $translator): void
    {
        $this->runEnglishTranslation($translator, silent: false);
    }

    /**
     * LLM-перевод названий выбранных позиций на английский. Каталожные позиции
     * с name_en — готовое; остальные, у которых EN-название ещё пустое или
     * осталось кириллицей, — переводим через SupplierItemTranslator. silent —
     * без тоста (для авто-перевода при выборе en-поставщика).
     */
    private function runEnglishTranslation(\App\Services\Supplier\SupplierItemTranslator $translator, bool $silent): void
    {
        $ids = array_keys(array_filter($this->selectedItems));
        if ($ids === []) {
            return;
        }

        $items = RequestItem::query()->whereIn('id', $ids)
            ->with(['catalogItem:id,name,name_en'])->orderBy('position')->get();

        $toTranslate = [];
        foreach ($items as $it) {
            // Уже на английском (правка менеджера / прошлый перевод) — не трогаем. Раньше у
            // каталожных позиций проверка шла после подстановки name_en, и выбор поставщика
            // молча затирал правку менеджера каталожным названием.
            $current = trim((string) ($this->editedNamesEn[$it->id] ?? ''));
            if (\App\Support\EnglishText::isEnglish($current)) {
                continue;
            }
            $catalog = $it->catalog_item_id ? $it->catalogItem : null;
            if ($catalog && trim((string) $catalog->name_en) !== '') {
                $this->editedNamesEn[$it->id] = $catalog->name_en; // каталог — готовый перевод
                continue;
            }
            $src = trim((string) ($this->editedNames[$it->id] ?? '')) ?: (string) ($it->parsed_name ?? '');
            if ($src !== '') {
                $toTranslate[$it->id] = $src;
            }
        }

        $translated = $toTranslate !== [] ? $translator->translate($toTranslate) : [];
        foreach ($translated as $id => $en) {
            $this->editedNamesEn[$id] = $en;
        }
        // Перевод названия из карточки — запомнить у позиции: вкладка «Позиции» его покажет, следующий запрос возьмёт.
        app(\App\Services\Supplier\RequestItemEnglishName::class)->remember($items->filter(fn ($it) => isset($translated[$it->id]) && ! $it->catalog_item_id && trim((string) $it->parsed_name) === ($toTranslate[$it->id] ?? null))
            ->mapWithKeys(fn ($it) => [(int) $it->id => ['source' => $toTranslate[$it->id], 'en' => $translated[$it->id]]])->all());
        unset($this->englishNameGaps);

        if ($silent) {
            return;
        }

        $missed = count($toTranslate) - count($translated);
        if ($toTranslate !== [] && $translated === []) {
            $this->dispatch('toast', message: 'Не удалось перевести (LLM недоступен) — попробуйте позже.', type: 'error');
        } else {
            $this->dispatch('toast', message: $missed > 0
                ? "Переведено. Не удалось: {$missed} — проверьте вручную."
                : 'Названия переведены на английский.', type: $missed > 0 ? 'warning' : 'success');
        }
    }

    public function render()
    {
        return view('livewire.requests.supplier-dispatch-panel');
    }
}
