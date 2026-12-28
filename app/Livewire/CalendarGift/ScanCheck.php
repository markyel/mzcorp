<?php

namespace App\Livewire\CalendarGift;

use App\Enums\SurveyGrade;
use App\Models\CalendarGiftRecipient;
use App\Models\CalendarGiftSurvey;
use App\Models\CalendarGiftSurveyScan;
use App\Services\CalendarGift\CalendarSurveyScanService;
use App\Services\CalendarGift\CalendarSurveyService;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Проверка прочитанной бумажной анкеты: слева скан, справа — что прочитала CRM. Сотрудник сверяет, поправляет ошибки и
 * сохраняет; ничего не перепечатывает.
 */
class ScanCheck extends Component
{
    use ForCalendarStaff;

    public const SAVED = 'calendar-scan-saved';

    private const CONTACTS = ['contact_name', 'company_name', 'phone', 'invoice_number'];

    #[Locked]
    public int $scanId;

    /** Ответы и контакты, поле => значение. @var array<string, mixed> */
    public array $form = [];

    /** Что с календарём: ключ CalendarSurveyScanService::HOW. */
    public string $how = '';

    /** 'new' — новый получатель, иначе id записи из списка. */
    public string $who = 'new';

    public function mount(int $scanId): void
    {
        $this->ensureManages();
        $this->scanId = $scanId;
        $a = (array) $this->scan->answers;
        foreach (array_keys(CalendarGiftSurvey::RATINGS) as $q) {
            $this->form[$q] = (string) ($a[$q] ?? '');
            $this->form[$q.'_comment'] = (string) ($a[$q.'_comment'] ?? '');
        }
        foreach ([...array_keys(CalendarGiftSurvey::TEXTS), ...self::CONTACTS] as $field) {
            $this->form[$field] = (string) ($a[$field] ?? '');
        }
        $this->form['phone'] = $this->form['phone'] !== '' ? $this->form['phone'] : (string) ($a['email'] ?? '');
        $this->form['consent'] = (bool) ($a['consent'] ?? false);
        // «Заберу сам» на бланке не значит, что календарь ещё не отдан: это отмечает сотрудник.
        $sure = ! in_array('delivery', (array) ($a['doubts'] ?? []), true);
        $this->how = $sure && ($a['delivery'] ?? null) === CalendarGiftRecipient::DELIVERY_WITH_ORDER ? CalendarGiftRecipient::DELIVERY_WITH_ORDER : '';
        $this->who = (string) ($this->similar->first(fn ($r) => $r->exact && ! $r->has_survey)?->id ?? 'new');
    }

    public function save(CalendarSurveyScanService $scans): void
    {
        $this->ensureManages();
        $isNew = $this->who === 'new';
        $data = $this->validate($this->fieldRules($isNew), [
            'form.contact_name.*' => 'Напишите, кто получатель.', 'form.company_name.*' => 'Напишите организацию.',
            'form.phone.required' => 'Нужен телефон или e-mail: иначе с клиентом не связаться.', 'form.phone.max' => 'Оставьте один телефон или один e-mail.',
            'form.*.max' => 'Слишком длинный текст.', 'how.*' => 'Отметьте, что с календарём.',
        ])['form'];
        $existing = $isNew ? null : CalendarGiftRecipient::query()->current()->where('status', '!=', CalendarGiftRecipient::STATUS_CANCELLED)->findOrFail((int) $this->who);
        $r = $scans->accept($this->scan, $data, $this->how, $existing, auth()->user());
        if ($r === null) {
            $this->addError('save', 'Анкета уже сохранена раньше. Лишний скан можно убрать.');

            return;
        }
        $this->dispatch(Tabs::CHANGED);
        $this->dispatch(self::SAVED, note: $r->contact_name.', '.$r->company_name.': анкета сохранена'.match (true) {
            $r->isIssued() => ', календарь выдан.',
            $r->delivery === CalendarGiftRecipient::DELIVERY_WITH_ORDER => ', календарь поедет с заказом'.($r->invoice_number ? ' по счёту № '.$r->invoice_number : ' — ждём номер счёта').'.',
            $r->pickup_code !== null => '. Код получения: '.$r->pickup_code.' — сообщите клиенту.',
            default => '.',
        });
    }

    /** @return array<string, mixed> */
    private function fieldRules(bool $isNew): array
    {
        $rules = [
            'form.contact_name' => [$isNew ? 'required' : 'nullable', 'string', 'max:255'],
            'form.company_name' => [$isNew ? 'required' : 'nullable', 'string', 'max:255'],
            'form.phone' => [$isNew && $this->how !== CalendarSurveyScanService::HOW_GIVEN ? 'required' : 'nullable', 'string', 'max:50'],
            'form.invoice_number' => ['nullable', 'string', 'max:60'],
            'form.consent' => ['boolean'],
            'how' => [$isNew ? 'required' : 'nullable', Rule::in(array_keys(CalendarSurveyScanService::HOW))],
        ];
        foreach (array_keys(CalendarGiftSurvey::RATINGS) as $q) {
            $rules['form.'.$q] = ['nullable', Rule::enum(SurveyGrade::class)];
            $rules['form.'.$q.'_comment'] = ['nullable', 'string', 'max:2000'];
        }
        foreach (array_keys(CalendarGiftSurvey::TEXTS) as $q) {
            $rules['form.'.$q] = ['nullable', 'string', 'max:4000'];
        }

        return $rules;
    }

    #[Computed]
    public function scan(): CalendarGiftSurveyScan
    {
        return CalendarGiftSurveyScan::query()->current()->findOrFail($this->scanId);
    }

    /** Кто из списка похож на этого человека: чтобы не записать второй календарь. @return Collection<int, CalendarGiftRecipient> */
    #[Computed]
    public function similar(): Collection
    {
        $found = app(CalendarSurveyService::class)->similar((string) $this->form['phone'], (string) $this->form['contact_name'], (string) $this->form['company_name']);
        $answered = CalendarGiftSurvey::query()->whereIn('recipient_id', $found->pluck('id'))->pluck('recipient_id')->all();

        return $found->each(fn (CalendarGiftRecipient $r) => $r->setAttribute('has_survey', in_array($r->id, $answered, true)));
    }

    public function render()
    {
        return view('livewire.calendar-gift.scan-check');
    }
}
