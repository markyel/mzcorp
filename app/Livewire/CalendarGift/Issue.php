<?php

namespace App\Livewire\CalendarGift;

use App\Models\CalendarGiftRecipient;
use App\Models\Organization;
use App\Services\CalendarGift\CalendarGiftService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * «Календари» → «Выдача» (заказчик, 25.12.2026): секретарь или менеджер вводит код, который назвал клиент (или имя,
 * компанию, телефон), и подтверждает выдачу. Здесь же — кто приедет сегодня и календарь без списка с анкетой на клиента.
 */
class Issue extends Component
{
    use ForCalendarStaff;

    private const FOUND_LIMIT = 20;

    public string $search = '';

    /** Сколько отдаём: 'r'.id => штук; не указано — сколько в записи. @var array<string, int|string> */
    public array $quantity = [];

    public ?string $note = null;

    public bool $giving = false;

    public string $company = '';

    public ?int $organizationId = null;

    public string $contactName = '';

    public string $contact = '';

    public int|string $giveQuantity = 1;

    public string $comment = '';

    /** now — отдан сейчас, order — поедет с заказом. */
    public string $how = 'now';

    public string $invoice = '';

    /** Заказ уедет из офиса — календарь из офисных. */
    public bool $fromOffice = false;

    public function issue(int $id, CalendarGiftService $gifts): void
    {
        $r = CalendarGiftRecipient::query()->current()->findOrFail($id);
        $quantity = max(1, min(100, (int) ($this->quantity['r'.$id] ?? $r->quantity)));
        $told = $gifts->issue($r, auth()->user(), $quantity);
        $this->note = $told === null
            ? $r->contact_name.': '.($r->isIssued() ? 'календарь уже выдан '.$r->sent_at?->format('d.m.Y в H:i').($r->issuedBy ? ', '.$r->issuedBy->name : '') : 'заявка отменена').'.'
            : $r->contact_name.': выдано '.$quantity.' шт.'.rtrim(self::toldSuffix($r, $told), '.').'.';
        $this->dispatch(Tabs::CHANGED);
        unset($this->quantity['r'.$id], $this->found, $this->mates, $this->today, $this->issuedToday);
    }

    public function updatedSearch(): void
    {
        $this->note = null;
    }

    public function updatedCompany(): void
    {
        $this->organizationId = null;
    }

    public function pickOrganization(int $id): void
    {
        $org = Organization::query()->findOrFail($id, ['id', 'name']);
        $this->organizationId = $org->id;
        $this->company = (string) $org->name;
    }

    public function give(CalendarGiftService $gifts): void
    {
        $data = $this->validate([
            'company' => 'required|string|min:2|max:255',
            'contactName' => 'required|string|min:2|max:255',
            'contact' => 'nullable|string|max:50',
            'giveQuantity' => 'required|integer|min:1|max:100',
            'comment' => 'nullable|string|max:1000',
            'how' => 'required|in:now,order',
            'invoice' => 'required_if:how,order|nullable|regex:/^\d{2,10}$/',
        ], [
            'company.required' => 'Укажите клиента.', 'company.min' => 'Укажите клиента.',
            'contactName.required' => 'Укажите, кому отдали.', 'contactName.min' => 'Укажите, кому отдали.',
            'giveQuantity.*' => 'Количество — от 1 до 100.',
            'invoice.required_if' => 'Укажите номер счёта.', 'invoice.regex' => 'Номер счёта — цифрами.',
        ]);
        $r = $gifts->giveWithoutList([
            'company_name' => $data['company'], 'organization_id' => $this->organizationId, 'contact_name' => $data['contactName'],
            'phone' => $data['contact'], 'quantity' => (int) $data['giveQuantity'], 'note' => $data['comment'],
            'invoice_number' => $data['how'] === 'order' ? $data['invoice'] : null,
            'ship_from' => $this->fromOffice ? CalendarGiftRecipient::FROM_OFFICE : null,
        ], auth()->user());
        $this->note = $r->isIssued()
            ? $r->company_name.', '.$r->contact_name.': записали выдачу, '.$r->quantity.' шт.'
            : $r->company_name.', '.$r->contact_name.': поедет с заказом '.($r->shipsFromOffice() ? 'из офиса' : 'со склада').' по счёту № '.$r->invoice_number.' — запись в «С заказом».';
        $this->reset('giving', 'company', 'organizationId', 'contactName', 'contact', 'giveQuantity', 'comment', 'how', 'invoice', 'fromOffice');
        $this->dispatch(Tabs::CHANGED);
        unset($this->issuedToday);
    }

    /** По коду — одна запись; иначе поиск по имени, компании, контакту. Выданные видны: чтобы не отдать второй раз. */
    #[Computed]
    public function found(): Collection
    {
        $term = trim($this->search);
        if (mb_strlen($term) < 2) {
            return collect();
        }
        $base = fn () => CalendarGiftRecipient::query()->current()->with('issuedBy:id,name', 'chat:id');
        if (preg_match('/^\d{4}$/', $term) && ($byCode = $base()->where('pickup_code', $term)->get())->isNotEmpty()) {
            return $byCode;
        }
        $like = '%'.mb_strtolower($term).'%';
        $digits = (string) preg_replace('/\D+/', '', $term);

        return $base()->where('status', '!=', CalendarGiftRecipient::STATUS_CANCELLED)->where(function (Builder $q) use ($like, $digits) {
            $q->whereRaw('lower(contact_name) like ?', [$like])->orWhereRaw('lower(company_name) like ?', [$like])->orWhereRaw('lower(phone) like ?', [$like]);
            // Телефоны записаны по-разному: «8 (900) 123-45-67» ищем по последним десяти цифрам.
            if (strlen($digits) >= 7) {
                $q->orWhereRaw("replace(replace(replace(replace(replace(phone, ' ', ''), '-', ''), '(', ''), ')', ''), '+', '') like ?", ['%'.substr($digits, -10)]);
            }
        })->orderByRaw("case when status = 'new' then 0 else 1 end")->orderBy('contact_name')->limit(self::FOUND_LIMIT)->get();
    }

    /**
     * Нашли одного — кто ещё есть в списке от той же компании (забирают на коллег) и с тем же контактом (записался и в
     * Telegram, и в MAX).
     */
    #[Computed]
    public function mates(): Collection
    {
        if ($this->found->count() !== 1) {
            return collect();
        }
        $r = $this->found->first();
        $company = CalendarGiftRecipient::companyKey($r->company_name);
        $contact = CalendarGiftRecipient::contactKey($r->phone);

        return CalendarGiftRecipient::query()->current()->whereKeyNot($r->id)->where('status', '!=', CalendarGiftRecipient::STATUS_CANCELLED)
            ->with('issuedBy:id,name', 'chat:id')->orderBy('contact_name')->get()
            ->filter(fn ($m) => ($company !== '' && CalendarGiftRecipient::companyKey($m->company_name) === $company)
                || ($contact !== null && CalendarGiftRecipient::contactKey($m->phone) === $contact))
            ->each(fn ($m) => $m->setAttribute('same_contact', $contact !== null && CalendarGiftRecipient::contactKey($m->phone) === $contact))->values();
    }

    /** Кто приехал и кого ждём сегодня. */
    #[Computed]
    public function today(): Collection
    {
        return CalendarGiftRecipient::query()->current()->waiting()
            ->where(fn ($q) => $q->whereDate('pickup_date', now()->toDateString())->orWhere('arrived_at', '>=', now()->startOfDay()))
            ->with('chat:id')->orderByRaw('case when arrived_at is null then 1 else 0 end')->orderBy('arrived_at')->orderBy('contact_name')->get();
    }

    #[Computed]
    public function issuedToday(): Collection
    {
        return CalendarGiftRecipient::query()->current()->where('status', CalendarGiftRecipient::STATUS_SENT)
            ->where('sent_at', '>=', now()->startOfDay())->with('issuedBy:id,name')->orderByDesc('sent_at')->get();
    }

    /** Клиенты из реестра под набранное название — чтобы анкета привязалась к карточке. */
    #[Computed]
    public function organizations(): Collection
    {
        $term = trim($this->company);
        if (! $this->giving || $this->organizationId !== null || mb_strlen($term) < 3) {
            return collect();
        }

        return Organization::query()->where(fn ($q) => $q->whereRaw('lower(name) like ?', ['%'.mb_strtolower($term).'%'])->orWhere('inn', $term))
            ->orderBy('name')->limit(8)->get(['id', 'name', 'inn']);
    }

    /** Клиент из анкеты уже записан и ждёт — выдать надо по его записи, а не второй раз. */
    #[Computed]
    public function alreadyListed(): Collection
    {
        $company = CalendarGiftRecipient::companyKey($this->company);
        if (! $this->giving || mb_strlen($company) < 3) {
            return collect();
        }

        return CalendarGiftRecipient::query()->current()->where('status', '!=', CalendarGiftRecipient::STATUS_CANCELLED)->get()
            ->filter(fn ($r) => CalendarGiftRecipient::companyKey($r->company_name) === $company)->values();
    }

    public function render()
    {
        return view('livewire.calendar-gift.issue');
    }
}
