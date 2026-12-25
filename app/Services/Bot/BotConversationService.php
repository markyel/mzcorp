<?php

namespace App\Services\Bot;

use App\Models\MessengerChat;
use App\Models\MessengerMessage;
use App\Models\Organization;
use App\Models\OrganizationLinkRequest;
use App\Services\Clients\OrganizationLinkGuard;
use App\Services\Clients\OrganizationRegistryService;
use Illuminate\Support\Facades\Log;

/**
 * Бот заявок MyZip в Telegram и MAX — без модели, кнопками и командами.
 *
 * Решение заказчика (12.10.2026): лишнего не спрашиваем. Для цены по
 * M-артикулу достаточно подтверждённого e-mail (код из письма). Анкета — имя,
 * телефон, организация — только при отправке ПЕРВОЙ заявки, каждый вопрос
 * можно пропустить («Отправить без анкеты» — все сразу); пропущенное больше
 * не спрашиваем, дополнить можно в «Моих данных».
 *
 * state.awaiting — чего ждём: email | code | name | phone | inn | org_confirm |
 * company | draft. state.flow — зачем спрашиваем данные: submit (анкета перед
 * заявкой) | profile (правка из «Моих данных»).
 */
class BotConversationService
{
    /** Ограничение от злоупотреблений, сообщений клиента. */
    public const LIMIT_PER_10_MIN = 30;

    public const LIMIT_PER_DAY = 200;

    /** Строк в черновике заявки. */
    public const DRAFT_MAX_LINES = 100;

    /** Режим «Ответить» без сообщений клиента столько минут — разговор по заявке закончен. */
    public const REPLY_IDLE_MINUTES = 30;

    /** Не ответил на «новая заявка или к этой?» — столько минут ждём и передаём менеджеру этой заявки сами. */
    public const NEED_WAIT_MINUTES = 15;

    /** Ответил «к этой заявке» — столько минут не переспрашиваем. */
    private const SAME_REQUEST_MINUTES = 120;

    /** Сколько символов непонятого события площадки хранить в журнале. */
    private const RAW_MAX_CHARS = 16000;

    /** Вопросы анкеты по порядку. */
    private const QUESTIONS = ['name', 'phone', 'org'];

    private const MENU = [
        [['text' => '💰 Цена по артикулу', 'data' => 'price'], ['text' => '📝 Новая заявка', 'data' => 'req']],
        [['text' => '📋 Мои заявки', 'data' => 'list'], ['text' => '👤 Мои данные', 'data' => 'profile']],
    ];

    private ?BotMessenger $messenger = null;

    public function __construct(
        private readonly BotMessengers $messengers,
        private readonly BotEmailVerifier $verifier,
        private readonly BotPriceService $prices,
        private readonly BotRequestService $requests,
        private readonly OrganizationRegistryService $registry,
        private readonly OrganizationLinkGuard $linkGuard,
        private readonly BotThreadService $thread,
        private readonly BotIntakeStore $store,
        private readonly BotRequestNotifier $notifier,
        private readonly \App\Services\Request\RequestStateService $states,
    ) {}

    public function handle(BotUpdate $u): void
    {
        $this->messenger = $this->messengers->for($u->channel);
        if ($this->messenger === null) {
            Log::warning('BotConversation: no token for channel', ['channel' => $u->channel->value]);

            return;
        }

        $chat = MessengerChat::query()->firstOrNew(['channel' => $u->channel->value, 'external_user_id' => $u->userId]);
        $chat->fill([
            'chat_id' => $u->chatId,
            'username' => $u->username ?? $chat->username,
            'first_name' => $u->firstName ?? $chat->first_name,
            'last_name' => $u->lastName ?? $chat->last_name,
            'last_message_at' => now(),
        ]);
        $chat->messages_count = (int) $chat->messages_count + 1;
        $chat->save();

        $in = MessengerMessage::create([
            'messenger_chat_id' => $chat->id,
            'direction' => 'in',
            'kind' => match (true) {
                $u->isCallback() => 'callback',
                $u->isStart => 'start',
                $u->contactPhone !== null => 'contact',
                default => 'text',
            },
            'text' => $u->isCallback() ? $u->callbackData : ($u->contactPhone ?? mb_substr($u->text, 0, 4000)),
            'meta' => self::journalMeta($u),
        ]);

        if ($chat->blocked_at !== null) {
            return;
        }
        if ($u->isCallback()) {
            $this->messenger->answerCallback((string) $u->callbackId);
        }
        // Чат ведёт менеджер (BotLiveChatService): бот молчит, сообщение видно в его окне. Тишина вышла —
        // чат возвращается боту, и это сообщение бот разбирает как обычно.
        if ($chat->taken_by_user_id !== null) {
            $live = app(BotLiveChatService::class);
            if (BotLiveChatService::isTaken($chat)) {
                if ($u->files !== []) {
                    [$stored] = $this->downloadAll($chat, $u->files, 'bot-thread');
                    $in->forceFill(['meta' => array_merge((array) $in->meta, ['attachments' => array_values($stored)])])->save();
                }
                $live->clientWrote($chat, $in);

                return;
            }
            $live->release($chat, 'timeout');
        }
        if ($this->overLimit($chat)) {
            return;
        }

        try {
            $this->route($chat, $u);
        } catch (\Throwable $e) {
            Log::error('BotConversation: handling failed', ['chat_id' => $chat->id, 'error' => $e->getMessage()]);
            $this->say($chat, 'Что-то пошло не так. Попробуйте ещё раз чуть позже или напишите нам на почту.');
        }
    }

    /**
     * Что ещё было во входящем, кроме текста: имена файлов, пометка пересылки, а если бот
     * не понял ничего — само событие площадки, чтобы было по чему разбирать.
     */
    public static function journalMeta(BotUpdate $u): ?array
    {
        $meta = [];
        if ($u->files !== []) {
            $meta['files'] = array_map(fn (array $f) => (string) ($f['name'] ?? ($f['kind'] === 'photo' ? 'фото' : 'файл')), $u->files);
        }
        if ($u->forwarded) {
            $meta['forwarded'] = true;
        }
        if ($u->isEmpty() && $u->raw !== []) {
            $json = (string) json_encode($u->raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $meta['raw'] = mb_strlen($json) <= self::RAW_MAX_CHARS ? $u->raw : ['truncated' => mb_substr($json, 0, self::RAW_MAX_CHARS)];
        }

        return $meta !== [] ? $meta : null;
    }

    private function route(MessengerChat $chat, BotUpdate $u): void
    {
        $text = trim($u->text);
        $lower = mb_strtolower($text);

        if ($u->isCallback()) {
            $this->onButton($chat, (string) $u->callbackData);

            return;
        }
        if ($u->isStart) {
            // Ссылка «Календарь в подарок» (?start=calendar): свой сценарий, без подтверждения e-mail.
            $payload = (string) preg_replace('/^\/start\s*/u', '', $text);
            if (\App\Services\CalendarGift\CalendarGiftFlow::isStartPayload($payload)) {
                app(\App\Services\CalendarGift\CalendarGiftFlow::class)->startByLink($chat, $payload, $this->sayTo($chat));

                return;
            }
            $chat->stateForget('awaiting', 'flow');
            $chat->save();
            // Пока идёт запись на календарь — кнопка к нему: приходят и по обычной ссылке (MZ2026-04238).
            $calendar = app(\App\Services\CalendarGift\CalendarGiftFlow::class);
            $this->say($chat, 'Здравствуйте! Это бот MyZip — запчасти для лифтов и эскалаторов. '
                .'Здесь можно узнать цену и наличие по артикулу M… и оформить заявку.',
                $calendar->isOpen() ? [[['text' => '🎁 Календарь MyZip '.$calendar->campaign().' в подарок', 'data' => 'cal_start']]] : []);
            $chat->isVerified() ? $this->menu($chat) : $this->askEmail($chat);

            return;
        }
        if (in_array($lower, ['/cancel', 'отмена', 'отменить'], true)) {
            $chat->stateForget('awaiting', 'flow');
            $chat->save();
            $this->say($chat, 'Хорошо, отменили.');
            $chat->isVerified() ? $this->menu($chat) : $this->askEmail($chat);

            return;
        }

        $awaiting = (string) $chat->stateGet('awaiting', '');

        // Сами спросили день или номер счёта для календаря, а человек пишет о другом — обычным путём.
        if (\App\Services\CalendarGift\CalendarHandoutFlow::notForUs($chat, $awaiting, $text)) {
            $chat->stateForget('awaiting', 'cal_soft');
            $chat->save();
            $awaiting = '';
        }

        // Анкета «Календарь в подарок»: имя, компания, телефон, адрес — до общих правил (артикулы, файлы, e-mail).
        if (str_starts_with($awaiting, 'cal_')) {
            $flow = app(\App\Services\CalendarGift\CalendarGiftFlow::class);
            if ($u->contactPhone !== null && $awaiting === 'cal_phone') {
                $flow->onAnswer($chat, $awaiting, $u->contactPhone, $this->sayTo($chat));
            } elseif ($u->files !== [] || $u->isEmpty()) {
                $this->say($chat, 'Пришлите, пожалуйста, ответ текстом.');
            } else {
                $flow->onAnswer($chat, $awaiting, $text, $this->sayTo($chat));
            }

            return;
        }

        // «Ответить» и полчаса тишины — разговор по заявке закончен, следующее сообщение уже не к ней
        // (MZ2026-00881, 11.11.2026: режим держался до «Готово, в меню», артикул через час ушёл бы в заявку).
        if ($awaiting === 'reply') {
            if ((int) $chat->stateGet('reply_at', 0) < now()->subMinutes(self::REPLY_IDLE_MINUTES)->getTimestamp()) {
                $chat->stateForget('awaiting', 'reply_request_id', 'reply_at');
                $awaiting = '';
            } else {
                $chat->stateSet('reply_at', time());
            }
            $chat->save();
        }

        // Кнопки анкеты в Telegram при «Отправить номер» — обычная клавиатура:
        // нажатие приходит текстом.
        if (in_array($awaiting, ['name', 'phone', 'inn', 'company'], true)) {
            if ($lower === 'пропустить') {
                $this->skip($chat);

                return;
            }
            if ($lower === 'отправить без анкеты') {
                $this->skipAll($chat);

                return;
            }
        }
        // Фото и файлы — всегда в черновик заявки (подпись — её текст).
        if ($u->files !== []) {
            $this->onFiles($chat, $u);

            return;
        }
        if ($u->contactPhone !== null && $awaiting === 'phone') {
            $this->savePhone($chat, $u->contactPhone);

            return;
        }
        // Бот ничего не разобрал — не меню в ответ (клиент решит, что фото ушли), а прямо сказать.
        // Шаг диалога не трогаем: следующее сообщение продолжит то, что ждали.
        if ($u->isEmpty()) {
            $this->say($chat, 'Не смог прочитать это сообщение: бот понимает текст, фото и файлы (Excel, PDF, Word). '
                .'Если отправляли фото или файл — пришлите его сюда ещё раз через скрепку 📎.');

            return;
        }

        // «Я приехал», «заберу сегодня» от записавшегося на самовывоз — код получения. Идёт разговор с менеджером по
        // заявке — только если назвали календарь: приезжают и за заказом.
        $calendar = \App\Services\CalendarGift\CalendarGiftFlow::class;
        if (in_array($awaiting, ['', 'email', 'code'], true) && \App\Services\CalendarGift\CalendarHandoutFlow::isPickupPhrase($text)
            && ($calendar::mentionsCalendar($text) || $this->ongoingConversation($chat) === null)
            && app($calendar)->onPickupPhrase($chat, $text, $this->sayTo($chat))) {
            return;
        }
        // Уже записан и пишет про календарь — его запись: день, счёт, код, а не «запишитесь».
        if (in_array($awaiting, ['', 'email', 'code'], true) && $calendar::mentionsCalendar($text)
            && (int) $chat->stateGet('cal_declined_at', 0) < now()->subDay()->getTimestamp()
            && app($calendar)->isRegistered($chat)) {
            app($calendar)->start($chat, $this->sayTo($chat));

            return;
        }

        // Про календарь текстом (MZ2026-04238, 04.12.2026: «заявка на календари» стала заявкой на запчасти, до того бот
        // трижды ответил «не похоже на e-mail») — спрашиваем: календарь или всё же заявка. Не в анкете заявки и не в
        // разговоре с менеджером; ответил «это заявка» — сутки не переспрашиваем. В черновике заявки — тоже (MZ2026-04390,
        // MZ2026-04470: «Заявка» → «Календарь 2027» → «Отправить» — заявка на запчасти, а в список получателей не попали).
        if (in_array($awaiting, ['', 'email', 'code', 'draft'], true) && \App\Services\CalendarGift\CalendarGiftFlow::mentionsCalendar($text)
            && app(\App\Services\CalendarGift\CalendarGiftFlow::class)->isOpen()
            && (int) $chat->stateGet('cal_declined_at', 0) < now()->subDay()->getTimestamp()) {
            $this->askCalendarOrRequest($chat, $text);

            return;
        }

        // Ждём e-mail или код, а прислали артикул — запоминаем, цена после подтверждения.
        if (in_array($awaiting, ['email', 'code'], true) && BotPriceService::skusIn($text) !== []) {
            $chat->stateSet('after_verify', BotPriceService::skusIn($text));
            $chat->save();
            $this->say($chat, 'Цену покажу сразу после подтверждения e-mail. '
                .($awaiting === 'code' ? 'Пришлите код из письма.' : 'Пришлите ваш e-mail.'));

            return;
        }

        if ($awaiting !== '' && ! str_starts_with($text, '/')) {
            $this->onAwaiting($chat, $awaiting, $text);

            return;
        }

        if (! $chat->isVerified()) {
            $skus = BotPriceService::skusIn($text);
            if ($skus !== []) {
                $chat->stateSet('after_verify', $skus);
                $chat->save();
            }
            $this->say($chat, 'Цены и заявки доступны после подтверждения e-mail — это одно письмо с кодом.');
            $this->askEmail($chat);

            return;
        }

        // Идёт разговор с менеджером по заявке — ответ клиента ему же. Одни артикулы — то ли дополнение
        // к заявке, то ли запрос цены (меню обещает «пришлите артикул — покажу цену»): спрашиваем.
        if ($text !== '' && ! str_starts_with($text, '/')
            && ($ongoing = $this->ongoingConversation($chat)) !== null) {
            match (true) {
                BotPriceService::onlySkus($text) => $this->askSkuIntent($chat, $ongoing, $text),
                $this->maybeNewNeed($chat, $ongoing, $text) => $this->askNewOrSame($chat, $ongoing, $text),
                default => $this->passToManager($chat, $ongoing, $text),
            };

            return;
        }

        match (true) {
            $lower === '/price' => $this->onButton($chat, 'price'),
            $lower === '/request' => $this->onButton($chat, 'req'),
            $lower === '/profile' => $this->onButton($chat, 'profile'),
            $lower === '/requests' => $this->onButton($chat, 'list'),
            BotPriceService::skusIn($text) !== [] => $this->showPrices($chat, BotPriceService::skusIn($text)),
            $text !== '' && ! str_starts_with($text, '/') => $this->offerDraftFromText($chat, $text),
            default => $this->menu($chat),
        };
    }

    /* ───────────────────────────── Кнопки ───────────────────────────── */

    private function onButton(MessengerChat $chat, string $data): void
    {
        [$action, $arg] = array_pad(explode(':', $data, 2), 2, null);

        // «Календарь в подарок» — без подтверждения e-mail.
        if (str_starts_with($action, 'cal_')) {
            app(\App\Services\CalendarGift\CalendarGiftFlow::class)->onButton($chat, $action, $this->sayTo($chat), $arg);

            return;
        }
        // «Нет, это заявка на запчасти» под вопросом про календарь — дальше обычным путём, с тем же текстом.
        if ($action === 'notcal') {
            $this->notCalendar($chat);

            return;
        }

        // До подтверждения e-mail — только кнопки самого подтверждения.
        if (! $chat->isVerified() && ! in_array($action, ['code_resend', 'email_change'], true)) {
            $this->askEmail($chat);

            return;
        }

        match ($action) {
            'menu' => $this->menu($chat),
            'price' => $this->askPrice($chat),
            'req' => $this->startDraft($chat),
            'add' => $this->addToDraft($chat, (string) $arg),
            'draft_text' => $this->draftFromSavedText($chat),
            'send' => $this->send($chat),
            'clear' => $this->clearDraft($chat),
            'profile' => $this->profile($chat),
            'edit' => $this->editField($chat, (string) $arg),
            'email_change' => $this->askEmail($chat),
            'code_resend' => $this->resendCode($chat),
            'skip' => $this->skip($chat),
            'skip_all' => $this->skipAll($chat),
            'org_yes' => $this->confirmOrganization($chat),
            'org_no' => $this->ask($chat, 'org', 'Хорошо, проверьте ИНН. '),
            'no_inn' => $this->askCompany($chat),
            'reply' => $this->startReply($chat, (int) $arg),
            'tomgr' => $this->savedTextToManager($chat, (int) $arg),
            'tomgrf' => $this->savedTextToManager($chat, (int) $arg, force: true),
            'neednew' => $this->needToNewRequest($chat),
            'needsame' => $this->needToSameRequest($chat),
            'skuprice' => $this->priceFromSavedText($chat),
            'list' => $this->listRequests($chat),
            'kp' => $this->resendDocument($chat, (int) $arg, invoice: false),
            'inv' => $this->resendDocument($chat, (int) $arg, invoice: true),
            'askinv' => $this->askInvoice($chat, (int) $arg),
            default => $this->menu($chat),
        };
    }

    private function onAwaiting(MessengerChat $chat, string $awaiting, string $text): void
    {
        match ($awaiting) {
            'email' => $this->onEmail($chat, $text),
            'code' => $this->onCode($chat, $text),
            'name' => $this->onName($chat, $text),
            'phone' => $this->savePhone($chat, $text),
            'inn' => $this->onInn($chat, $text),
            'org_confirm' => $this->say($chat, 'Нажмите «Да» или «Нет» под сообщением с организацией.'),
            'company' => $this->onCompany($chat, $text),
            'draft' => $this->appendToDraft($chat, $text),
            'reply' => $this->onReply($chat, $text),
            default => $this->menu($chat),
        };
    }

    /* ───────────────────────── Подтверждение e-mail ───────────────────────── */

    private function askEmail(MessengerChat $chat): void
    {
        $this->setAwaiting($chat, 'email');
        $this->say($chat, 'Укажите рабочий e-mail — пришлём на него код подтверждения. На этот адрес придут предложения и счета.');
    }

    private function onEmail(MessengerChat $chat, string $text): void
    {
        $email = mb_strtolower(trim($text));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->say($chat, 'Не похоже на e-mail. Пришлите адрес вида name@company.ru.');

            return;
        }
        $res = $this->verifier->send($chat, $email);
        if (! $res['ok']) {
            $this->say($chat, ($res['reason'] ?? '') === 'throttled'
                ? 'Слишком много писем с кодом. Попробуйте через полчаса.'
                : 'Не получилось отправить письмо. Проверьте адрес или попробуйте позже.');

            return;
        }
        $this->setAwaiting($chat, 'code');
        $this->say($chat, 'Отправили код на <b>'.e($email).'</b>. Пришлите его сюда (6 цифр). Письмо может прийти через минуту, проверьте «Спам».', [[
            ['text' => '🔁 Отправить ещё раз', 'data' => 'code_resend'],
            ['text' => '✉️ Другой e-mail', 'data' => 'email_change'],
        ]]);
    }

    private function resendCode(MessengerChat $chat): void
    {
        $email = (string) $chat->stateGet('pending_email', '');
        $email !== '' ? $this->onEmail($chat, $email) : $this->askEmail($chat);
    }

    private function onCode(MessengerChat $chat, string $text): void
    {
        if (! preg_match('/^\D*(\d\D*){6}$/u', $text)) {
            $this->say($chat, 'Пришлите 6 цифр из письма. Или нажмите «Другой e-mail».', [[['text' => '✉️ Другой e-mail', 'data' => 'email_change']]]);

            return;
        }
        $res = $this->verifier->verify($chat, $text);
        if (! $res['ok']) {
            match ($res['reason'] ?? '') {
                'mismatch' => $this->say($chat, 'Код не подошёл. Проверьте и пришлите ещё раз.'),
                'expired' => $this->say($chat, 'Код устарел.', [[['text' => '🔁 Отправить новый', 'data' => 'code_resend']]]),
                'too_many_attempts' => $this->say($chat, 'Слишком много попыток.', [[['text' => '🔁 Отправить новый код', 'data' => 'code_resend']]]),
                default => $this->askEmail($chat),
            };

            return;
        }
        $chat->stateForget('awaiting');
        $chat->save();
        $this->say($chat, '✅ E-mail подтверждён.');

        // Сменили адрес из «Моих данных» — вернуться туда.
        if ($chat->stateGet('flow') === 'profile') {
            $chat->stateForget('flow');
            $chat->save();
            $this->profile($chat);

            return;
        }
        $skus = (array) $chat->stateGet('after_verify', []);
        $chat->stateForget('after_verify');
        $chat->save();
        $skus !== [] ? $this->showPrices($chat, $skus) : $this->menu($chat);
    }

    /* ───────────────────────────── Анкета ───────────────────────────── */

    /** Есть ли у клиента ответ на вопрос анкеты. */
    private function answered(MessengerChat $chat, string $question): bool
    {
        return match ($question) {
            'name' => trim((string) $chat->contact_name) !== '',
            'phone' => trim((string) $chat->phone) !== '',
            'org' => $chat->organization_id !== null || trim((string) $chat->company_name) !== '',
            default => true,
        };
    }

    /** Следующий незаданный вопрос анкеты перед заявкой; false — вопросов нет. */
    private function askNextQuestion(MessengerChat $chat): bool
    {
        $skipped = (array) $chat->stateGet('skipped', []);
        foreach (self::QUESTIONS as $q) {
            if (! $this->answered($chat, $q) && ! in_array($q, $skipped, true)) {
                $this->ask($chat, $q);

                return true;
            }
        }

        return false;
    }

    private function ask(MessengerChat $chat, string $question, ?string $prefix = null): void
    {
        $inSubmit = $chat->stateGet('flow') === 'submit';
        $skip = $inSubmit
            ? [['text' => 'Пропустить', 'data' => 'skip'], ['text' => 'Отправить без анкеты', 'data' => 'skip_all']]
            : [['text' => 'Отмена', 'data' => 'profile']];

        match ($question) {
            'name' => $this->askWith($chat, 'name', ($prefix ?? '').'Как к вам обращаться?', [$skip]),
            'phone' => $this->askWith($chat, 'phone', ($prefix ?? '').'Телефон для связи — кнопкой или текстом.',
                [[['text' => '📱 Отправить номер', 'contact' => true]], $skip]),
            default => $this->askWith($chat, 'inn', ($prefix ?? '').'ИНН вашей организации — найдём её в реестре.',
                [[['text' => 'У меня нет ИНН', 'data' => 'no_inn']], $skip]),
        };
    }

    private function askWith(MessengerChat $chat, string $awaiting, string $text, array $buttons): void
    {
        $this->setAwaiting($chat, $awaiting);
        $this->say($chat, $text, $buttons);
    }

    /** Ответ записан или вопрос пропущен — дальше по сценарию. */
    private function continueFlow(MessengerChat $chat): void
    {
        $chat->stateForget('awaiting');
        $chat->save();
        $flow = (string) $chat->stateGet('flow', '');

        if ($flow === 'submit') {
            if (! $this->askNextQuestion($chat)) {
                $this->submit($chat);
            }

            return;
        }
        $chat->stateForget('flow');
        $chat->save();
        $flow === 'profile' ? $this->profile($chat) : $this->menu($chat);
    }

    private function skip(MessengerChat $chat): void
    {
        $question = match ((string) $chat->stateGet('awaiting', '')) {
            'name' => 'name',
            'phone' => 'phone',
            'inn', 'company', 'org_confirm' => 'org',
            default => null,
        };
        if ($question !== null) {
            $skipped = (array) $chat->stateGet('skipped', []);
            $skipped[] = $question;
            $chat->stateSet('skipped', array_values(array_unique($skipped)));
        }
        $this->continueFlow($chat);
    }

    private function skipAll(MessengerChat $chat): void
    {
        $chat->stateSet('skipped', self::QUESTIONS);
        $chat->stateForget('awaiting');
        $chat->save();
        $chat->stateGet('flow') === 'submit' ? $this->submit($chat) : $this->continueFlow($chat);
    }

    private function onName(MessengerChat $chat, string $text): void
    {
        $name = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if (mb_strlen($name) < 2 || mb_strlen($name) > 200) {
            $this->say($chat, 'Напишите, как к вам обращаться, или нажмите «Пропустить».');

            return;
        }
        $chat->contact_name = $name;
        $chat->save();
        $this->continueFlow($chat);
    }

    private function savePhone(MessengerChat $chat, string $text): void
    {
        $digits = preg_replace('/\D+/', '', $text) ?? '';
        if (strlen($digits) === 11 && $digits[0] === '8') {
            $digits = '7'.substr($digits, 1);
        }
        if (strlen($digits) === 10) {
            $digits = '7'.$digits;
        }
        if (strlen($digits) < 11 || strlen($digits) > 15) {
            $this->say($chat, 'Не похоже на номер телефона. Пришлите номер вида +7 900 123-45-67 или нажмите «Пропустить».');

            return;
        }
        $chat->phone = '+'.$digits;
        $chat->save();
        $this->continueFlow($chat);
    }

    private function onInn(MessengerChat $chat, string $text): void
    {
        $inn = preg_replace('/\D+/', '', $text) ?? '';
        if (! in_array(strlen($inn), [9, 10, 12], true)) {
            $this->say($chat, 'ИНН — 10 цифр у организации, 12 у ИП. Пришлите ещё раз, нажмите «У меня нет ИНН» или «Пропустить».');

            return;
        }

        $res = $this->registry->resolveForIngest($inn);
        $org = $res['org'] ?? null;
        if ($res['status'] === 'ok' && $org !== null) {
            $chat->inn = $inn;
            $chat->stateSet('org_candidate', $org->id);
            $this->setAwaiting($chat, 'org_confirm');
            $this->say($chat, 'Организация: <b>'.e((string) $org->name).'</b>, ИНН '.e($inn).'. Верно?', [[
                ['text' => '✅ Да', 'data' => 'org_yes'],
                ['text' => '✏️ Нет', 'data' => 'org_no'],
            ]]);

            return;
        }
        if ($res['status'] === 'unavailable') {
            // Реестр не ответил — не держим клиента: ИНН запомнили, название спросим.
            $chat->inn = $inn;
            $chat->save();
            $this->askCompany($chat, 'Реестр сейчас не отвечает. Напишите название организации — проверим позже.');

            return;
        }
        $this->say($chat, 'Не нашли такой ИНН в реестре. Проверьте и пришлите ещё раз, или нажмите «У меня нет ИНН».');
    }

    private function confirmOrganization(MessengerChat $chat): void
    {
        $org = Organization::find((int) $chat->stateGet('org_candidate', 0));
        if ($org === null) {
            $this->ask($chat, 'org');

            return;
        }
        $chat->company_name = (string) $org->name;
        $chat->stateForget('org_candidate');

        $status = $this->linkGuard->link($org, (string) $chat->email, [
            'source' => OrganizationLinkRequest::SOURCE_BOT,
            'self_declared' => true,
        ])['status'];
        $linked = in_array($status, ['linked', 'exists'], true);
        $chat->organization_id = $linked ? $org->id : null;
        $chat->save();

        $this->say($chat, $linked
            ? 'Цены — для '.e((string) $org->name).'.'
            : 'Привязку к '.e((string) $org->name).' подтвердит менеджер — до этого показываем розничные цены.');
        $this->continueFlow($chat);
    }

    private function askCompany(MessengerChat $chat, ?string $text = null): void
    {
        $skip = $chat->stateGet('flow') === 'submit'
            ? [[['text' => 'Пропустить', 'data' => 'skip']]]
            : [[['text' => 'Отмена', 'data' => 'profile']]];
        $this->askWith($chat, 'company', $text ?? 'Напишите название организации.', $skip);
    }

    private function onCompany(MessengerChat $chat, string $text): void
    {
        $name = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if (mb_strlen($name) < 2 || mb_strlen($name) > 300) {
            $this->say($chat, 'Напишите название организации или нажмите «Пропустить».');

            return;
        }
        $chat->company_name = $name;
        $chat->save();
        $this->continueFlow($chat);
    }

    /* ───────────────────────────── Цены ───────────────────────────── */

    private function askPrice(MessengerChat $chat): void
    {
        // Из режима черновика выходим: иначе артикулы для цены легли бы в заявку.
        $chat->stateForget('awaiting');
        $chat->save();
        $this->say($chat, 'Пришлите артикулы вида <b>M12345</b> — можно несколько в одном сообщении.');
    }

    /** @param  list<string>  $skus */
    private function showPrices(MessengerChat $chat, array $skus): void
    {
        foreach (array_slice($skus, 0, BotPriceService::MAX_PER_MESSAGE) as $sku) {
            $q = $this->prices->quote($chat, (string) $sku);
            $this->say($chat, BotPriceService::format($q), $q['found'] ? [[['text' => '➕ В заявку', 'data' => 'add:'.$sku]]] : []);
        }
    }

    /* ─────────────────────────── Черновик заявки ─────────────────────────── */

    private function startDraft(MessengerChat $chat): void
    {
        $this->setAwaiting($chat, 'draft');
        $draft = (array) $chat->stateGet('draft', []);
        $this->say($chat, (! $this->hasDraft($chat) ? '' : $this->draftSummary($chat)."\n\n")
            .'Опишите, что нужно, в свободной форме: список позиций, артикулы M… с количеством, марку лифта. '
            .'Можно приложить фото (шильдик, деталь, список) и файлы — Excel, PDF, Word. '
            .'Можно несколькими сообщениями. Когда всё — нажмите «Отправить заявку».', $this->draftButtons($chat));
    }

    /** В черновике есть строки или файлы. */
    private function hasDraft(MessengerChat $chat): bool
    {
        return (array) $chat->stateGet('draft', []) !== [] || (array) $chat->stateGet('draft_files', []) !== [];
    }

    /**
     * Фото и файлы клиента — в черновик заявки (сохраняем сразу: ссылки
     * мессенджеров временные). Подпись к ним — строки заявки. Альбом Telegram
     * приходит несколькими событиями — отвечаем на первое, остальные молча.
     */
    private function onFiles(MessengerChat $chat, BotUpdate $u): void
    {
        if (! $chat->isVerified()) {
            $this->say($chat, 'Фото и файлы можно прислать после подтверждения e-mail — пришлите их ещё раз после кода.');
            $this->askEmail($chat);

            return;
        }

        $awaiting = (string) $chat->stateGet('awaiting', '');
        $sameAlbum = $u->mediaGroupId !== null && $chat->stateGet('last_media_group') === $u->mediaGroupId;
        $chat->stateSet('last_media_group', $u->mediaGroupId);

        // Ответ менеджеру по заявке («Ответить») — файлы туда же.
        if ($awaiting === 'reply') {
            $request = $this->ownRequest($chat, (int) $chat->stateGet('reply_request_id', 0));
            if ($request !== null) {
                [$stored, $notes] = $this->downloadAll($chat, $u->files, 'bot-thread');
                $this->thread->fromClient($chat, $request, $u->text, $stored);
                $chat->stateSet('active_request_id', $request->id);
                $chat->save();
                if (! $sameAlbum || $notes !== []) {
                    $this->say($chat, implode("\n", $notes).($notes !== [] ? "\n" : '')
                        .'✅ Передали менеджеру по заявке <b>'.e((string) $request->internal_code).'</b>. Можно прислать ещё.');
                }

                return;
            }
        }

        // Идёт разговор с менеджером по заявке — фото и файлы ему же, как и текст (без «Куда отправить?»).
        if ($awaiting !== 'draft' && ($ongoing = $this->ongoingConversation($chat)) !== null) {
            $names = array_map(fn (array $f) => (string) ($f['name'] ?? 'фото'), $u->files);
            $ask = $this->maybeNewNeed($chat, $ongoing, $u->text, $names);
            [$stored, $notes] = $this->downloadAll($chat, $u->files, 'bot-thread');
            if ($ask) {
                if ($notes !== []) {
                    $this->say($chat, implode("\n", $notes));
                }
                $this->askNewOrSame($chat, $ongoing, $u->text, $stored, silent: $sameAlbum);

                return;
            }
            $this->thread->fromClient($chat, $ongoing, $u->text, $stored);
            $chat->stateSet('active_request_id', $ongoing->id);
            $chat->save();
            if (! $sameAlbum || $notes !== []) {
                $this->say($chat, implode("\n", $notes).($notes !== [] ? "\n" : '')
                    .'✅ Передали менеджеру по заявке <b>'.e((string) $ongoing->internal_code).'</b>. Ответ придёт сюда.');
            }

            return;
        }

        // Не в черновике, а заявки уже есть — спросим, куда: менеджеру или в новую.
        if ($awaiting !== 'draft' && BotThreadService::openRequests($chat)->isNotEmpty()) {
            [$stored, $notes] = $this->downloadAll($chat, $u->files, 'bot-thread');
            $chat->stateSet('pending_files', array_merge((array) $chat->stateGet('pending_files', []), $stored));
            if (trim($u->text) !== '') {
                $chat->stateSet('last_text', trim(((string) $chat->stateGet('last_text', ''))."\n".$u->text));
            }
            $chat->save();
            if (! $sameAlbum || $notes !== []) {
                if ($notes !== []) {
                    $this->say($chat, implode("\n", $notes));
                }
                $this->offerDraftFromText($chat, (string) $chat->stateGet('last_text', ''), keepText: true);
            }

            return;
        }

        $files = (array) $chat->stateGet('draft_files', []);
        $notes = [];
        foreach ($u->files as $f) {
            if (count($files) >= BotIntakeStore::MAX_FILES) {
                $notes[] = 'В заявку помещается до '.BotIntakeStore::MAX_FILES.' файлов — остальные не добавлены.';
                break;
            }
            if (($f['size'] ?? 0) > BotIntakeStore::MAX_FILE_BYTES) {
                $notes[] = 'Файл «'.e((string) ($f['name'] ?? 'без имени')).'» больше 20 МБ — пришлите его на почту.';

                continue;
            }
            $got = $this->messenger?->downloadFile($f);
            if ($got === null || strlen($got['bytes']) > BotIntakeStore::MAX_FILE_BYTES) {
                $notes[] = 'Не удалось получить файл «'.e((string) ($f['name'] ?? 'фото')).'» — попробуйте ещё раз.';

                continue;
            }
            $files[] = $this->store->storeDraftFile($chat, $got['bytes'], $got['name'], $got['mime']);
        }
        $chat->stateSet('draft_files', $files);
        $chat->save();

        if (trim($u->text) !== '') {
            $this->appendToDraft($chat, $u->text, silent: true);
        }
        $this->setAwaiting($chat, 'draft');
        if ($sameAlbum && $notes === []) {
            return;
        }
        $this->say($chat, implode("\n", $notes).($notes !== [] ? "\n\n" : '')
            .$this->draftSummary($chat)."\n\nМожно добавить ещё текст, фото или файлы.", $this->draftButtons($chat));
    }

    /**
     * Скачать и сохранить файлы клиента (ссылки мессенджеров временные).
     *
     * @param  list<array<string, mixed>>  $files
     * @return array{0: list<array{path: string, name: string, mime: ?string, size: int}>, 1: list<string>}
     */
    private function downloadAll(MessengerChat $chat, array $files, string $dir): array
    {
        $stored = [];
        $notes = [];
        foreach (array_slice($files, 0, BotIntakeStore::MAX_FILES) as $f) {
            if (($f['size'] ?? 0) > BotIntakeStore::MAX_FILE_BYTES) {
                $notes[] = 'Файл «'.e((string) ($f['name'] ?? 'без имени')).'» больше 20 МБ — пришлите его на почту.';

                continue;
            }
            $got = $this->messenger?->downloadFile($f);
            if ($got === null || strlen($got['bytes']) > BotIntakeStore::MAX_FILE_BYTES) {
                $notes[] = 'Не удалось получить файл «'.e((string) ($f['name'] ?? 'фото')).'» — попробуйте ещё раз.';

                continue;
            }
            $stored[] = $this->store->storeDraftFile($chat, $got['bytes'], $got['name'], $got['mime'], $dir);
        }

        return [$stored, $notes];
    }

    private function appendToDraft(MessengerChat $chat, string $text, bool $silent = false): void
    {
        $draft = (array) $chat->stateGet('draft', []);
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            // «M12345 2, M23456 1» в одной строке — две позиции.
            $parts = count(BotPriceService::skusIn($line)) > 1 ? (preg_split('/[,;]+/u', $line) ?: [$line]) : [$line];
            foreach ($parts as $part) {
                if (trim($part) !== '') {
                    $draft = $this->putLine($draft, BotRequestService::parseLine($part));
                }
            }
        }
        $chat->stateSet('draft', array_slice($draft, 0, self::DRAFT_MAX_LINES));
        $chat->save();
        if (! $silent) {
            $this->say($chat, $this->draftSummary($chat), $this->draftButtons($chat));
        }
    }

    private function addToDraft(MessengerChat $chat, string $sku): void
    {
        if (BotPriceService::skusIn($sku) === []) {
            return;
        }
        $draft = $this->putLine((array) $chat->stateGet('draft', []), ['sku' => $sku, 'qty' => 1.0, 'text' => $sku.' 1']);
        $chat->stateSet('draft', $draft);
        $this->setAwaiting($chat, 'draft');
        $this->say($chat, 'Добавили <b>'.e($sku).'</b> (1 шт.). Количество можно поправить: пришлите «'.e($sku).' 5».'
            ."\n\n".$this->draftSummary($chat), $this->draftButtons($chat));
    }

    /** Строка с артикулом, который уже есть в черновике, заменяет прежнюю (поправка количества). */
    private function putLine(array $draft, array $line): array
    {
        if ($line['sku'] !== null) {
            foreach ($draft as $i => $existing) {
                if (($existing['sku'] ?? null) === $line['sku']) {
                    $draft[$i] = $line;

                    return $draft;
                }
            }
        }
        $draft[] = $line;

        return $draft;
    }

    /**
     * Свободный текст: есть открытые заявки — предлагаем передать его
     * менеджеру (последней обсуждаемой первой), иначе — новую заявку.
     */
    private function offerDraftFromText(MessengerChat $chat, string $text, bool $keepText = false): void
    {
        if (! $keepText) {
            $chat->stateSet('last_text', mb_substr($text, 0, 4000));
            $chat->stateForget('pending_files');
        }
        $chat->save();

        $open = BotThreadService::openRequests($chat);
        $activeId = (int) $chat->stateGet('active_request_id', 0);
        $open = $open->sortByDesc(fn ($r) => (int) $r->id === $activeId ? PHP_INT_MAX : $r->id)->take(3);
        $buttons = $open->map(fn ($r) => [['text' => '💬 Менеджеру по '.$r->internal_code, 'data' => 'tomgr:'.$r->id]])->values()->all();
        // Названа деталь, а по всем открытым заявкам КП или счёт уже у клиента — это скорее новая заявка: она первой
        // (MZ2026-06574: двигатель ушёл репликой в заявку на фотозавесу, по которой уже был счёт).
        if ($open->isNotEmpty() && $open->every(fn ($r) => BotNewNeed::quoteIsOut($r)) && $this->namesPart($text)) {
            $this->say($chat, 'Похоже на новую заявку. Оформить её или передать менеджеру по прежней, где предложение уже отправлено?', [
                [['text' => '📝 Новая заявка', 'data' => 'draft_text']], ...$buttons, [['text' => 'Меню', 'data' => 'menu']],
            ]);

            return;
        }
        $buttons[] = [['text' => '📝 В новую заявку', 'data' => 'draft_text'], ['text' => 'Меню', 'data' => 'menu']];

        $this->say($chat, $open->isEmpty() ? 'Оформить заявку с этим текстом?' : 'Куда отправить?', $buttons);
    }

    /** Текст называет деталь; сбой проверки разговору не мешает. */
    private function namesPart(string $text): bool
    {
        try {
            return MessengerItemService::looksLikePart($text);
        } catch (\Throwable $e) {
            Log::warning('BotConversation: part check failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Менеджер писал клиенту по заявке за последние сутки — обычный ответ
     * клиента продолжает этот разговор, без вопроса «куда отправить».
     * Клиент вышел в «Меню» — разговор закончен, пока менеджер не напишет снова.
     */
    private function ongoingConversation(MessengerChat $chat): ?\App\Models\Request
    {
        $activeId = (int) $chat->stateGet('active_request_id', 0);
        if ($activeId === 0) {
            return null;
        }
        $since = now()->subDay();
        $menuAt = (int) $chat->stateGet('menu_at', 0);
        if ($menuAt > $since->getTimestamp()) {
            // В часовом поясе приложения: createFromTimestamp даёт UTC, а время в базе — московское.
            $since = now()->setTimestamp($menuAt);
        }
        // Менеджер писал по заявке — из карточки (manager) или в живом чате (live), — либо бот сам попросил
        // уточнение («Ответить можно здесь»): ответ клиента — туда же (чат 545, MZ2026-05660: вопрос в живом чате,
        // клиент прислал фото после «нужно уточнение», а бот спросил «Куда отправить?», и фото не дошло).
        $recent = MessengerMessage::query()
            ->where('messenger_chat_id', $chat->id)->where('request_id', $activeId)
            ->where('created_at', '>', $since)
            ->where(fn ($q) => $q->whereIn('kind', ['manager', 'live'])
                ->orWhere(fn ($n) => $n->where('kind', 'notify')->where('meta->status', \App\Enums\RequestStatus::AwaitingClientClarification->value)))
            ->exists();

        return $recent ? $this->ownRequest($chat, $activeId) : null;
    }

    /* ─────────── КП уже отправлено: к этой заявке или новая? ─────────── */

    /** @param  list<string>  $fileNames */
    private function maybeNewNeed(MessengerChat $chat, \App\Models\Request $request, string $text, array $fileNames = []): bool
    {
        // Вопрос уже задан, ответа ещё нет — следующее фото или текст туда же: «фото», потом «такую плату, 3 шт».
        if ((int) $chat->stateGet('need.request_id', 0) === (int) $request->id) {
            return true;
        }
        $same = (array) $chat->stateGet('same_request', []);
        if ((int) ($same['id'] ?? 0) === (int) $request->id
            && (int) ($same['at'] ?? 0) > now()->subMinutes(self::SAME_REQUEST_MINUTES)->getTimestamp()) {
            return false;
        }

        return BotNewNeed::shouldAsk($chat, $request, $text, $fileNames);
    }

    /** @param  list<array<string, mixed>>  $files  сохранённые файлы */
    private function askNewOrSame(MessengerChat $chat, \App\Models\Request $request, string $text, array $files = [], bool $silent = false): void
    {
        $need = (array) $chat->stateGet('need', []);
        $chat->stateSet('need', [
            'request_id' => (int) $request->id,
            'at' => time(),
            'text' => mb_substr(trim(((string) ($need['text'] ?? ''))."\n".trim($text)), 0, 4000),
            'files' => array_merge((array) ($need['files'] ?? []), array_values($files)),
        ]);
        $chat->save();
        if ($silent) {
            return;
        }
        $this->say($chat, 'По заявке <b>'.e((string) $request->internal_code).'</b> предложение уже отправлено. Это новая заявка или дополнение к ней?', [
            [['text' => '📝 Новая заявка', 'data' => 'neednew']],
            [['text' => '💬 К заявке '.$request->internal_code, 'data' => 'needsame']],
        ]);
    }

    /** «Новая заявка» — присланное ложится в черновик, клиент дополняет и отправляет. */
    private function needToNewRequest(MessengerChat $chat): void
    {
        $need = (array) $chat->stateGet('need', []);
        if ($need === []) {
            $this->startDraft($chat);

            return;
        }
        $chat->stateForget('need', 'same_request');
        $chat->stateSet('last_text', (string) ($need['text'] ?? ''));
        $chat->stateSet('pending_files', (array) ($need['files'] ?? []));
        $this->draftFromSavedText($chat);
    }

    /** «К этой заявке» — менеджеру, и дальше какое-то время не переспрашиваем. */
    private function needToSameRequest(MessengerChat $chat, bool $answered = true): bool
    {
        $need = (array) $chat->stateGet('need', []);
        $request = $this->ownRequest($chat, (int) ($need['request_id'] ?? 0));
        $chat->stateForget('need');
        $chat->save();
        $text = (string) ($need['text'] ?? '');
        $files = (array) ($need['files'] ?? []);
        if ($request === null || ($text === '' && $files === [])) {
            $answered && $this->menu($chat);

            return false;
        }
        if ($answered) {
            $chat->stateSet('same_request', ['id' => (int) $request->id, 'at' => time()]);
        } else {
            $text = trim($text."\n[Бот: клиент не ответил, новая это заявка или дополнение к этой]");
        }
        $this->passToManager($chat, $request, $text, $files, asItem: $answered);

        return true;
    }

    /** Вопрос «новая или к этой?» остался без ответа — сообщение не теряем, отдаём менеджеру заявки. */
    public function forwardUnanswered(): int
    {
        $n = 0;
        foreach (MessengerChat::query()->whereNotNull('state->need')->get() as $chat) {
            if ((int) $chat->stateGet('need.at', 0) > now()->subMinutes(self::NEED_WAIT_MINUTES)->getTimestamp()) {
                continue;
            }
            $this->messenger = $this->messengers->for($chat->channel);
            try {
                $n += $this->needToSameRequest($chat, answered: false) ? 1 : 0;
            } catch (\Throwable $e) {
                Log::error('BotConversation: unanswered need not forwarded', ['chat_id' => $chat->id, 'error' => $e->getMessage()]);
            }
        }

        return $n;
    }

    /* ─────────────────────── Переписка по заявке ─────────────────────── */

    /** Заявка этого клиента: из чата или с его подтверждённого e-mail (BotThreadService::clientRequests). */
    private function ownRequest(MessengerChat $chat, int $requestId): ?\App\Models\Request
    {
        return BotThreadService::clientRequests($chat)->where('id', $requestId)->first();
    }

    /* ─────────────────────────── Мои заявки ─────────────────────────── */

    /** Статусы, в которых клиенту предлагаем «Запросить счёт»: КП у него, счёта ещё нет. */
    private const INVOICE_ASK_STATUSES = [
        \App\Enums\RequestStatus::Quoted,
        \App\Enums\RequestStatus::PartiallyQuoted,
        \App\Enums\RequestStatus::UnderReview,
    ];

    /** Сколько открытых заявок показывать в «Моих заявках». */
    private const LIST_LIMIT = 10;

    /** Открытые заявки клиента — из бота и с его e-mail; каждая отдельным сообщением со своими кнопками. */
    private function listRequests(MessengerChat $chat): void
    {
        $chat->stateForget('awaiting', 'flow');
        $chat->save();
        $open = BotThreadService::clientRequests($chat)
            ->whereNull('closed_at')
            ->whereNotIn('status', [\App\Enums\RequestStatus::ClosedWon->value, \App\Enums\RequestStatus::ClosedLost->value])
            ->latest('id')
            ->limit(self::LIST_LIMIT)
            ->get(['id', 'internal_code', 'status', 'created_at']);
        if ($open->isEmpty()) {
            $this->say($chat, 'Открытых заявок нет.', self::MENU);

            return;
        }

        $this->say($chat, $open->count() < self::LIST_LIMIT ? 'Ваши открытые заявки:' : 'Ваши открытые заявки, последние '.self::LIST_LIMIT.':');
        foreach ($open as $r) {
            $status = $r->status instanceof \App\Enums\RequestStatus ? $r->status : \App\Enums\RequestStatus::tryFrom((string) $r->status);
            $row = [];
            if (BotRequestNotifier::latestDocument($r, invoice: false) !== null) {
                $row[] = ['text' => '📄 КП ещё раз', 'data' => 'kp:'.$r->id];
            }
            if (in_array($status, self::INVOICE_ASK_STATUSES, true)) {
                $row[] = ['text' => '🧾 Запросить счёт', 'data' => 'askinv:'.$r->id];
            } elseif (BotRequestNotifier::latestDocument($r, invoice: true) !== null) {
                $row[] = ['text' => '🧾 Счёт ещё раз', 'data' => 'inv:'.$r->id];
            }
            $buttons = array_values(array_filter([$row, [['text' => '💬 Написать менеджеру', 'data' => 'reply:'.$r->id]]]));
            $this->say($chat, '<b>'.e((string) $r->internal_code).'</b> от '.$r->created_at?->format('d.m.Y')
                .' — '.e((string) $status?->label()), $buttons);
        }
    }

    private function resendDocument(MessengerChat $chat, int $requestId, bool $invoice): void
    {
        $request = $this->ownRequest($chat, $requestId);
        $doc = $request !== null ? BotRequestNotifier::latestDocument($request, $invoice) : null;
        $what = $invoice ? 'Счёт' : 'КП';
        if ($doc === null) {
            $this->say($chat, $request === null ? 'Заявка не найдена.' : $what.' по этой заявке ещё не отправляли.', self::MENU);

            return;
        }
        $caption = $what.' по заявке <b>'.e((string) $request->internal_code).'</b>';
        $ok = $this->notifier->sendDocument($chat, $doc, $caption);
        MessengerMessage::create([
            'messenger_chat_id' => $chat->id,
            'request_id' => $request->id,
            'direction' => 'out',
            'kind' => 'bot',
            'text' => $caption,
            'meta' => array_filter(['files' => $ok ? [$doc['name']] : null, 'send_failed' => $ok ? null : true]),
        ]);
        if (! $ok) {
            $this->say($chat, 'Не получилось отправить файл. Попробуйте позже или напишите менеджеру.',
                [[['text' => '💬 Написать менеджеру', 'data' => 'reply:'.$request->id]]]);
        }
    }

    /**
     * Клиент просит счёт по КП: заявка — «Согласован / ждёт счёт», менеджеру — сообщение в переписку
     * с уведомлением. Реквизиты, если чего-то не хватает, менеджер спросит сам (заказчик, 11.11.2026).
     */
    private function askInvoice(MessengerChat $chat, int $requestId): void
    {
        $request = $this->ownRequest($chat, $requestId);
        $status = $request?->status instanceof \App\Enums\RequestStatus ? $request->status : \App\Enums\RequestStatus::tryFrom((string) $request?->status);
        if ($request === null || ! in_array($status, self::INVOICE_ASK_STATUSES, true)) {
            $this->say($chat, $status === \App\Enums\RequestStatus::AwaitingInvoice
                ? 'Счёт по этой заявке уже запрошен — менеджер пришлёт его.'
                : 'По этой заявке счёт сейчас запросить нельзя — напишите менеджеру.', self::MENU);

            return;
        }
        $doc = BotRequestNotifier::latestDocument($request, invoice: false);
        // Название файла КП без расширения: «КП №373130 от 10.11.2026» или «Предложение МЗ-373130 от …».
        $text = '🧾 Прошу выставить счёт'.($doc !== null ? ' по «'.preg_replace('/\.pdf$/iu', '', $doc['name']).'»' : '').'.';
        $this->thread->fromClient($chat, $request, $text);
        try {
            $this->states->transitionTo($request, \App\Enums\RequestStatus::AwaitingInvoice, null, [
                'event' => 'bot_invoice_request',
                'comment' => 'Клиент запросил счёт в '.$chat->channel->label(),
            ], systemTransition: true);
        } catch (\Throwable $e) {
            Log::warning('BotConversation: invoice request transition failed', ['request_id' => $request->id, 'error' => $e->getMessage()]);
        }
        $chat->stateSet('active_request_id', $request->id);
        $chat->save();
        $this->say($chat, '✅ Передали менеджеру: счёт по заявке <b>'.e((string) $request->internal_code).'</b> пришлём на '
            .e((string) ($request->client_email ?: $chat->email)).'.', self::MENU);
    }

    private function startReply(MessengerChat $chat, int $requestId): void
    {
        $request = $this->ownRequest($chat, $requestId);
        if ($request === null) {
            $this->menu($chat);

            return;
        }
        $chat->stateSet('reply_request_id', $request->id);
        $chat->stateSet('reply_at', time());
        $this->setAwaiting($chat, 'reply');
        $this->say($chat, 'Пишите по заявке <b>'.e((string) $request->internal_code).'</b> — всё, что пришлёте (текст, фото, файлы), передадим менеджеру.',
            [[['text' => 'Готово, в меню', 'data' => 'menu']]]);
    }

    /** Режим разговора по заявке: каждое сообщение — менеджеру, пока клиент не выйдет в меню. */
    private function onReply(MessengerChat $chat, string $text): void
    {
        $request = $this->ownRequest($chat, (int) $chat->stateGet('reply_request_id', 0));
        if ($request === null || trim($text) === '') {
            $this->menu($chat);

            return;
        }
        if (BotPriceService::onlySkus($text)) {
            $this->askSkuIntent($chat, $request, $text);

            return;
        }
        $this->passToManager($chat, $request, $text);
    }

    /**
     * Артикулы посреди разговора по заявке: дописать их в заявку или показать цену — решает клиент.
     * Текст ждёт ответа в last_text, как у «Куда отправить?» (кнопки tomgr и skuprice).
     */
    private function askSkuIntent(MessengerChat $chat, \App\Models\Request $request, string $text): void
    {
        $chat->stateSet('last_text', mb_substr($text, 0, 4000));
        $chat->stateForget('pending_files');
        $chat->save();
        // КП уже отправлено — артикулы скорее новая заявка: она первой.
        $new = BotNewNeed::quoteIsOut($request) ? [[['text' => '📝 Новая заявка', 'data' => 'draft_text']]] : [];
        $this->say($chat, $new !== []
            ? 'По заявке <b>'.e((string) $request->internal_code).'</b> предложение уже отправлено. Это новая заявка, дополнение к ней или узнать цену?'
            : 'Это к заявке <b>'.e((string) $request->internal_code).'</b> или узнать цену?', array_merge($new, [
                [['text' => '💬 Дописать в '.$request->internal_code, 'data' => 'tomgr:'.$request->id]],
                [['text' => '💰 Узнать цену', 'data' => 'skuprice']],
            ]));
    }

    /**
     * Артикулы из «Дописать в MZ…», которые уже есть в другой открытой заявке клиента: спросить — написать по той
     * (кнопка, если она его) или всё равно дописать сюда. Текст остаётся в last_text. False — таких нет.
     */
    private function askOtherRequest(MessengerChat $chat, \App\Models\Request $request, string $text): bool
    {
        $hits = \App\Services\Request\ClientOtherRequests::skusIn(BotPriceService::skusIn($text), \App\Services\Request\ClientOtherRequests::of($request));
        if ($hits === []) {
            return false;
        }
        $lines = [];
        $buttons = [];
        foreach ($hits as $sku => $other) {
            $lines[] = '<b>'.e($sku).'</b> — уже в заявке <b>'.e((string) $other->internal_code).'</b>';
            if (! isset($buttons[$other->id]) && $this->ownRequest($chat, $other->id) !== null) {
                $buttons[$other->id] = [['text' => '💬 Написать по '.$other->internal_code, 'data' => 'tomgr:'.$other->id]];
            }
        }
        $buttons = array_values($buttons);
        $buttons[] = [['text' => '➕ Всё равно дописать в '.$request->internal_code, 'data' => 'tomgrf:'.$request->id]];
        $this->say($chat, implode("\n", $lines)."\n\nНаписать по той заявке или всё равно дописать в <b>".e((string) $request->internal_code).'</b>?', $buttons);

        return true;
    }

    private function priceFromSavedText(MessengerChat $chat): void
    {
        $skus = BotPriceService::skusIn((string) $chat->stateGet('last_text', ''));
        $chat->stateForget('last_text', 'pending_files');
        $chat->save();
        $skus !== [] ? $this->showPrices($chat, $skus) : $this->menu($chat);
    }

    private function savedTextToManager(MessengerChat $chat, int $requestId, bool $force = false): void
    {
        $request = $this->ownRequest($chat, $requestId);
        $text = (string) $chat->stateGet('last_text', '');
        // Артикул уже ведётся в другой открытой заявке клиента — спросить, а не дописывать дубль (MZ2026-04290:
        // вкладыш из MZ2026-04674 другого менеджера оказался и здесь, после оплаты — заявка-остаток).
        if (! $force && $request !== null && BotPriceService::onlySkus($text) && $this->askOtherRequest($chat, $request, $text)) {
            return;
        }
        $files = (array) $chat->stateGet('pending_files', []);
        $chat->stateForget('last_text', 'pending_files');
        $chat->save();
        if ($request === null || (trim($text) === '' && $files === [])) {
            $this->menu($chat);

            return;
        }
        // «Дописать в MZ…» на сообщение из одних артикулов — это позиции заявки, а не только реплика менеджеру.
        $added = [];
        if (BotPriceService::onlySkus($text)) {
            try {
                $added = $this->requests->addSkusToRequest($request, $text);
            } catch (\Throwable $e) {
                // Сообщение менеджеру важнее — сбой добавления позиций его не останавливает.
                Log::warning('BotConversation: adding skus to request failed', ['request_id' => $request->id, 'error' => $e->getMessage()]);
            }
        }
        $this->passToManager($chat, $request, $text, $files, asItem: ! BotPriceService::onlySkus($text));
        if ($added !== []) {
            $this->say($chat, 'Добавили в заявку <b>'.e((string) $request->internal_code).'</b>: '.e(implode(', ', $added)).'.');
        }
    }

    private function passToManager(MessengerChat $chat, \App\Models\Request $request, string $text, array $files = [], bool $asItem = false): void
    {
        $message = $this->thread->fromClient($chat, $request, $text, $files);
        // Клиент сам выбрал эту заявку и назвал деталь — это её позиция, а не только реплика.
        if ($asItem && $message !== null && $this->namesPart($text)) {
            \App\Jobs\Bot\AddMessengerItemsJob::dispatch((int) $request->id, [(int) $message->id]);
        }
        $chat->stateSet('active_request_id', $request->id);
        $chat->save();
        $this->say($chat, '✅ Передали менеджеру по заявке <b>'.e((string) $request->internal_code).'</b>. Ответ придёт сюда.');
    }

    private function draftFromSavedText(MessengerChat $chat): void
    {
        $text = (string) $chat->stateGet('last_text', '');
        // Фото и файлы, присланные «в никуда», — в черновик новой заявки.
        $pending = (array) $chat->stateGet('pending_files', []);
        if ($pending !== []) {
            $chat->stateSet('draft_files', array_merge((array) $chat->stateGet('draft_files', []), $pending));
        }
        $chat->stateForget('last_text', 'pending_files');
        $this->setAwaiting($chat, 'draft');
        if ($text !== '') {
            $this->appendToDraft($chat, $text);
        } elseif ($pending !== []) {
            $this->say($chat, $this->draftSummary($chat)."\n\nМожно добавить ещё текст, фото или файлы.", $this->draftButtons($chat));
        } else {
            $this->startDraft($chat);
        }
    }

    private function clearDraft(MessengerChat $chat): void
    {
        $this->store->discard((array) $chat->stateGet('draft_files', []));
        $chat->stateForget('draft', 'draft_files');
        $this->setAwaiting($chat, 'draft');
        $this->say($chat, 'Черновик очищен. Пришлите позиции заново.');
    }

    /** «Отправить заявку»: перед первой заявкой — анкета (всё можно пропустить). */
    private function send(MessengerChat $chat): void
    {
        if (! $this->hasDraft($chat)) {
            $this->startDraft($chat);

            return;
        }
        if (! $chat->stateGet('profile_asked')) {
            $chat->stateSet('flow', 'submit');
            $chat->stateSet('profile_asked', true);
            $chat->save();
            if ($this->askNextQuestion($chat)) {
                return;
            }
        }
        $this->submit($chat);
    }

    private function submit(MessengerChat $chat): void
    {
        $chat->stateForget('flow', 'awaiting');
        $chat->save();
        if (! $this->hasDraft($chat)) {
            $this->menu($chat);

            return;
        }
        $request = $this->requests->submit($chat);
        $chat->stateForget('draft', 'draft_files', 'last_media_group');
        // Дальше разговор о новой заявке: «Куда отправить?» предложит её первой, а не прежнюю с КП.
        if ($request->id) {
            $chat->stateSet('active_request_id', (int) $request->id);
        }
        $chat->save();
        $this->say($chat, '✅ Заявка <b>'.e((string) $request->internal_code).'</b> принята. '
            .'Менеджер подготовит предложение и пришлёт его на '.e((string) $chat->email).'.', self::MENU);
    }

    private function draftSummary(MessengerChat $chat): string
    {
        $draft = (array) $chat->stateGet('draft', []);
        $files = (array) $chat->stateGet('draft_files', []);
        if ($draft === [] && $files === []) {
            return 'Черновик заявки пуст.';
        }
        $lines = array_map(fn ($l, $i) => ($i + 1).'. '.e(($l['sku'] ?? null) !== null
            ? $l['sku'].' — '.rtrim(rtrim(number_format((float) $l['qty'], 2, ',', ' '), '0'), ',').' шт.'
            : mb_strimwidth((string) $l['text'], 0, 120, '…')), $draft, array_keys($draft));

        return "<b>Черновик заявки:</b>\n".implode("\n", array_slice($lines, 0, 30))
            .(count($lines) > 30 ? "\n… и ещё ".(count($lines) - 30) : '')
            .($files !== [] ? ($lines !== [] ? "\n" : '').'📎 Файлов: '.count($files).' — '
                .e(implode(', ', array_map(fn ($f) => mb_strimwidth((string) $f['name'], 0, 40, '…'), array_slice($files, 0, 5))))
                .(count($files) > 5 ? ' …' : '') : '');
    }

    private function draftButtons(MessengerChat $chat): array
    {
        return ! $this->hasDraft($chat)
            ? [[['text' => 'Меню', 'data' => 'menu']]]
            : [[['text' => '✅ Отправить заявку', 'data' => 'send']], [['text' => '🗑 Очистить', 'data' => 'clear'], ['text' => 'Меню', 'data' => 'menu']]];
    }

    /* ─────────────────────────── Мои данные ─────────────────────────── */

    private function profile(MessengerChat $chat): void
    {
        $chat->stateForget('awaiting', 'flow');
        $chat->save();
        $org = $chat->organization?->name ?: $chat->company_name;
        $dash = '—';
        $this->say($chat, "<b>Ваши данные</b>\n"
            .'E-mail: '.e((string) $chat->email)."\n"
            .'Имя: '.e((string) ($chat->contact_name ?: $dash))."\n"
            .'Телефон: '.e((string) ($chat->phone ?: $dash))."\n"
            .'Организация: '.e((string) ($org ?: $dash)).($chat->inn ? ', ИНН '.e((string) $chat->inn) : '')
            .($chat->organization_id === null && $org ? "\n<i>Цены пока розничные — привязку к организации подтверждает менеджер.</i>" : ''),
            [
                [['text' => '✏️ Имя', 'data' => 'edit:name'], ['text' => '✏️ Телефон', 'data' => 'edit:phone'], ['text' => '✏️ Организация', 'data' => 'edit:org']],
                [['text' => '✉️ Сменить e-mail', 'data' => 'edit:email'], ['text' => 'Меню', 'data' => 'menu']],
            ]);
    }

    private function editField(MessengerChat $chat, string $field): void
    {
        $chat->stateSet('flow', 'profile');
        $chat->save();
        $field === 'email' ? $this->askEmail($chat) : $this->ask($chat, in_array($field, self::QUESTIONS, true) ? $field : 'name');
    }

    /* ───────────────────────────── Прочее ───────────────────────────── */

    /** Написали про календарь текстом: запись на календарь — отдельный сценарий, не заявка на запчасти. */
    private function askCalendarOrRequest(MessengerChat $chat, string $text): void
    {
        $chat->stateSet('cal_text', mb_substr($text, 0, 2000));
        $chat->save();
        $campaign = app(\App\Services\CalendarGift\CalendarGiftFlow::class)->campaign();
        $this->say($chat, 'Похоже, вы про <b>фирменный календарь MyZip '.e($campaign).'</b> 🎁'."\n\n"
            .'Календарь — это не заявка на запчасти, а отдельная запись: подписка на наш канал, контакты получателя и способ '
            .'получения.',
            [[['text' => '🎁 Записаться на календарь', 'data' => 'cal_start']], [['text' => '📦 Нет, это заявка на запчасти', 'data' => 'notcal']]]);
    }

    private function notCalendar(MessengerChat $chat): void
    {
        $text = (string) $chat->stateGet('cal_text', '');
        $chat->stateForget('cal_text');
        $chat->stateSet('cal_declined_at', time());
        $chat->save();
        if (! $chat->isVerified()) {
            $this->say($chat, 'Хорошо. Заявки принимаем после подтверждения e-mail — пришлите текст заявки ещё раз после кода.');
            $this->askEmail($chat);

            return;
        }
        // Спросили из черновика заявки — текст в черновик, как и было бы без вопроса.
        if ($text !== '' && $chat->stateGet('awaiting') === 'draft') {
            $this->appendToDraft($chat, $text);

            return;
        }
        $text !== '' ? $this->offerDraftFromText($chat, $text) : $this->menu($chat);
    }

    private function menu(MessengerChat $chat): void
    {
        $chat->stateForget('awaiting', 'flow');
        // Вышел в меню — разговор по заявке закончен: обычный текст уже не уходит менеджеру (ongoingConversation).
        $chat->stateSet('menu_at', time());
        $chat->save();
        $this->say($chat, 'Пришлите артикул M… — покажу цену и наличие. Или оформите заявку.', self::MENU);
    }

    private function setAwaiting(MessengerChat $chat, string $step): void
    {
        $chat->stateSet('awaiting', $step);
        $chat->save();
    }

    private function overLimit(MessengerChat $chat): bool
    {
        $base = MessengerMessage::query()->where('messenger_chat_id', $chat->id)->where('direction', 'in');
        $tenMin = (clone $base)->where('created_at', '>=', now()->subMinutes(10))->count();
        $day = (clone $base)->where('created_at', '>=', now()->subDay())->count();
        if ($tenMin <= self::LIMIT_PER_10_MIN && $day <= self::LIMIT_PER_DAY) {
            return false;
        }
        // Предупреждаем один раз на порог, дальше молчим.
        if ($tenMin === self::LIMIT_PER_10_MIN + 1 || $day === self::LIMIT_PER_DAY + 1) {
            $this->say($chat, 'Слишком много сообщений подряд. Попробуйте немного позже.');
        }

        return true;
    }

    /** @param  list<list<array<string, mixed>>>  $buttons */
    private function say(MessengerChat $chat, string $html, array $buttons = []): void
    {
        $ok = $this->messenger?->sendText((string) $chat->chat_id, $html, $buttons) ?? false;
        MessengerMessage::create([
            'messenger_chat_id' => $chat->id,
            'direction' => 'out',
            'kind' => 'bot',
            'text' => $html,
            'meta' => $ok ? null : ['send_failed' => true],
        ]);
    }

    /** Отправка в этот чат для сценариев вне сервиса (CalendarGiftFlow): fn (string $html, array $buttons = []). */
    private function sayTo(MessengerChat $chat): \Closure
    {
        return fn (string $html, array $buttons = []) => $this->say($chat, $html, $buttons);
    }
}
