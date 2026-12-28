<?php

namespace App\Services\CalendarGift;

use App\Models\CalendarGiftRecipient;
use App\Models\CalendarGiftSurvey;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Календарь за анкету (заказчик, 28.12.2026) — для тех, у кого нет Telegram и MAX. Анкета сохраняется, человек попадает
 * в тот же список получателей (source = survey): выдача по коду, самовывоз, отправка с заказом — как у записавшихся через бота.
 */
class CalendarSurveyService
{
    public function __construct(
        private readonly CalendarHandout $handout,
        private readonly CalendarGiftService $gifts,
    ) {}

    /**
     * Второй календарь тому же человеку (то же имя и контакт) не записываем: ответы прикладываем к его записи.
     *
     * @param  array<string, mixed>  $data  проверено StoreCalendarSurveyRequest
     * @return array{recipient: CalendarGiftRecipient, created: bool}
     */
    public function submit(array $data): array
    {
        $contact = CalendarGiftRecipient::contactKey($data['phone']);

        // Двойное нажатие «Отправить» — не две записи.
        return Cache::lock('calendar-survey:'.sha1((string) $contact), 15)->block(10, fn () => DB::transaction(function () use ($data, $contact) {
            $mine = $this->same($contact, (string) $data['contact_name']);
            $created = $mine === null;
            $mine ??= $this->register($data);
            if (CalendarGiftSurvey::query()->where('recipient_id', $mine->id)->doesntExist()) {
                CalendarGiftSurvey::query()->create(['campaign' => $mine->campaign, 'recipient_id' => $mine->id] + $data);
            }
            Log::info('CalendarGift: survey saved', ['recipient_id' => $mine->id, 'created' => $created]);

            return ['recipient' => $mine, 'created' => $created];
        }));
    }

    /** @param  array<string, mixed>  $data */
    public function register(array $data): CalendarGiftRecipient
    {
        $r = CalendarGiftRecipient::query()->create([
            'campaign' => (string) config('services.calendar_gift.campaign'),
            'source' => CalendarGiftRecipient::SOURCE_SURVEY,
            'contact_name' => trim($data['contact_name']),
            'company_name' => trim($data['company_name']),
            'phone' => trim((string) ($data['phone'] ?? '')) ?: null,
            'delivery' => $data['delivery'],
            'consent_at' => now(),
        ]);
        if ($r->delivery === CalendarGiftRecipient::DELIVERY_PICKUP) {
            // Написать код потом некуда — показываем его сразу после анкеты.
            $this->handout->ensureCode($r);
        } elseif (trim((string) ($data['invoice_number'] ?? '')) !== '') {
            $this->gifts->setInvoice($r, $data['invoice_number']);
        }

        return $r;
    }

    /**
     * Кто из списка похож на человека с бумажной анкеты: тот же контакт, та же компания или то же имя. exact — совпали имя и
     * контакт или имя и компания.
     *
     * @return Collection<int, CalendarGiftRecipient> с атрибутом exact, точные — первыми
     */
    public function similar(string $contact, string $name, string $company): Collection
    {
        [$contact, $name, $company] = [CalendarGiftRecipient::contactKey($contact), self::nameKey($name), CalendarGiftRecipient::companyKey($company)];

        return CalendarGiftRecipient::query()->current()->where('status', '!=', CalendarGiftRecipient::STATUS_CANCELLED)->orderBy('contact_name')->get()
            ->map(function (CalendarGiftRecipient $r) use ($contact, $name, $company) {
                $same = ['contact' => $contact !== null && CalendarGiftRecipient::contactKey($r->phone) === $contact,
                    'name' => $name !== '' && self::nameKey((string) $r->contact_name) === $name,
                    'company' => mb_strlen($company) >= 3 && CalendarGiftRecipient::companyKey($r->company_name) === $company];

                return in_array(true, $same, true) ? $r->setAttribute('exact', $same['name'] && ($same['contact'] || $same['company'])) : null;
            })->filter()->sortByDesc('exact')->values();
    }

    private function same(?string $contact, string $name): ?CalendarGiftRecipient
    {
        $key = self::nameKey($name);

        return CalendarGiftRecipient::query()->current()->where('status', '!=', CalendarGiftRecipient::STATUS_CANCELLED)->whereNotNull('phone')->orderBy('id')->get()
            ->first(fn (CalendarGiftRecipient $r) => $contact !== null && CalendarGiftRecipient::contactKey($r->phone) === $contact && self::nameKey($r->contact_name) === $key);
    }

    /** ФИО без регистра, «ё» и порядка слов. */
    private static function nameKey(string $name): string
    {
        $words = preg_split('/[^\p{L}]+/u', str_replace('ё', 'е', mb_strtolower($name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        sort($words);

        return implode(' ', $words);
    }
}
