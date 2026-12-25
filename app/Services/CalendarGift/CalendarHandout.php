<?php

namespace App\Services\CalendarGift;

use App\Jobs\CalendarGift\SendCalendarGiftNoticeJob;
use App\Models\AppSetting;
use App\Models\CalendarGiftRecipient;
use App\Models\Invoice;
use App\Models\MessengerChat;
use App\Models\User;
use App\Services\Calendar\RussianWorkingDayService;
use App\Services\Settings\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Раздача календарей по списку записавшихся (заказчик, 25.12.2026). Самовывоз: бот сообщает, что календарь готов, и
 * согласует день; код получения — у каждого свой. С очередным заказом: бот спрашивает номер счёта, с которым положить.
 *
 * Раздача каждого вида начинается кнопкой в разделе (start): уходят сообщения записавшимся, а новых бот спрашивает
 * сразу при записи. Ответы клиента — CalendarHandoutFlow, выдача — CalendarGiftService::issue.
 */
class CalendarHandout
{
    private const SETTING = 'calendar_gift.';

    /** Сколько ближайших рабочих дней предложить кнопками. */
    private const DAY_BUTTONS = 4;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly RussianWorkingDayService $workdays,
        private readonly CalendarGiftService $gifts,
    ) {}

    /** Раздача этого вида началась: календари есть, записавшихся спрашиваем сразу. */
    public function started(?string $delivery): bool
    {
        return $delivery !== null && (string) $this->settings->get($this->key($delivery), '') !== '';
    }

    /** Этому человеку календарь уже можно забирать: раздача началась или ему написали лично (кнопки в строке списка). */
    public function startedFor(CalendarGiftRecipient $r): bool
    {
        return $this->started($r->delivery)
            || ($r->delivery === CalendarGiftRecipient::DELIVERY_PICKUP && ($r->notified_at !== null || $r->pickup_code !== null));
    }

    /**
     * Начать раздачу и разослать сообщения тем, кому ещё не писали. По одной задаче на человека, с паузой: площадки
     * ограничивают частоту. Повторное нажатие досылает только новым и тем, до кого не дошло.
     *
     * @return int скольким уходит
     */
    public function start(string $delivery, User $by): int
    {
        if (! $this->started($delivery)) {
            $this->settings->set($this->key($delivery), now()->toIso8601String(), AppSetting::TYPE_STRING, $by->id,
                'Календарь в подарок: раздача началась — '.(CalendarGiftRecipient::DELIVERIES[$delivery] ?? $delivery));
        }
        $ids = $this->toNotify($delivery)->orderBy('id')->pluck('id');
        foreach ($ids as $i => $id) {
            SendCalendarGiftNoticeJob::dispatch((int) $id)->delay(now()->addSeconds($i));
        }
        Log::info('CalendarGift: handout notices queued', ['delivery' => $delivery, 'count' => $ids->count(), 'user_id' => $by->id]);

        return $ids->count();
    }

    /** Кому ещё не писали (номер счёта уже известен — спрашивать нечего). */
    public function toNotify(string $delivery): Builder
    {
        return CalendarGiftRecipient::query()->current()->waiting()->where('delivery', $delivery)
            ->whereNull('notified_at')->whereNotNull('messenger_chat_id')
            ->when($delivery === CalendarGiftRecipient::DELIVERY_WITH_ORDER, fn ($q) => $q->whereNull('invoice_number'));
    }

    /** Сообщение записавшемуся: самовывоз — календарь готов, когда заберёте; с заказом — номер счёта. */
    public function notify(CalendarGiftRecipient $r): bool
    {
        [$text, $buttons] = $this->question($r);
        $ok = $this->gifts->tell($r, $text, $buttons);
        $r->forceFill($ok ? ['notified_at' => now(), 'notice_failed_at' => null] : ['notice_failed_at' => now()])->save();
        if ($ok) {
            $this->expectAnswer($r, soft: true);
        }

        return $ok;
    }

    /**
     * Код получения — сообщением, по кнопке сотрудника (заказчик, 25.12.2026): клиент стоит в офисе или позвонил, а бота
     * не спросил. День не выбран — заодно спрашиваем. Не дошло — код всё равно есть, его можно продиктовать.
     */
    public function sendCode(CalendarGiftRecipient $r): bool
    {
        $this->ensureCode($r);
        $text = 'Код получения календаря MyZip '.e($r->campaign).': <b>'.e($r->pickup_code)."</b>\n\nНазовите его секретарю или менеджеру — вам выдадут календарь.";
        $askDay = ! $r->isHere() && ! $r->hasDayAhead();
        if (! $r->isHere()) {
            $text .= "\n\n".($askDay ? '' : 'Ждём вас: '.self::dayLabel($r->pickup_date).'. ').self::officeLine().($askDay ? "\n\nКогда вас ждать? Выберите день." : '');
        }
        $ok = $this->gifts->tell($r, $text, match (true) {
            $r->isHere() => [],
            $askDay => $this->dayButtons(),
            default => self::afterDayButtons(),
        });
        // Код — это и сообщение о готовности: общая рассылка ему второй раз не напишет.
        $r->forceFill($ok ? ['code_sent_at' => now(), 'notified_at' => $r->notified_at ?? now(), 'notice_failed_at' => null] : ['notice_failed_at' => now()])->save();
        if ($ok && $askDay) {
            $this->expectAnswer($r, soft: true);
        }

        return $ok;
    }

    /** @return array{0: string, 1: list<list<array<string, mixed>>>} */
    public function question(CalendarGiftRecipient $r): array
    {
        return $r->delivery === CalendarGiftRecipient::DELIVERY_WITH_ORDER ? $this->invoiceQuestion($r) : $this->dayQuestion($r);
    }

    /**
     * Ждём ответ и текстом. Мягко (soft) — спросили мы сами: не похоже на ответ — сообщение пойдёт обычным путём; занятый
     * другим шагом чат не трогаем. Брошенная час назад регистрация (e-mail, код) или анкета календаря — не занятый: каждый
     * шестой записавшийся (52 из 299) остановился на таком шаге, и день, написанный текстом, бот бы не понял.
     */
    public function expectAnswer(CalendarGiftRecipient $r, bool $soft): void
    {
        $chat = $r->chat;
        if ($chat === null || ($soft && self::isBusy($chat))) {
            return;
        }
        $chat->stateSet('awaiting', $r->delivery === CalendarGiftRecipient::DELIVERY_WITH_ORDER ? CalendarHandoutFlow::STEP_INVOICE : CalendarHandoutFlow::STEP_DAY);
        $chat->stateSet('cal_soft', $soft);
        $chat->save();
    }

    private static function isBusy(MessengerChat $chat): bool
    {
        $awaiting = (string) $chat->stateGet('awaiting', '');
        if ($awaiting === '') {
            return false;
        }
        $abandoned = $chat->last_message_at === null || $chat->last_message_at->lt(now()->subHour());

        return ! ($abandoned && (in_array($awaiting, ['email', 'code'], true) || str_starts_with($awaiting, 'cal_')));
    }

    /** Код получения: четыре цифры, свой у каждого в этой раздаче. Выдаётся один раз и не меняется. */
    public function ensureCode(CalendarGiftRecipient $r): string
    {
        for ($i = 0; (string) $r->pickup_code === '' && $i < 50; $i++) {
            $code = (string) random_int(1000, 9999);
            if (! CalendarGiftRecipient::query()->where('campaign', $r->campaign)->where('pickup_code', $code)->exists()) {
                $r->forceFill(['pickup_code' => $code])->save();
            }
        }

        return (string) $r->pickup_code;
    }

    public function isWorkday(CarbonImmutable $day): bool
    {
        return $this->workdays->isBusinessDay($day);
    }

    /** Ближайшие дни, когда можно забрать: сегодня — если рабочий день и офис ещё открыт. @return list<CarbonImmutable> */
    public function days(): array
    {
        $now = CarbonImmutable::now(config('app.timezone'));
        $day = $now->startOfDay();
        if ($now->hour >= (int) config('services.calendar_gift.pickup_until_hour', 18)) {
            $day = $day->addDay();
        }
        $days = [];
        for ($i = 0; count($days) < self::DAY_BUTTONS && $i < 40; $i++, $day = $day->addDay()) {
            if ($this->isWorkday($day)) {
                $days[] = $day;
            }
        }

        return $days;
    }

    /** «сегодня, 25 декабря», «понедельник, 28 декабря». */
    public static function dayLabel(CarbonImmutable|\DateTimeInterface $day): string
    {
        $day = CarbonImmutable::instance($day)->locale('ru');
        $word = match (true) {
            $day->isToday() => 'сегодня',
            $day->isTomorrow() => 'завтра',
            default => $day->isoFormat('dddd'),
        };

        return $word.', '.$day->isoFormat('D MMMM');
    }

    /** Кнопки дней и «я уже приехал». @return list<list<array<string, mixed>>> */
    public function dayButtons(): array
    {
        $rows = [];
        $row = [];
        foreach ($this->days() as $day) {
            if ($day->isToday()) {
                $rows[] = [['text' => 'Заберу сегодня', 'data' => 'cal_day:'.$day->toDateString()]];

                continue;
            }
            $row[] = ['text' => $day->locale('ru')->isoFormat('dd, D MMM'), 'data' => 'cal_day:'.$day->toDateString()];
            if (count($row) === 2) {
                $rows[] = $row;
                $row = [];
            }
        }
        $row[] = ['text' => '📅 Другой день', 'data' => 'cal_day_other'];
        $rows[] = $row;
        $rows[] = [['text' => '📍 Я уже приехал', 'data' => 'cal_here']];

        return $rows;
    }

    /** Кнопки после выбранного дня. @return list<list<array<string, mixed>>> */
    public static function afterDayButtons(): array
    {
        return [[['text' => '📍 Я приехал', 'data' => 'cal_here']], [['text' => '📅 Другой день', 'data' => 'cal_day_other']], [['text' => 'Меню', 'data' => 'menu']]];
    }

    public static function officeLine(): string
    {
        $hours = trim((string) config('services.calendar_gift.pickup_hours'));

        return 'Адрес: '.e(CalendarGiftRecipient::pickupAddress()).($hours !== '' ? ', '.e($hours) : '').'.';
    }

    /** Известный клиенту код и назначенный день — в сообщении. @return array{0: string, 1: list<list<array<string, mixed>>>} */
    private function dayQuestion(CalendarGiftRecipient $r): array
    {
        $ready = 'Ваш календарь MyZip '.e($r->campaign).' готов к выдаче 🎁'."\n\n".self::officeLine();
        $code = $r->pickup_code !== null ? 'Код получения: <b>'.e($r->pickup_code).'</b> — назовите его секретарю или менеджеру.' : null;
        // День уже назначен (по звонку) — не спрашиваем снова.
        if ($code !== null && $r->hasDayAhead()) {
            return [$ready."\n\nЖдём вас: ".self::dayLabel($r->pickup_date).'. '.$code, self::afterDayButtons()];
        }

        return [$ready."\n\n".($code !== null ? $code."\n\nКогда вас ждать? Выберите день." : 'Когда вас ждать? Выберите день — пришлём код, по которому выдадут календарь.')
            .' Уже приехали — нажмите «Я уже приехал».', $this->dayButtons()];
    }

    /** @return array{0: string, 1: list<list<array<string, mixed>>>} */
    private function invoiceQuestion(CalendarGiftRecipient $r): array
    {
        $buttons = array_map(fn (Invoice $i) => [['text' => 'Счёт № '.$i->invoice_number.' от '.$i->issued_at->format('d.m'), 'data' => 'cal_inv:'.$i->invoice_number]],
            $this->ownInvoices($r));
        $buttons[] = [['text' => '✍️ Указать номер счёта', 'data' => 'cal_inv_ask']];
        $buttons[] = [['text' => '🕓 Счёта пока нет', 'data' => 'cal_inv_none']];
        $buttons[] = [['text' => '🏢 Заберу сам из офиса', 'data' => 'cal_dlv_pickup']];

        return ['Календарь MyZip '.e($r->campaign).' готов — положим его в ваш заказ 🎁'."\n\n"
            .'Напишите номер счёта, с которым отправить календарь, например 13825.', $buttons];
    }

    /**
     * Свежие счета клиента — кнопками. Только подтвердившим e-mail в боте: номера счетов чужому человеку не показываем.
     *
     * @return list<Invoice>
     */
    private function ownInvoices(CalendarGiftRecipient $r): array
    {
        $chat = $r->chat;
        if ($chat === null || ! $chat->isVerified()) {
            return [];
        }

        return CalendarInvoiceMatcher::recent()->whereHas('request', fn ($q) => $q->whereRaw('lower(client_email) = ?', [mb_strtolower((string) $chat->email)]))
            ->orderByDesc('issued_at')->limit(3)->get()->all();
    }

    private function key(string $delivery): string
    {
        return self::SETTING.config('services.calendar_gift.campaign').'.started.'.$delivery;
    }
}
