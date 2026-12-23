<?php

namespace App\Livewire\Suppliers;

use App\Models\Supplier;
use App\Models\SupplierGroup;
use App\Models\SupplierOrganization;
use App\Services\QuoteParts\QuotePartsClient;
use App\Services\QuoteParts\SupplierMirrorService;
use App\Services\Supplier\SupplierKeyService;
use App\Services\Supplier\SupplierMatrixBuilder;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Throwable;

/**
 * Карточка поставщика — копия того, что о нём знает QuoteParts (решение заказчика 06.11.2026):
 * профиль, условия, ключ (код 1С), контакты по темам, матрица ассортимента, группы. Правка уходит
 * в QuoteParts через API, ответ QuoteParts ложится в копию (SupplierMirrorService::apply).
 */
class SupplierCard extends Component
{
    public const TOPICS = [
        'quoting' => 'Расценка',
        'finance' => 'Финансы',
        'logistics' => 'Логистика',
        'claims' => 'Рекламации и техподдержка',
        'general' => 'Основной контакт',
    ];

    public const INCOTERMS = ['EXW', 'FCA', 'FAS', 'FOB', 'CPT', 'CFR', 'CIF', 'CIP', 'DAP', 'DPU', 'DDP'];

    public SupplierOrganization $org;

    public string $backUrl = '';

    // Профиль
    public string $companyName = '';

    public string $country = '';

    public string $locale = 'ru';

    /**
     * Язык наших писем поставщику (10.11.2026): поставщик в кабинете выбирает язык интерфейса
     * (предпочтительный, $locale), а на каком писать — решаем мы. Пусто — на языке получателя.
     */
    public string $letterLocale = '';

    /**
     * Писать всем контактам на языке профиля («Язык писем») — включено; выключено — каждому на его языке
     * (23.12.2026). В QuoteParts это один параметр letter_locale: выбран язык или пусто.
     */
    public bool $letterGlobal = false;

    public string $description = '';

    public string $brands = '';

    public string $notes = '';

    public string $leadDays = '';

    // Условия
    public string $incoterm = '';

    public string $incotermPlace = '';

    public string $currency = '';

    public string $paymentTerms = '';

    public string $validityDays = '';

    public bool $packaging = false;

    /** @var list<array{email:string, name:string, phone:string, topics:list<string>}> */
    public array $contacts = [];

    public string $newEmail = '';

    public string $code = '';

    public string $newGroupName = '';

    // Приглашение в QuoteParts: внесистемный станет системным, когда примет его в кабинете.
    public bool $inviteOpen = false;

    public string $inviteEmail = '';

    public string $inviteLocale = 'en';

    public string $inviteMessage = '';

    public function mount(SupplierOrganization $org): void
    {
        abort_unless(auth()->check(), 403);
        $this->backUrl = \App\Support\BackUrl::from(route('suppliers.index', ['tab' => 'registry']));
        $this->org = $org;
        $this->fillFromCopy();
    }

    private function fillFromCopy(): void
    {
        $p = (array) ($this->org->qp_payload ?? []);
        $this->companyName = (string) ($p['company']['name'] ?? $this->org->name);
        $this->country = strtoupper((string) ($p['company']['country'] ?? '')); // код ISO 3166-1 — как в списке стран
        $this->locale = (string) ($p['company']['locale'] ?? 'ru');
        $this->letterLocale = (string) ($p['letter_locale'] ?? '');
        $this->letterGlobal = $this->letterLocale !== '';
        $this->description = (string) ($p['profile']['assortment_description'] ?? '');
        $this->brands = implode(', ', (array) ($p['profile']['brands'] ?? []));
        $this->notes = (string) ($p['profile']['notes'] ?? $this->org->notes ?? '');
        $this->leadDays = (string) ($p['profile']['default_lead_time_days'] ?? '');
        $t = (array) ($p['terms'] ?? []);
        $this->incoterm = (string) ($t['incoterm'] ?? '');
        $this->incotermPlace = (string) ($t['incoterm_place'] ?? '');
        $this->currency = (string) ($t['currency'] ?? '');
        $this->paymentTerms = (string) ($t['payment_terms'] ?? '');
        $this->validityDays = (string) ($t['offer_validity_days'] ?? '');
        $this->packaging = (bool) ($t['packaging_included'] ?? false);

        $languages = self::contactLanguages($p);
        $this->contacts = Supplier::query()->where('supplier_organization_id', $this->org->id)->whereNotNull('email')
            ->orderByRaw('contact_position nulls last')->orderBy('id')->get()
            ->map(fn (Supplier $s) => [
                'email' => (string) $s->email,
                'name' => (string) ($s->contact_person ?? ''),
                'phone' => (string) ($s->phone ?? ''),
                'topics' => array_values((array) ($s->contact_topics ?: [])),
                'locale' => $languages[mb_strtolower((string) $s->email)] ?? ($s->language === 'en' ? 'en' : 'ru'),
            ])->all();
    }

    /**
     * Язык каждого контакта по копии QuoteParts: на нём уходят письма, если «Язык писем» не выбран.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    public static function contactLanguages(array $payload): array
    {
        return collect((array) ($payload['contacts'] ?? []))
            ->filter(fn ($c) => ! empty($c['email']) && ! empty($c['locale']))
            ->mapWithKeys(fn ($c) => [mb_strtolower((string) $c['email']) => (string) $c['locale']])->all();
    }

    /**
     * Контакты для QuoteParts. Язык — только изменённый в карточке: неизменённый не отправляем,
     * чтобы не вернуть прежний поверх выбранного поставщиком в кабинете.
     *
     * @param  iterable<int, array<string, mixed>>  $rows
     * @param  array<string, string>  $languages  что известно QuoteParts сейчас
     * @return list<array<string, mixed>>
     */
    public static function contactsPayload(iterable $rows, array $languages): array
    {
        return collect($rows)->values()->take(30)->map(function ($c, $i) use ($languages) {
            $locale = in_array($c['locale'] ?? null, ['ru', 'en', 'zh_CN'], true) ? $c['locale'] : null;

            return array_filter([
                'email' => $c['email'],
                'name' => trim($c['name']) ?: null,
                'phone' => trim($c['phone']) ?: null,
                'topics' => array_values($c['topics']),
                'position' => $i + 1,
                'locale' => $locale !== ($languages[mb_strtolower($c['email'])] ?? null) ? $locale : null,
            ], fn ($v) => $v !== null);
        })->all();
    }

    /** Поставщик сам ведёт карточку и согласованные условия, раз работает в кабинете. */
    #[Computed]
    public function supplierOwnsCard(): bool
    {
        return ($this->org->qp_status ?? null) === 'active';
    }

    /** Язык писем, сохранённый в профиле: пусто — каждому контакту на его языке. */
    #[Computed]
    public function savedLetterLocale(): string
    {
        return (string) (($this->org->qp_payload ?? [])['letter_locale'] ?? '');
    }

    /** Включили «один язык для всех» — предлагаем предпочтительный язык профиля. */
    public function updatedLetterGlobal(bool $on): void
    {
        if ($on && $this->letterLocale === '') {
            $this->letterLocale = in_array($this->locale, ['ru', 'en', 'zh_CN'], true) ? $this->locale : 'en';
        }
    }

    /** Что уходит в QuoteParts как язык писем: язык профиля или null — «каждому на его языке». */
    public static function letterLocalePayload(bool $global, string $locale): ?string
    {
        return $global && in_array($locale, ['ru', 'en', 'zh_CN'], true) ? $locale : null;
    }

    #[Computed]
    public function termsLocked(): bool
    {
        return $this->supplierOwnsCard && (bool) (($this->org->qp_payload ?? [])['terms_confirmed'] ?? false);
    }

    public function saveProfile(): void
    {
        $this->validate([
            'companyName' => 'required|string|max:255',
            'country' => 'nullable|string|size:2',
            'locale' => 'required|in:ru,en,zh_CN',
            'letterLocale' => ($this->letterGlobal ? 'required' : 'nullable').'|in:ru,en,zh_CN',
            'description' => 'nullable|string|max:5000',
            'brands' => 'nullable|string|max:3000',
            'notes' => 'nullable|string|max:5000',
            'leadDays' => 'nullable|integer|min:0|max:3650',
        ], [], ['companyName' => 'название', 'country' => 'страна (2 буквы)', 'leadDays' => 'срок поставки', 'letterLocale' => 'язык писем']);

        $payload = ['profile' => [
            'assortment_description' => trim($this->description) ?: null,
            'brands' => array_values(array_filter(array_map('trim', explode(',', $this->brands)))),
            'notes' => trim($this->notes) ?: null,
            'default_lead_time_days' => $this->leadDays !== '' ? (int) $this->leadDays : null,
        ], 'letter_locale' => self::letterLocalePayload($this->letterGlobal, $this->letterLocale)]; // язык писем — наш и у системного
        if (! $this->supplierOwnsCard) {
            $payload += ['company_name' => trim($this->companyName), 'country' => $this->country !== '' ? strtoupper($this->country) : null, 'locale' => $this->locale];
        }
        if ($this->push(fn (QuotePartsClient $qp) => $qp->updateSupplier($this->org->qp_key, $payload), 'Профиль сохранён.')) {
            // Вслед за языком компании QuoteParts меняет язык её контактов — показываем новый.
            $languages = self::contactLanguages((array) $this->org->qp_payload);
            $this->contacts = array_map(fn ($c) => ['locale' => $languages[mb_strtolower($c['email'])] ?? $c['locale'] ?? 'ru'] + $c, $this->contacts);
            if (! $this->letterGlobal) {
                $this->letterLocale = '';
            }
        }
    }

    public function saveTerms(): void
    {
        $this->validate([
            'incoterm' => 'nullable|in:'.implode(',', self::INCOTERMS),
            'incotermPlace' => 'nullable|string|max:255',
            'currency' => 'nullable|string|size:3',
            'paymentTerms' => 'nullable|string|max:500',
            'validityDays' => 'nullable|integer|min:1|max:3650',
        ], [], ['currency' => 'валюта (3 буквы)', 'validityDays' => 'срок действия цены']);

        $this->push(fn (QuotePartsClient $qp) => $qp->updateSupplier($this->org->qp_key, ['terms' => [
            'incoterm' => $this->incoterm ?: null,
            'incoterm_place' => trim($this->incotermPlace) ?: null,
            'currency' => $this->currency !== '' ? strtoupper($this->currency) : null,
            'payment_terms' => trim($this->paymentTerms) ?: null,
            'offer_validity_days' => $this->validityDays !== '' ? (int) $this->validityDays : null,
            'packaging_included' => $this->packaging,
        ]]), 'Условия сохранены.');
    }

    public function addContact(): void
    {
        $email = mb_strtolower(trim($this->newEmail));
        $this->validate(['newEmail' => 'required|email|max:255'], [], ['newEmail' => 'адрес']);
        if (collect($this->contacts)->contains('email', $email)) {
            $this->addError('newEmail', 'Этот адрес уже в контактах.');

            return;
        }
        $other = Supplier::query()->whereRaw('lower(email) = ?', [$email])->where('supplier_organization_id', '!=', $this->org->id)->with('organization')->first();
        if ($other !== null) {
            $this->addError('newEmail', 'Адрес числится у поставщика «'.($other->organization?->name ?? $other->email).'». Если это тот же поставщик — объедините их внизу карточки («Это же поставщик»: введите адрес).');

            return;
        }
        $this->contacts[] = ['email' => $email, 'name' => '', 'phone' => '', 'topics' => ['quoting'], 'locale' => $this->locale];
        $this->newEmail = '';
    }

    public function removeContact(int $i): void
    {
        unset($this->contacts[$i]);
        $this->contacts = array_values($this->contacts);
    }

    public function moveContact(int $i, int $dir): void
    {
        $j = $i + $dir;
        if (isset($this->contacts[$i], $this->contacts[$j])) {
            [$this->contacts[$i], $this->contacts[$j]] = [$this->contacts[$j], $this->contacts[$i]];
        }
    }

    public function saveContacts(): void
    {
        $rows = collect($this->contacts)->filter(fn ($c) => trim($c['email']) !== '')->values();
        if ($rows->isEmpty()) {
            $this->addError('contacts', 'Нужен хотя бы один контакт.');

            return;
        }
        if ($rows->contains(fn ($c) => ($c['topics'] ?? []) === [])) {
            $this->addError('contacts', 'У каждого контакта отметьте хотя бы одну тему.');

            return;
        }
        $keep = $rows->pluck('email')->map(fn ($e) => mb_strtolower($e))->all();
        if (! $this->org->inQuoteParts()) {
            $this->registerWithContacts($rows, $keep);

            return;
        }
        $ok = $this->push(fn (QuotePartsClient $qp) => $qp->setContacts($this->org->qp_key, [
            // Кто работает в кабинете, выбирает язык сам — его не трогаем.
            'contacts' => self::contactsPayload($this->supplierOwnsCard ? $rows->map(fn ($c) => ['locale' => null] + $c) : $rows, self::contactLanguages((array) $this->org->qp_payload)),
        ]), 'Контакты сохранены.');
        if ($ok) {
            // Удалённые из контактов адреса — больше не адреса этого поставщика.
            Supplier::query()->where('supplier_organization_id', $this->org->id)->whereNotNull('email')
                ->whereNotIn(\Illuminate\Support\Facades\DB::raw('lower(email)'), $keep)->delete();
            $this->fillFromCopy();
        }
    }

    /**
     * Поставщика ещё нет в QuoteParts (пришёл из реестра 1С без адресов): адреса из карточки
     * становятся его контактами, и он заводится в QuoteParts — дальше правка идёт как обычно.
     *
     * @param  \Illuminate\Support\Collection<int, array{email:string, name:string, phone:string, topics:list<string>}>  $rows
     * @param  list<string>  $keep
     */
    private function registerWithContacts(\Illuminate\Support\Collection $rows, array $keep): void
    {
        if ((string) $this->org->qp_key === '') {
            $this->org->forceFill(['qp_key' => SupplierOrganization::temporaryKey($this->org->id)])->save();
        }
        Supplier::query()->where('supplier_organization_id', $this->org->id)->whereNotNull('email')
            ->whereNotIn(\Illuminate\Support\Facades\DB::raw('lower(email)'), $keep)->delete();
        foreach ($rows->take(30)->values() as $i => $c) {
            $email = mb_strtolower(trim($c['email']));
            $row = Supplier::query()->where('supplier_organization_id', $this->org->id)->whereRaw('lower(email) = ?', [$email])->first()
                ?? new Supplier(['email' => $email, 'domain' => \Illuminate\Support\Str::after($email, '@'), 'supplier_organization_id' => $this->org->id, 'created_by_user_id' => auth()->id()]);
            $row->fill(['contact_person' => trim($c['name']) ?: null, 'phone' => trim($c['phone']) ?: null, 'language' => ($c['locale'] ?? 'ru') === 'ru' ? 'ru' : 'en']);
            $row->forceFill(['source' => $row->source ?? 'manual', 'contact_topics' => array_values($c['topics']), 'contact_position' => $i + 1])->save();
        }

        try {
            app(\App\Services\QuoteParts\QuotePartsSupplierService::class)->registerOrganization($this->org);
            $this->dispatch('toast', message: 'Контакты сохранены, поставщик заведён в QuoteParts.', type: 'success');
        } catch (Throwable $e) {
            $this->dispatch('toast', message: 'Контакты сохранены, но в QuoteParts поставщик не заведён: '.$e->getMessage(), type: 'error');
        }
        $this->org->refresh();
        unset($this->supplierOwnsCard, $this->termsLocked, $this->groupOptions);
        $this->fillFromCopy();
    }

    public function setCode(string $code): void
    {
        try {
            $this->org = app(SupplierKeyService::class)->setOnecCode($this->org, $code);
            $this->dispatch('toast', message: 'Код 1С: '.$this->org->onec_code.'.', type: 'success');
            $this->code = '';
        } catch (Throwable $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');
        }
    }

    public string $mergeQuery = '';

    /** Присоединить другого поставщика (код 1С, ключ или название) к этому. */
    public function mergeIn(): void
    {
        $q = trim($this->mergeQuery);
        $found = $q === '' ? collect() : SupplierOrganization::query()->whereKeyNot($this->org->id)
            ->where(fn ($w) => $w->withOnecCode($q)->orWhere('qp_key', $q)->orWhere('name', 'ilike', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%')
                ->orWhereIn('id', Supplier::query()->select('supplier_organization_id')->whereRaw('lower(email) = ?', [mb_strtolower($q)])))
            ->limit(2)->get();
        if ($found->count() !== 1) {
            $this->dispatch('toast', message: $found->isEmpty() ? 'Поставщик не найден.' : 'Подходят несколько поставщиков — уточните код 1С.', type: 'error');

            return;
        }
        try {
            $this->org = app(\App\Services\Supplier\SupplierMergeService::class)->merge($this->org, $found->first());
            $this->mergeQuery = '';
            $this->fillFromCopy();
            unset($this->groupOptions, $this->supplierOwnsCard, $this->termsLocked);
            $this->dispatch('toast', message: 'Объединено: «'.$found->first()->name.'» теперь часть этого поставщика.', type: 'success');
        } catch (Throwable $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');
        }
    }

    public function setManualCode(): void
    {
        $this->setCode($this->code);
    }

    public function toggleAgent(): void
    {
        $agent = ! (bool) (($this->org->qp_payload ?? [])['is_agent'] ?? false);
        $this->push(fn (QuotePartsClient $qp) => $qp->setAgent($this->org->qp_key, $agent), $agent ? 'Отмечен как агент.' : 'Больше не агент.');
    }

    /**
     * Всегда показывать поставщику наш M-артикул: системному — в кабинете и письмах QuoteParts, внесистемному —
     * перед названием позиции в нашем письме (копия признака у всех адресов — SupplierMirrorService).
     */
    public function toggleShowCode(): void
    {
        $show = ! (bool) (($this->org->qp_payload ?? [])['show_internal_code'] ?? false);
        $this->push(fn (QuotePartsClient $qp) => $qp->setShowInternalCode($this->org->qp_key, $show),
            $show ? 'Поставщик видит наш M-артикул в каждом запросе.' : 'M-артикул поставщику больше не показываем.');
    }

    /** Приглашают в QuoteParts директорат, РОП, снабжение и админ. */
    public static function canInvite(): bool
    {
        return (bool) auth()->user()?->hasAnyRole([
            \App\Enums\Role::Director->value, \App\Enums\Role::Admin->value,
            \App\Enums\Role::HeadOfSales->value, \App\Enums\Role::Procurement->value,
        ]);
    }

    public function openInvite(): void
    {
        $first = collect($this->contacts)->first(fn ($c) => in_array('quoting', $c['topics'], true)) ?? ($this->contacts[0] ?? null);
        $this->inviteEmail = (string) ($first['email'] ?? '');
        $this->inviteLocale = in_array($this->locale, ['ru', 'en', 'zh_CN'], true) ? $this->locale : 'en';
        $this->inviteMessage = '';
        $this->inviteOpen = true;
    }

    /**
     * Пригласить в QuoteParts (12.11.2026): письмо-приглашение выбранному сотруднику, условия — из блока «Условия»,
     * группы товаров и показ M-артикула — как сейчас у поставщика. Принял в кабинете — стал системным.
     */
    public function invite(\App\Services\QuoteParts\QuotePartsSupplierService $service): void
    {
        abort_unless(self::canInvite(), 403);
        $this->validate([
            'inviteEmail' => ['required', 'email', 'max:255'],
            'inviteLocale' => ['required', 'in:en,zh_CN,ru'],
            'inviteMessage' => ['nullable', 'string', 'max:2000'],
        ], [], ['inviteEmail' => 'кому', 'inviteLocale' => 'язык', 'inviteMessage' => 'сообщение']);

        $supplier = Supplier::query()->where('supplier_organization_id', $this->org->id)
            ->whereRaw('lower(email) = ?', [mb_strtolower(trim($this->inviteEmail))])->first();
        if ($supplier === null) {
            $this->addError('inviteEmail', 'Этого адреса нет в контактах поставщика — добавьте его и сохраните контакты.');

            return;
        }
        $contact = collect($this->contacts)->first(fn ($c) => mb_strtolower($c['email']) === mb_strtolower($supplier->email));
        try {
            $service->invite($supplier, [
                'company_name' => trim($this->companyName) ?: (string) $this->org->name,
                'contact_name' => ($contact['name'] ?? '') ?: null,
                'email' => (string) $supplier->email,
                'locale' => $this->inviteLocale,
                'country' => strlen(trim($this->country)) === 2 ? strtoupper(trim($this->country)) : null,
                'incoterm' => in_array($this->incoterm, self::INCOTERMS, true) ? $this->incoterm : null,
                'incoterm_place' => trim($this->incotermPlace) ?: null,
                'currency' => strlen(trim($this->currency)) === 3 ? strtoupper(trim($this->currency)) : null,
                'payment_terms' => trim($this->paymentTerms) ?: null,
                'packaging_included' => $this->packaging ?: null,
                'offer_validity_days' => (int) $this->validityDays > 0 ? (int) $this->validityDays : null,
                'message' => trim($this->inviteMessage) ?: null,
                'show_internal_code' => (bool) (($this->org->qp_payload ?? [])['show_internal_code'] ?? false),
                'groups' => $supplier->quoteparts_groups,
            ]);
            if (($link = $service->link($supplier)) !== null) {
                app(SupplierMirrorService::class)->apply($link);
            }
        } catch (Throwable $e) {
            $this->dispatch('toast', message: 'QuoteParts: '.mb_substr($e->getMessage(), 0, 300), type: 'error');

            return;
        }
        \Illuminate\Support\Facades\Log::info('Supplier invited to QuoteParts from the card', [
            'organization_id' => $this->org->id, 'email' => $supplier->email, 'user_id' => auth()->id(),
        ]);
        $this->org->refresh();
        $this->inviteOpen = false;
        $this->dispatch('toast', message: 'Приглашение отправлено: '.$supplier->email.'. Примет в кабинете — станет системным.', type: 'success');
    }

    public function rebuildMatrix(SupplierMatrixBuilder $builder): void
    {
        $rules = (array) (((array) (($this->org->qp_payload ?? [])['assortment_matrix'] ?? []))['rules'] ?? []);
        $matrix = $builder->compute(trim($this->description), $rules);
        if ($matrix === null) {
            $this->dispatch('toast', message: 'Модель не ответила — матрица не собрана, попробуйте позже.', type: 'error');

            return;
        }
        $this->push(fn (QuotePartsClient $qp) => $qp->setSupplierMatrix($this->org->qp_key, $matrix), 'Матрица ассортимента собрана по описанию.');
    }

    /** @return list<array{id:int, name:string, member:bool}> */
    #[Computed]
    public function groupOptions(): array
    {
        $ids = Supplier::query()->where('supplier_organization_id', $this->org->id)->pluck('id');
        $mine = \Illuminate\Support\Facades\DB::table('supplier_group_members')->whereIn('supplier_id', $ids)->distinct()->pluck('supplier_group_id')->map(fn ($v) => (int) $v)->all();

        return SupplierGroup::query()->orderBy('name')->get(['id', 'name'])
            ->map(fn ($g) => ['id' => (int) $g->id, 'name' => (string) $g->name, 'member' => in_array((int) $g->id, $mine, true)])->all();
    }

    public function toggleGroup(int $groupId): void
    {
        $group = SupplierGroup::query()->findOrFail($groupId);
        $ids = Supplier::query()->where('supplier_organization_id', $this->org->id)->pluck('id')->all();
        $member = collect($this->groupOptions)->firstWhere('id', $groupId)['member'] ?? false;
        $member ? $group->suppliers()->detach($ids) : $group->suppliers()->syncWithoutDetaching($ids);
        unset($this->groupOptions);
    }

    public function createGroupAndAdd(): void
    {
        $name = trim($this->newGroupName);
        if ($name === '') {
            return;
        }
        $group = SupplierGroup::query()->firstOrCreate(['name' => mb_substr($name, 0, 100)]);
        $group->suppliers()->syncWithoutDetaching(Supplier::query()->where('supplier_organization_id', $this->org->id)->pluck('id')->all());
        $this->newGroupName = '';
        unset($this->groupOptions);
    }

    public string $archiveReason = '';

    /** В архив: не виден в реестре, не предлагается в запросах цен; в QuoteParts — тоже (если связь там есть). */
    public function archive(\App\Services\Supplier\SupplierArchiveService $archive): void
    {
        $this->validate(['archiveReason' => 'nullable|string|max:500'], [], ['archiveReason' => 'причина']);
        try {
            $this->org = $archive->archive($this->org, $this->archiveReason, auth()->user());
            $this->archiveReason = '';
            $this->dispatch('toast', message: '«'.$this->org->name.'» в архиве.', type: 'success');
        } catch (Throwable $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');
        }
    }

    public function restoreFromArchive(\App\Services\Supplier\SupplierArchiveService $archive): void
    {
        try {
            $this->org = $archive->restore($this->org, auth()->user());
            $this->dispatch('toast', message: '«'.$this->org->name.'» снова в работе.', type: 'success');
        } catch (Throwable $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');
        }
    }

    /** Правка в QuoteParts → ответ в копию. */
    private function push(callable $call, string $done): bool
    {
        if (! $this->org->inQuoteParts()) {
            $this->dispatch('toast', message: 'Поставщика ещё нет в QuoteParts: добавьте адрес в «Контактах» и сохраните их — он заведётся там, и тогда профиль и условия можно будет править.', type: 'error');

            return false;
        }
        try {
            $link = $call(app(QuotePartsClient::class));
            app(SupplierMirrorService::class)->apply((array) $link);
            $this->org->refresh();
            unset($this->supplierOwnsCard, $this->termsLocked, $this->savedLetterLocale);
            $this->dispatch('toast', message: $done, type: 'success');

            return true;
        } catch (Throwable $e) {
            $this->dispatch('toast', message: 'QuoteParts: '.$e->getMessage(), type: 'error');

            return false;
        }
    }

    public function render()
    {
        return view('livewire.suppliers.supplier-card');
    }
}
