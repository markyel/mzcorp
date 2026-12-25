<?php

namespace App\Services\CalendarGift;

use App\Models\CalendarGiftRecipient;
use App\Models\MessengerChat;
use Closure;
use Illuminate\Support\Carbon;

/**
 * Сценарий бота «Календарь в подарок» (ссылка ?start=calendar): подписаться на канал → «Я подписался» (бот канала
 * проверяет подписку) → согласие на обработку данных → ФИО, организация, контакт (телефон или e-mail) → как получить
 * календарь → запись в список получателей (CalendarGiftRecipient). Способов получения два (решение заказчика 30.11.2026):
 * самовывоз из офиса или вместе с очередным заказом — доставки отдельно нет, адрес бот не спрашивает. Записавшихся раньше
 * без выбора бот спрашивает при заходе. Лимита на организацию нет.
 *
 * Дальше — получение (25.12.2026): раздача началась — день самовывоза или номер счёта, код получения
 * (CalendarHandoutFlow). Ссылка в офисе ?start=calendar_office — запись на месте: способ не спрашиваем, код сразу.
 *
 * Кнопки — «cal_…», шаги анкеты — awaiting «cal_…»; BotConversationService передаёт их сюда до общих правил
 * (в т.ч. до проверки e-mail). $say — его отправка с журналом: fn (string $html, array $buttons = []).
 */
class CalendarGiftFlow
{
    /** Шаги анкеты по порядку: поле черновика => вопрос. */
    private const STEPS = [
        'cal_name' => ['contact_name', 'Напишите ФИО получателя.'],
        'cal_company' => ['company_name', 'Организация?'],
        'cal_phone' => ['phone', 'Телефон или e-mail для связи — по нему согласуем, как передать вам календарь.'],
    ];

    public function __construct(
        private readonly ChannelSubscriptionChecker $checker,
        private readonly CalendarHandout $handout,
        private readonly CalendarHandoutFlow $receiving,
    ) {}

    public static function isStartPayload(string $payload): bool
    {
        return str_starts_with(mb_strtolower(trim($payload)), 'calendar');
    }

    /** Ссылка с плаката в офисе: человек уже здесь. */
    public const OFFICE_PAYLOAD = 'calendar_office';

    /** Пришёл по ссылке с меткой календаря: обычной или с плаката в офисе. */
    public function startByLink(MessengerChat $chat, string $payload, Closure $say): void
    {
        str_starts_with(mb_strtolower(trim($payload)), self::OFFICE_PAYLOAD)
            ? $chat->stateSet('cal_office', now()->toDateString()) : $chat->stateForget('cal_office');
        $this->start($chat, $say);
    }

    /** Записан и заявка в силе — писать «запишитесь на календарь» незачем. */
    public function isRegistered(MessengerChat $chat): bool
    {
        return $this->recipient($chat) !== null;
    }

    /** «Я приехал», «заберу сегодня» от записавшегося. @return bool разобрали */
    public function onPickupPhrase(MessengerChat $chat, string $text, Closure $say): bool
    {
        $mine = $this->recipient($chat);

        return $mine !== null && $this->receiving->onPickupPhrase($chat, $mine, $text, $say);
    }

    /** Записывается на месте, в офисе (плакат) — только в тот же день. */
    private function inOffice(MessengerChat $chat): bool
    {
        return $chat->stateGet('cal_office') === now()->toDateString();
    }

    /**
     * Про календарь написали текстом, а не пришли по ссылке ?start=calendar (MZ2026-04238, 04.12.2026: «хотелось бы
     * оставить заявку на календари» ушло заявкой на запчасти).
     */
    public static function mentionsCalendar(string $text): bool
    {
        return preg_match('/календар/iu', $text) === 1;
    }

    public function campaign(): string
    {
        return (string) config('services.calendar_gift.campaign');
    }

    public function isOpen(): bool
    {
        $until = config('services.calendar_gift.until');

        return $until === null || now()->lte(Carbon::parse((string) $until)->endOfDay());
    }

    public function start(MessengerChat $chat, Closure $say): void
    {
        $chat->stateForget('awaiting', 'cal', 'cal_soft');
        $chat->save();
        $mine = $this->recipient($chat);
        if ($mine === null && ! $this->isOpen()) {
            $say('Запись на календарь '.$this->campaign().' закончилась. Спасибо, что вы с нами!', [[['text' => 'Меню', 'data' => 'menu']]]);

            return;
        }
        if ($mine !== null) {
            if ($mine->isIssued()) {
                $this->alreadyIssued($mine, $say);

                return;
            }
            if ($this->inOffice($chat)) {
                $this->receiving->arrived($chat, $mine, $say);

                return;
            }
            if ($this->handout->startedFor($mine) || $mine->pickup_code !== null) {
                $this->receiving->ask($chat, $mine, $say);

                return;
            }
            if ($mine->delivery === null) {
                $this->askDelivery($chat, $say, 'Вы в списке получателей календаря '.$this->campaign().".\n\n".self::DELIVERY_QUESTION);

                return;
            }
            $say('Вы уже в списке получателей календаря '.$this->campaign().".\n\n".$this->summary($mine->only(['contact_name', 'company_name', 'phone', 'delivery'])),
                [[['text' => '🔁 Сменить способ получения', 'data' => 'cal_dlv']], [['text' => '✏️ Изменить данные', 'data' => 'cal_edit']], [['text' => 'Меню', 'data' => 'menu']]]);

            return;
        }

        $buttons = [];
        if ($url = $this->checker->channelUrl($chat->channel)) {
            $buttons[] = [['text' => '📣 Подписаться на канал', 'url' => $url]];
        }
        $buttons[] = [['text' => '✅ Я подписался', 'data' => 'cal_check']];
        if ($this->inOffice($chat)) {
            $say('<b>Фирменный календарь MyZip '.$this->campaign().' в подарок</b> 🎁'."\n\n"
                .'Дарим его подписчикам нашего канала в '.$chat->channel->label().":\n"
                ."1. Подпишитесь на канал — кнопка ниже.\n"
                ."2. Нажмите «Я подписался» и оставьте контакты.\n"
                .'3. Получите код — по нему календарь выдадут сразу.', $buttons);

            return;
        }
        $say('<b>Фирменный календарь MyZip '.$this->campaign().' в подарок</b> 🎁'."\n\n"
            .'Отправим календарь подписчикам нашего канала в '.$chat->channel->label().". Два шага:\n"
            ."1. Подпишитесь на канал — кнопка ниже.\n"
            .'2. Нажмите «Я подписался», оставьте контакты и выберите, как получить календарь: '
            .'<b>самовывоз</b> из нашего офиса или <b>вместе с вашим очередным заказом</b>.', $buttons);
    }

    public function onButton(MessengerChat $chat, string $action, Closure $say, ?string $arg = null): void
    {
        // Получение: день, «я приехал», номер счёта. Выдан или записи уже нет — start() так и скажет.
        if (in_array($action, CalendarHandoutFlow::BUTTONS, true)) {
            $mine = $this->recipient($chat);
            $mine !== null && ! $mine->isIssued()
                ? $this->receiving->onButton($chat, $mine, $action, $arg, $say) : $this->start($chat, $say);

            return;
        }
        match ($action) {
            'cal_start' => $this->start($chat, $say),
            'cal_check' => $this->check($chat, $say),
            'cal_consent' => $this->askStep($chat, 'cal_name', $say),
            'cal_keep' => $this->keep($chat, $say),
            'cal_ok' => $this->save($chat, $say),
            'cal_edit' => $this->edit($chat, $say),
            'cal_dlv' => $this->askDelivery($chat, $say),
            'cal_dlv_pickup' => $this->chooseDelivery($chat, CalendarGiftRecipient::DELIVERY_PICKUP, $say),
            'cal_dlv_order' => $this->chooseDelivery($chat, CalendarGiftRecipient::DELIVERY_WITH_ORDER, $say),
            default => $this->start($chat, $say),
        };
    }

    /** Ответ на шаг анкеты (awaiting «cal_…»). */
    public function onAnswer(MessengerChat $chat, string $step, string $text, Closure $say): void
    {
        $text = trim($text);
        if (in_array($step, [CalendarHandoutFlow::STEP_DAY, CalendarHandoutFlow::STEP_INVOICE], true)) {
            $mine = $this->recipient($chat);
            $mine !== null && ! $mine->isIssued()
                ? $this->receiving->onAnswer($chat, $mine, $step, $text, $say) : $this->start($chat, $say);

            return;
        }
        $error = match ($step) {
            'cal_name' => mb_strlen($text) < 2 ? 'Напишите, пожалуйста, имя получателя.' : null,
            'cal_company' => mb_strlen($text) < 2 ? 'Напишите название компании.' : null,
            // Телефон (10+ цифр) или e-mail.
            'cal_phone' => strlen((string) preg_replace('/\D+/', '', $text)) < 10 && filter_var($text, FILTER_VALIDATE_EMAIL) === false
                ? 'Напишите телефон (например, +7 900 123-45-67) или e-mail.' : null,
            default => null,
        };
        if ($step === 'cal_dlv') {
            $this->onDeliveryText($chat, $text, $say);

            return;
        }
        if (! isset(self::STEPS[$step])) {
            $this->start($chat, $say);

            return;
        }
        if ($error !== null) {
            $say($error);

            return;
        }
        $draft = (array) $chat->stateGet('cal', []);
        $draft[self::STEPS[$step][0]] = mb_substr($text, 0, $step === 'cal_phone' ? 50 : 255);
        $chat->stateSet('cal', $draft);
        $chat->save();
        $this->next($chat, $step, $say);
    }

    private function check(MessengerChat $chat, Closure $say): void
    {
        $mine = $this->recipient($chat);
        if ($mine?->isIssued() || ($mine === null && ! $this->isOpen())) {
            $this->start($chat, $say);

            return;
        }
        $subscribed = $this->checker->isSubscribed($chat->channel, (string) $chat->external_user_id);
        if ($subscribed === null) {
            $say('Не получилось проверить подписку — попробуйте ещё раз через минуту.', [[['text' => '✅ Я подписался', 'data' => 'cal_check']]]);

            return;
        }
        if (! $subscribed) {
            $buttons = [];
            if ($url = $this->checker->channelUrl($chat->channel)) {
                $buttons[] = [['text' => '📣 Подписаться на канал', 'url' => $url]];
            }
            $buttons[] = [['text' => '✅ Я подписался', 'data' => 'cal_check']];
            $say('Пока не вижу вашей подписки на канал. Подпишитесь и нажмите «Я подписался» ещё раз.', $buttons);

            return;
        }

        $chat->stateSet('cal', ['subscribed_at' => now()->toIso8601String()]);
        $chat->save();
        $say("Спасибо за подписку! Чтобы передать календарь, нам нужны имя, компания и телефон получателя.\n\n"
            .'Нажимая «Согласен», вы соглашаетесь на обработку этих данных для передачи календаря.',
            [[['text' => '✅ Согласен', 'data' => 'cal_consent']], [['text' => 'Отмена', 'data' => 'menu']]]);
    }

    private function askStep(MessengerChat $chat, string $step, Closure $say): void
    {
        $draft = (array) $chat->stateGet('cal', []);
        if ($step === 'cal_name' && empty($draft['consent_at'])) {
            if (empty($draft['subscribed_at'])) {
                $this->start($chat, $say);

                return;
            }
            $draft['consent_at'] = now()->toIso8601String();
            $chat->stateSet('cal', $draft);
        }
        $chat->stateSet('awaiting', $step);
        $chat->save();

        // Уже знаем из профиля бота или прошлой записи — можно оставить одной кнопкой.
        $known = $this->known($chat, $step);
        $buttons = $known !== null ? [[['text' => 'Оставить: '.mb_strimwidth($known, 0, 40, '…'), 'data' => 'cal_keep']]] : [];
        if ($step === 'cal_phone') {
            array_unshift($buttons, [['text' => '📱 Отправить номер', 'contact' => true]]);
        }
        $say(self::STEPS[$step][1], $buttons);
    }

    private function keep(MessengerChat $chat, Closure $say): void
    {
        $step = (string) $chat->stateGet('awaiting', '');
        $known = isset(self::STEPS[$step]) ? $this->known($chat, $step) : null;
        if ($known === null) {
            $this->start($chat, $say);

            return;
        }
        $this->onAnswer($chat, $step, $known, $say);
    }

    private function next(MessengerChat $chat, string $step, Closure $say): void
    {
        $steps = array_keys(self::STEPS);
        $i = array_search($step, $steps, true);
        if ($i !== false && isset($steps[$i + 1])) {
            $this->askStep($chat, $steps[$i + 1], $say);

            return;
        }
        $chat->stateForget('awaiting');
        $draft = (array) $chat->stateGet('cal', []);
        if ($this->inOffice($chat)) {
            $chat->stateSet('cal', array_merge($draft, ['delivery' => CalendarGiftRecipient::DELIVERY_PICKUP]));
        }
        $chat->save();
        if (empty(((array) $chat->stateGet('cal', []))['delivery'])) {
            $this->askDelivery($chat, $say);

            return;
        }
        $this->confirm($chat, $say);
    }

    private const DELIVERY_QUESTION = 'Как вам удобнее получить календарь?';

    /**
     * Вопрос о способе получения. Ответ ждём и текстом (awaiting «cal_dlv»): MZ2026-04390, 04.12.2026 — на вопрос
     * написали «По почте», бот не понял, запись пропала, а «Календарь» потом ушёл заявкой на запчасти.
     */
    private function askDelivery(MessengerChat $chat, Closure $say, string $question = self::DELIVERY_QUESTION): void
    {
        $chat->stateSet('awaiting', 'cal_dlv');
        $chat->save();
        $say($question, self::deliveryButtons());
    }

    /** Способ получения текстом: «заберу из офиса», «с заказом»; иное (почта, курьер) — только два способа, кнопкой. */
    private function onDeliveryText(MessengerChat $chat, string $text, Closure $say): void
    {
        $delivery = self::deliveryFromText($text);
        if ($delivery !== null) {
            $this->chooseDelivery($chat, $delivery, $say);

            return;
        }
        $this->askDelivery($chat, $say, 'Отдельно календарь не отправляем — получить его можно двумя способами: '
            .'<b>самовывоз</b> из нашего офиса или <b>вместе с вашим очередным заказом</b>. Выберите, пожалуйста, кнопкой.');
    }

    public static function deliveryFromText(string $text): ?string
    {
        $t = mb_strtolower($text);
        $pickup = preg_match('/самовывоз|забер|забрать|офис|заед/u', $t) === 1;
        $order = preg_match('/заказ/u', $t) === 1;

        return match (true) {
            $pickup && ! $order => CalendarGiftRecipient::DELIVERY_PICKUP,
            $order && ! $pickup => CalendarGiftRecipient::DELIVERY_WITH_ORDER,
            default => null,
        };
    }

    /** @return list<list<array{text: string, data: string}>> */
    private static function deliveryButtons(): array
    {
        return [
            [['text' => '🏢 Самовывоз из офиса', 'data' => 'cal_dlv_pickup']],
            [['text' => '📦 Вместе с очередным заказом', 'data' => 'cal_dlv_order']],
        ];
    }

    /** Выбор способа: в анкете — в черновик и к проверке; у записавшегося — сразу в запись. */
    private function chooseDelivery(MessengerChat $chat, string $delivery, Closure $say): void
    {
        $chat->stateForget('awaiting');
        $chat->save();
        $draft = (array) $chat->stateGet('cal', []);
        if (! empty($draft['contact_name']) && ! empty($draft['subscribed_at'])) {
            $draft['delivery'] = $delivery;
            $chat->stateSet('cal', $draft);
            $chat->save();
            $this->confirm($chat, $say);

            return;
        }
        $mine = $this->recipient($chat);
        if ($mine === null) {
            $this->start($chat, $say);

            return;
        }
        if ($mine->isIssued()) {
            $this->alreadyIssued($mine, $say);

            return;
        }
        // Календарь уже на складе с заказом — второй в офисе не выдаём.
        if ($mine->warehouse_told_at !== null) {
            $this->receiving->ask($chat, $mine, $say);

            return;
        }
        $mine->forceFill($mine->delivery === $delivery ? ['delivery' => $delivery]
            : ['delivery' => $delivery, 'pickup_date' => null, 'arrived_at' => null, 'invoice_number' => null, 'ship_from' => null, 'notified_at' => null, 'notice_failed_at' => null])->save();
        if ($this->handout->started($delivery)) {
            $this->receiving->ask($chat, $mine, $say);

            return;
        }
        $say('Записали. Получение: '.self::deliveryText($delivery), [[['text' => 'Меню', 'data' => 'menu']]]);
    }

    private function confirm(MessengerChat $chat, Closure $say): void
    {
        $say("Проверьте, всё ли верно:\n\n".$this->summary((array) $chat->stateGet('cal', [])),
            [[['text' => '✅ Всё верно', 'data' => 'cal_ok']], [['text' => '🔁 Сменить способ получения', 'data' => 'cal_dlv']],
                [['text' => '✏️ Заполнить заново', 'data' => 'cal_edit']]]);
    }

    /** Что будет дальше при выбранном способе. */
    public static function deliveryText(string $delivery): string
    {
        return $delivery === CalendarGiftRecipient::DELIVERY_PICKUP
            ? 'самовывоз из нашего офиса — '.e(CalendarGiftRecipient::pickupAddress()).'. Напишем вам сюда, когда календарь будет готов к выдаче.'
            : 'положим календарь в ваш очередной заказ у нас.';
    }

    private function save(MessengerChat $chat, Closure $say): void
    {
        $draft = (array) $chat->stateGet('cal', []);
        if (empty($draft['contact_name']) || empty($draft['phone']) || empty($draft['subscribed_at'])) {
            $this->start($chat, $say);

            return;
        }
        if (! isset(CalendarGiftRecipient::DELIVERIES[$draft['delivery'] ?? ''])) {
            $this->askDelivery($chat, $say);

            return;
        }
        $before = $this->recipient($chat);
        if ($before?->isIssued()) {
            $this->start($chat, $say);

            return;
        }
        // Уже на складе с заказом — способ не меняется, только данные; сменил способ — день и счёт прежнего не нужны,
        // и сообщение о прежнем способе не в счёт: о новом напишем.
        if ($before?->warehouse_told_at !== null) {
            $draft['delivery'] = $before->delivery;
        }
        $stale = $before !== null && $before->delivery !== $draft['delivery'] ? ['pickup_date' => null, 'arrived_at' => null, 'invoice_number' => null, 'ship_from' => null, 'notified_at' => null, 'notice_failed_at' => null] : [];
        $saved = CalendarGiftRecipient::query()->updateOrCreate(
            ['campaign' => $this->campaign(), 'channel' => $chat->channel->value, 'external_user_id' => (string) $chat->external_user_id],
            [
                'messenger_chat_id' => $chat->id,
                'contact_name' => $draft['contact_name'],
                'company_name' => $draft['company_name'] ?? null,
                'phone' => $draft['phone'] ?? null,
                'delivery' => $draft['delivery'],
                'organization_id' => $chat->organization_id,
                'status' => CalendarGiftRecipient::STATUS_NEW,
                'consent_at' => $draft['consent_at'] ?? now(),
                'subscribed' => true,
                'subscription_checked_at' => $draft['subscribed_at'],
                // Отменённая (отписался — RecheckCalendarGiftSubscriptionsJob) и записавшийся снова — заявка снова в силе.
                'cancelled_at' => null,
                'cancel_reason' => null,
            ] + $stale,
        );
        $chat->stateForget('awaiting', 'cal');
        $chat->save();
        $saved->setRelation('chat', $chat);
        if ($this->inOffice($chat)) {
            $this->receiving->arrived($chat, $saved, $say);

            return;
        }
        // Раздача уже идёт — сразу день самовывоза или номер счёта.
        if ($this->handout->started($saved->delivery)) {
            $say('Готово! Вы в списке получателей календаря '.$this->campaign().'.');
            $this->receiving->ask($chat, $saved, $say);

            return;
        }
        $say('Готово! Вы в списке получателей календаря '.$this->campaign().'. Получение: '.self::deliveryText($draft['delivery'])
            .' Оставайтесь с нами в канале 🙂', [[['text' => 'Меню', 'data' => 'menu']]]);
    }

    /** «Изменить данные» — анкета заново; подписку проверяем снова (могла пропасть). */
    private function edit(MessengerChat $chat, Closure $say): void
    {
        $this->check($chat, $say);
    }

    private function recipient(MessengerChat $chat): ?CalendarGiftRecipient
    {
        // Чат — тот же экземпляр: шаг диалога пишут и сюда, и в CalendarHandout.
        return CalendarGiftRecipient::query()->where('campaign', $this->campaign())
            ->where('channel', $chat->channel->value)->where('external_user_id', (string) $chat->external_user_id)
            ->where('status', '!=', CalendarGiftRecipient::STATUS_CANCELLED)->first()?->setRelation('chat', $chat);
    }

    private function alreadyIssued(CalendarGiftRecipient $mine, Closure $say): void
    {
        $say('Календарь '.$this->campaign().($mine->delivery === CalendarGiftRecipient::DELIVERY_WITH_ORDER ? ' уже отправлен с вашим заказом' : ' вы уже получили')
            .($mine->sent_at ? ' '.$mine->sent_at->format('d.m.Y') : '').'. Спасибо, что вы с нами!', [[['text' => 'Меню', 'data' => 'menu']]]);
    }

    /** Значение шага из прошлой записи или профиля бота (имя, телефон, компания). */
    private function known(MessengerChat $chat, string $step): ?string
    {
        $field = self::STEPS[$step][0];
        $value = $this->recipient($chat)?->{$field} ?? match ($field) {
            'contact_name' => $chat->contact_name,
            'company_name' => $chat->company_name ?: $chat->organization?->name,
            'phone' => $chat->phone,
            default => null,
        };
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }

    /** @param  array<string, mixed>  $d */
    private function summary(array $d): string
    {
        $e = fn ($v) => e((string) ($v ?? '—'));

        return '👤 '.$e($d['contact_name'] ?? null)."\n🏢 ".$e($d['company_name'] ?? null)."\n📞 ".$e($d['phone'] ?? null)
            ."\n🎁 ".$e(CalendarGiftRecipient::DELIVERIES[$d['delivery'] ?? ''] ?? 'способ получения не выбран');
    }
}
