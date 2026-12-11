<?php

namespace App\Services\Supplier;

use App\Enums\EmailCategory;
use App\Enums\MailDirection;
use App\Jobs\Suppliers\ParseSupplierReplyJob;
use App\Models\EmailMessage;
use App\Models\Request as RequestModel;
use App\Models\SupplierInquiry;
use App\Models\User;
use App\Services\Mail\InternalSenderDetector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Модуль поставщиков (фундамент): пометка пойманного треда как нашего запроса
 * расценки поставщику + матчинг последующих ответов в этом треде.
 *
 * Тред-центрично и КОНСЕРВАТИВНО: ответ матчится к запросу поставщику ТОЛЬКО
 * по цепочке треда (In-Reply-To / References ↔ thread_root_id или message_id
 * уже прикреплённых писем). Никакого авто-подавления по контакту — срабатывает
 * лишь на явно помеченных тредах (по решению заказчика). См.
 * [[clients-section]] (тот же контрагент бывает и клиентом, и поставщиком).
 */
class SupplierInquiryService
{
    public function __construct(
        private readonly SupplierRegistry $registry,
        private readonly InternalSenderDetector $internal = new InternalSenderDetector,
    ) {}

    /** Наш домен (services.mail.internal_domains) — сотрудник не может быть поставщиком. */
    private function isInternalDomain(string $domain): bool
    {
        $domain = mb_strtolower(trim($domain));
        foreach ((array) config('services.mail.internal_domains', []) as $d) {
            if ($domain !== '' && $domain === mb_strtolower(trim((string) $d))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Зарегистрировать запрос поставщику из НАШЕГО ИСХОДЯЩЕГО письма (send-time).
     * Триггерится из MailRouter, когда получатель в реестре поставщиков И LLM
     * подтвердил RFQ. thread_root_id = message_id исходящего — ответ поставщика
     * (In-Reply-To на него) поймает matchInbound. Идемпотентно по thread_root_id.
     * Заодно регистрирует поставщика в реестре (bootstrap). null — нет финального
     * Message-ID (рано) или нет получателя.
     */
    public function createFromOutbound(EmailMessage $sent, ?int $requestId, ?User $by): ?SupplierInquiry
    {
        $rootId = (string) $sent->message_id;
        if ($rootId === '' || str_starts_with($rootId, 'draft.')) {
            return null;
        }

        $recipients = (array) ($sent->to_recipients ?? []);
        $first = is_array($recipients[0] ?? null) ? $recipients[0] : [];
        $supplierEmail = mb_strtolower(trim((string) ($first['email'] ?? '')));
        $supplierName = isset($first['name']) ? (string) $first['name'] : null;
        if ($supplierEmail === '') {
            return null;
        }
        // Прямой запрос менеджера из почты: заявку не знаем, но в теме часто
        // номер нашего КП или 1С («000368747») — по нему и привязываем.
        $requestId ??= $this->requestIdByCodes(self::subjectCodes((string) $sent->subject));

        return DB::transaction(function () use ($sent, $requestId, $by, $rootId, $supplierEmail, $supplierName) {
            $inquiry = SupplierInquiry::query()->where('thread_root_id', $rootId)->first();
            if ($inquiry === null) {
                // Дедуп на исходящем пути: письмо могло уйти НОВЫМ тредом
                // (менеджер ответил поставщику из личной почты → свой message_id,
                // ссылка не на наш RFQ). Не плодим второй инквайри, если по коду
                // темы уже есть открытый ТОМУ ЖЕ поставщику по ТОЙ ЖЕ заявке.
                // Гарды sameParty + совпадение заявки защищают от слияния разных
                // поставщиков, делящих общий M-код (кейс M-2026-11035 / #2645).
                $byCode = $this->matchByCodeInSubject((string) $sent->subject, $supplierEmail);
                if ($byCode !== null
                    && ($requestId === null || $byCode->related_request_id === null
                        || (int) $byCode->related_request_id === (int) $requestId)
                    && $this->sameParty((string) $byCode->supplier_email, $supplierEmail)) {
                    $inquiry = $byCode;
                }
            }
            if ($inquiry === null) {
                $inquiry = SupplierInquiry::create([
                    'supplier_email' => $supplierEmail,
                    'supplier_name' => $supplierName !== null && $supplierName !== '' ? $supplierName : null,
                    'subject' => $sent->subject,
                    'thread_root_id' => $rootId,
                    'related_request_id' => $requestId,
                    'status' => 'open',
                    'created_by_user_id' => $by?->id,
                    // Токен RFQ из темы ([RFQ-<token>]) — для детерминированного
                    // матча ответа поставщика (SupplierDispatchService его ставит).
                    'rfq_token' => $this->extractRfqToken($sent->subject),
                ]);
            }
            $this->attachMessage($inquiry, $sent);
            $this->registry->registerEmail($supplierEmail, $supplierName, $by, 'outbound_rfq', $sent->subject);

            return $inquiry;
        });
    }

    /** Тот же контрагент: точный e-mail или общий домен. */
    private function sameParty(string $a, string $b): bool
    {
        $a = mb_strtolower(trim($a));
        $b = mb_strtolower(trim($b));
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b) {
            return true;
        }
        $da = (string) substr((string) strrchr($a, '@'), 1);
        $db = (string) substr((string) strrchr($b, '@'), 1);

        return $da !== '' && $da === $db;
    }

    /**
     * Отменить «Не заявка — переписка с поставщиком», когда заявку реанимировали (MZ2026-05027, 11.12.2026: клиента
     * ChastiStock.by закрыли как поставщика, заявку вернули в работу — а письмо клиента осталось в поставщиках, и
     * карточка открывалась без начала). Письма заявки — обратно в клиентскую переписку с прежней категорией, запрос
     * поставщику без позиций и без писем закрывается, кандидат в поставщики от этой пометки отклоняется.
     *
     * @return int сколько писем вернули
     */
    public function unmarkFromRequest(RequestModel $request, ?User $by): int
    {
        return DB::transaction(function () use ($request, $by) {
            $restored = 0;
            $inquiries = [];
            foreach (EmailMessage::withHistory()->where('related_request_id', $request->id)->whereNotNull('supplier_inquiry_id')->get() as $m) {
                $mark = $m->detected_artifacts['supplier_mark'] ?? null;
                $marked = is_array($mark) && (int) ($mark['request_id'] ?? 0) === $request->id;
                // Помеченные до 11.12.2026 — без supplier_mark: запрос без заявки и без позиций, причина — эта пометка.
                $inquiry = SupplierInquiry::find($m->supplier_inquiry_id);
                $legacy = ! $marked && $inquiry !== null && $inquiry->related_request_id === null && ! $inquiry->items()->exists()
                    && str_starts_with((string) $m->category_reasoning, 'Переписка с поставщиком (запрос #'.$inquiry->id.')');
                if (! $marked && ! $legacy) {
                    continue;
                }
                $inquiries[(int) $m->supplier_inquiry_id] = true;
                $artifacts = (array) ($m->detected_artifacts ?? []);
                unset($artifacts['supplier_mark']);
                $m->forceFill([
                    'supplier_inquiry_id' => null,
                    'category' => $marked ? ($mark['category'] ?? null) : $this->categoryBeforeMark($m, $request),
                    'category_reasoning' => 'Возвращено в заявку '.$request->internal_code.' из переписки с поставщиком: заявку реанимировали',
                    'detected_artifacts' => $artifacts !== [] ? $artifacts : null,
                ])->save();
                $restored++;
            }
            foreach (array_keys($inquiries) as $id) {
                $inquiry = SupplierInquiry::find($id);
                if ($inquiry && $inquiry->status !== 'closed' && $inquiry->related_request_id === null && ! $inquiry->items()->exists()
                    && ! EmailMessage::withHistory()->where('supplier_inquiry_id', $id)->exists()) {
                    $inquiry->forceFill(['status' => 'closed', 'notes' => trim(($inquiry->notes ? $inquiry->notes."\n" : '').'Заявку '.$request->internal_code.' реанимировали — это не переписка с поставщиком.')])->save();
                }
            }
            $email = mb_strtolower(trim((string) ($request->emailMessage?->from_email ?: $request->client_email)));
            if ($restored > 0 && $email !== '') {
                \App\Models\SupplierContactCandidate::query()->where('email', $email)->where('source', 'marked_thread')
                    ->where('status', \App\Models\SupplierContactCandidate::PENDING)
                    ->update(['status' => \App\Models\SupplierContactCandidate::REJECTED, 'decided_by_user_id' => $by?->id, 'decided_at' => now()]);
            }

            return $restored;
        });
    }

    /** Категория письма до пометки (для помеченных без supplier_mark): решение маршрутизатора, иначе «заявка клиента» у письма-основания. */
    private function categoryBeforeMark(EmailMessage $m, RequestModel $request): ?string
    {
        $origin = (int) ($m->detected_artifacts['cross_mailbox_copy_of'] ?? $m->id);
        $decided = DB::table('mail_decisions')->whereIn('email_message_id', [$m->id, $origin])->whereNotNull('category')
            ->orderByDesc('id')->value('category');
        if ($decided !== null) {
            return (string) $decided;
        }

        return in_array($request->email_message_id, [$m->id, $origin], true) ? EmailCategory::ClientRequest->value : null;
    }

    /**
     * Пометить тред заявки как наш запрос поставщику: создать/найти
     * SupplierInquiry по корню треда + прицепить все письма заявки как
     * переписку с поставщиком (category=supplier_reply, supplier_inquiry_id).
     * related_request_id НЕ ставим — заявка является фантомом и закрывается;
     * реальную клиентскую заявку (если есть) оператор свяжет вручную.
     */
    public function markFromRequest(RequestModel $request, ?User $by): SupplierInquiry
    {
        $origin = $request->emailMessage;
        $supplierEmail = mb_strtolower(trim((string) ($origin?->from_email ?: $request->client_email)));
        $supplierName = $origin?->from_name ?: $request->client_name;
        $subject = $origin?->subject ?: $request->subject;
        $threadRoot = $this->threadRoot($origin);

        return DB::transaction(function () use ($request, $by, $origin, $supplierEmail, $supplierName, $subject, $threadRoot) {
            $inquiry = null;
            if ($threadRoot !== null) {
                $inquiry = SupplierInquiry::where('thread_root_id', $threadRoot)->first();
            }
            if ($inquiry === null && $origin !== null) {
                $inquiry = $this->matchInbound($origin);
            }
            if ($inquiry === null) {
                $inquiry = SupplierInquiry::create([
                    'supplier_email' => $supplierEmail,
                    'supplier_name' => $supplierName !== '' ? $supplierName : null,
                    'subject' => $subject !== '' ? $subject : null,
                    'thread_root_id' => $threadRoot ?: ($origin?->message_id),
                    'status' => 'open',
                    'created_by_user_id' => $by?->id,
                ]);
            }

            // Прицепить все письма этой заявки + само originating-письмо. Прежняя категория — в пометке
            // supplier_mark: реанимация заявки вернёт письма как было (unmarkFromRequest).
            EmailMessage::query()
                ->where('related_request_id', $request->id)
                ->get()
                ->each(fn (EmailMessage $m) => $this->attachMessage($inquiry, $m, $request->id));
            if ($origin !== null) {
                $this->attachMessage($inquiry, $origin->fresh() ?? $origin, $request->id);
            }

            // Bootstrap реестра: помеченный вручную поставщик попадает в список,
            // чтобы его будущие исходящие RFQ ловились send-time автоматически.
            if ($supplierEmail !== '') {
                $this->registry->registerEmail($supplierEmail, $supplierName, $by, 'marked_thread');
            }

            return $inquiry;
        });
    }

    /**
     * Принять входящее письмо от поставщика как переписку (для supplier-kind
     * стоп-листа: весь ящик — поставщик). Сначала тред-матч (matchInbound),
     * иначе общий inquiry по supplier_email (создаём, если нет). Делает письмо
     * ЧИТАЕМЫМ в /dashboard/suppliers, не создавая клиентской заявки.
     *
     * null — отправитель НАШ сотрудник (домен/ящик/пользователь): внутренняя
     * переписка в ящике снабжения не делает коллегу «поставщиком». Кейс
     *
     * 2026-09-07: 16 inquiry с supplier_email=*@myzip.ru (Боев, Роденков,
     * Курзаев…), 326 внутренних писем помечены «поставщик», а домен-фолбэк
     * тянул к ним любую внутреннюю переписку во всех ящиках.
     */
    public function ingestSupplierMessage(EmailMessage $message): ?SupplierInquiry
    {
        if ($this->internal->detect($message) !== null) {
            if ($message->direction === MailDirection::Inbound
                && in_array($message->category, [null, EmailCategory::SupplierReply->value], true)) {
                $message->forceFill([
                    'category' => EmailCategory::Irrelevant->value,
                    'category_reasoning' => 'Внутренняя переписка сотрудника — не поставщик.',
                    'categorized_at' => $message->categorized_at ?? now(),
                ])->save();
            }

            return null;
        }

        // 1) строгий тред-матч; 2) по номеру заявки/док-номеру из ТЕМЫ (поставщик
        //    часто рвёт In-Reply-To, но сохраняет тему с нашим кодом) — иначе
        //    ответ по одной позиции валился в «последний инквайри по e-mail» и
        //    портил другой запрос (кейс es-escalatorpart: цена на M-2026-11154
        //    села в инквайри по M-2026-11295). 3) фолбэк по e-mail.
        // 0) ДЕТЕРМИНИРОВАННО по токену RFQ в теме ([RFQ-<token>]) — самый
        //    надёжный: токен уникален на инквайри, поставщик сохраняет тему.
        $inquiry = $this->matchInboundByRfqToken($message)
            ?? $this->matchInbound($message)
            ?? $this->matchInboundByAnyCode($message);
        if ($inquiry === null) {
            $email = mb_strtolower(trim((string) $message->from_email));
            // Фолбэк «последний тред этого поставщика» опасен, когда в теме есть
            // НАШ токен RFQ, но он не разрешился: значит письмо относится к
            // конкретному запросу — просто не к запросу этого отправителя
            // (пересылка чужого письма). Кейс inquiry 5340: пересылку от
            // UniSystem прицепило к её же свежему треду, и оффер 170 EUR повис
            // на чужой позиции.
            $foreign = $this->inquiryByForeignRfqToken($message);
            $requestId = $foreign?->related_request_id;
            if ($requestId !== null) {
                // Заявка из чужого токена известна: если этого поставщика по ней
                // уже спрашивали — письмо принадлежит тому треду (кейс 5116:
                // UniSystem ответила по M-2026-15843 темой от Paul Schaab).
                $inquiry = SupplierInquiry::query()
                    ->whereRaw('lower(supplier_email) = ?', [$email])
                    ->where('related_request_id', $requestId)
                    ->orderByDesc('id')
                    ->first();
            } elseif ($foreign === null && $this->extractRfqToken($message->subject) === null) {
                // Ответ пришёл в ЛИЧНЫЙ ящик — годится только ветка, наш запрос в
                // которой ушёл из этого же ящика. M-2026-17074 (29.09): ответ EVE
                // на заказ Марины Петровой (снабжение, «Order EVE 28.09.2026») лёг
                // в свежий RFQ Васюхно. Общий ящик (info@) — без условия: туда
                // отвечают на запросы из любых ящиков.
                $personalMailboxId = $message->mailbox?->type === \App\Enums\MailboxType::Personal
                    ? (int) $message->mailbox_id
                    : null;
                $latest = SupplierInquiry::query()
                    ->whereRaw('lower(supplier_email) = ?', [$email])
                    ->when($personalMailboxId !== null, fn ($q) => $q->whereExists(fn ($e) => $e->selectRaw('1')
                        ->from('email_messages as em')
                        ->whereColumn('em.supplier_inquiry_id', 'supplier_inquiries.id')
                        ->where('em.direction', MailDirection::Outbound->value)
                        ->where('em.mailbox_id', $personalMailboxId)))
                    ->orderByDesc('id')
                    ->first();
                // В теме номер, которого в последней ветке нет, — письмо про
                // другой запрос (M-2026-17545, 29.09: «Re: 000367712» — ответ
                // OSS на прямой запрос Румянцева по КП 367712 — лёг в ветку
                // Курзаева). Тогда новая ветка, а заявку ищем по номеру.
                // Номер детали в теме (714280102) ни на что не указывает — такой
                // ответ по-прежнему идёт в последнюю ветку.
                $codes = self::subjectCodes((string) $message->subject);
                if ($latest !== null && $codes !== [] && ! self::subjectHasAnyCode((string) $latest->subject, $codes)) {
                    $byCode = $this->requestIdByCodes($codes);
                    if ($byCode !== null && $byCode !== (int) $latest->related_request_id) {
                        $latest = null;
                        $requestId = $byCode;
                    }
                }
                if ($latest !== null && self::isPriceRequest($latest) && ! self::looksLikeReplyTo($latest, $message)) {
                    $latest = null;
                }
                // Не ответ на запрос — продолжение своей переписки (заказ, PI, отгрузка):
                // ветка с той же темой, если она уже есть, а не новая на каждое письмо.
                $inquiry = $latest ?? ($requestId === null ? $this->threadBySubject($email, $message) : null);
            }
            if ($inquiry === null) {
                $inquiry = SupplierInquiry::create([
                    'supplier_email' => $email,
                    'supplier_name' => $message->from_name ?: null,
                    'subject' => $message->subject ?: 'Переписка с поставщиком',
                    'thread_root_id' => $message->message_id ?: null,
                    'related_request_id' => $requestId,
                    'status' => 'open',
                ]);
            }
        }
        $this->attachMessage($inquiry, $message);

        return $inquiry;
    }

    /**
     * Копия письма поставщика в ящике rfq@, уже привязанная к заявке по номеру
     * в теме: прицепить к запросу ЭТОМУ поставщику по ЭТОЙ заявке (точный адрес
     * или общий корпоративный домен). Тогда письмо видно в запросе, а цены из
     * него разбирает парсер. Кейс M-2026-18774: ответ Paul Schaab лёг на rfq@,
     * а запрос #6988 ему по этой заявке уже был.
     *
     * Своё письмо поставщику (копия на rfq@ от сотрудника) не цепляем: его
     * исходящую копию из личного ящика привяжет createFromOutbound, вторая
     * копия в запросе — дубль, а парсер принял бы наше письмо за ответ.
     *
     * Запроса нет — null: письмо остаётся в заявке и видно во вкладке
     * «Поставщики» в ленте переписки.
     */
    public function linkRfqCopy(EmailMessage $message, int $requestId): ?SupplierInquiry
    {
        if ($message->direction !== MailDirection::Inbound || $this->internal->detect($message) !== null) {
            return null;
        }
        $from = mb_strtolower(trim((string) $message->from_email));
        if ($from === '') {
            return null;
        }

        $inquiry = SupplierInquiry::query()
            ->where('related_request_id', $requestId)
            ->orderByRaw("case when status = 'open' then 0 else 1 end")
            ->orderByDesc('id')
            ->get()
            ->first(fn (SupplierInquiry $i) => $this->sameSupplier((string) $i->supplier_email, $from));
        if ($inquiry === null) {
            return null;
        }

        $this->attachMessage($inquiry, $message);

        return $inquiry;
    }

    /** Тот же поставщик: точный адрес или общий домен, кроме бесплатных почт и наших. */
    private function sameSupplier(string $a, string $b): bool
    {
        if (! $this->sameParty($a, $b)) {
            return false;
        }
        if (mb_strtolower(trim($a)) === mb_strtolower(trim($b))) {
            return true;
        }
        $domain = mb_strtolower((string) substr((string) strrchr($b, '@'), 1));

        return ! in_array($domain, self::FREE_MAIL_DOMAINS, true) && ! $this->isInternalDomain($domain);
    }

    /**
     * Найти запрос поставщику, к которому относится входящее письмо, СТРОГО по
     * цепочке треда. null — не относится ни к одному помеченному треду.
     */
    public function matchInbound(EmailMessage $message): ?SupplierInquiry
    {
        if ($message->direction !== MailDirection::Inbound) {
            return null;
        }

        $refs = $this->threadRefs($message);
        if ($refs === []) {
            return null;
        }

        // 1) Корень треда совпал с помеченным запросом поставщику.
        $byRoot = SupplierInquiry::query()->whereIn('thread_root_id', $refs)->get();
        if ($byRoot->isNotEmpty()) {
            return $this->pickForSender($byRoot, $message, fn (SupplierInquiry $i) => (string) $i->thread_root_id);
        }

        // 2) Письмо ссылается на сообщение, уже прикреплённое к запросу
        //    поставщику (цепочка треда продолжается).
        $viaMsg = EmailMessage::query()
            ->whereNotNull('supplier_inquiry_id')
            ->whereIn('message_id', $refs)
            ->get(['supplier_inquiry_id', 'message_id']);
        if ($viaMsg->isNotEmpty()) {
            $refByInquiry = $viaMsg->pluck('message_id', 'supplier_inquiry_id');
            $inquiries = SupplierInquiry::query()->whereIn('id', $refByInquiry->keys())->get();

            return $inquiries->isEmpty()
                ? null
                : $this->pickForSender($inquiries, $message, fn (SupplierInquiry $i) => (string) $refByInquiry[$i->id]);
        }

        return null;
    }

    /**
     * Из нескольких веток, на которые ссылается письмо, — ветка ЭТОГО
     * поставщика (адрес, затем домен), при равенстве — ближайшая по цепочке.
     * Кейс 5967/5968 (29.09): Румянцев отправил второй запрос (Eve) ответом на
     * первый (OSS), ответ Eve ссылался на оба письма, и первая попавшаяся ветка
     * оказалась чужой. Ни одна не совпала с отправителем — ближайшая по цепочке
     * (пересылка ответа через посредника).
     *
     * @param  \Illuminate\Support\Collection<int, SupplierInquiry>  $candidates
     * @param  callable(SupplierInquiry): string  $refOf  message-id, по которому ветка найдена
     */
    private function pickForSender($candidates, EmailMessage $message, callable $refOf): SupplierInquiry
    {
        $from = mb_strtolower(trim((string) $message->from_email));
        $inReplyTo = (string) ($message->in_reply_to ?? '');
        $chain = array_values(array_filter((array) ($message->references_header ?? []), 'is_string'));
        // Ближе к письму: In-Reply-To, затем References с конца (последний — прямой родитель).
        $closeness = function (SupplierInquiry $i) use ($refOf, $inReplyTo, $chain): int {
            $ref = $refOf($i);
            if ($ref !== '' && $ref === $inReplyTo) {
                return PHP_INT_MAX;
            }
            $pos = array_search($ref, $chain, true);

            return $pos === false ? -1 : (int) $pos;
        };

        $pool = $candidates->filter(fn (SupplierInquiry $i) => mb_strtolower(trim((string) $i->supplier_email)) === $from);
        if ($pool->isEmpty()) {
            $pool = $candidates->filter(fn (SupplierInquiry $i) => $this->sameParty((string) $i->supplier_email, $from));
        }
        if ($pool->isEmpty()) {
            $pool = $candidates;
        }

        return $pool->sortByDesc($closeness)->first();
    }

    /**
     * Похоже ли письмо на ответ на НАШ запрос расценки — по ТЕМЕ.
     *
     * Нужно, когда тред разорван на уровне заголовков: поставщик пересылает наш
     * RFQ внутри себя («Re: Fw: …»), In-Reply-To пуст, а References указывают на
     * его собственный домен, а не на наш message_id — matchInbound по цепочке не
     * срабатывает. Единственная ниточка к RFQ остаётся в теме.
     *
     * Гард строгий: тема должна содержать И префикс нашего RFQ
     * («Price request» / «Запрос расценки»), И наш внутренний код заявки
     * (M-YYYY-NNNN). Клиентское письмо так выглядеть не может — код заявки
     * знаем только мы, и он попадает наружу лишь в исходящем RFQ поставщику.
     */
    public function looksLikeRfqReply(EmailMessage $message): bool
    {
        if ($message->direction !== MailDirection::Inbound) {
            return false;
        }
        $subject = (string) $message->subject;

        return preg_match('/(price request|запрос расценки)/iu', $subject) === 1
            && \App\Support\RequestCode::find($subject) !== null;
    }

    /**
     * Найти запрос поставщику по ТЕМЕ ответа (fallback к matchInbound, когда
     * тред разорван). Матч по паре «почта поставщика = отправитель» + «код
     * заявки из темы присутствует в теме инквайри». Возвращает последний
     * подходящий инквайри или null (в т.ч. если инквайри ещё не зарегистрирован).
     */
    public function matchInboundBySubject(EmailMessage $message): ?SupplierInquiry
    {
        if ($message->direction !== MailDirection::Inbound) {
            return null;
        }
        // Гард по фразе «запрос расценки» НЕ ставим: тема RFQ бывает свободной
        // (менеджер слал запрос вручную своей темой «Запрос M-…»), а надёжный
        // дискриминатор — пара «отправитель = supplier_email инквайри» + «M-код
        // из темы = в теме инквайри» ниже. Клиент не значится supplier_email
        // инквайри своей же заявки → ложных привязок к клиентским письмам нет.
        $code = \App\Support\RequestCode::find((string) $message->subject);
        if ($code === null) {
            return null;
        }
        $from = mb_strtolower(trim((string) $message->from_email));
        if ($from === '') {
            return null;
        }
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $code).'%';

        // 1) Точное совпадение адреса поставщика.
        $exact = SupplierInquiry::query()
            ->whereRaw('LOWER(supplier_email) = ?', [$from])
            ->where('subject', 'ilike', $like)
            ->orderByDesc('id')
            ->first();
        if ($exact !== null) {
            return $exact;
        }

        // 2) Fallback по ДОМЕНУ: поставщик часто отвечает с ДРУГОГО адреса того
        // же домена (запрос слали на info@, ответ пришёл с technicalsupport@).
        // Домен + M-код в теме инквайри — надёжно. НО только для КОРПОРАТИВНЫХ
        // доменов: у бесплатных почт (mail.ru/gmail/яндекс) домен общий у
        // разных поставщиков → домен-матч там неверен. Кейс M-2026-12940:
        // info@lift-lt.ru ↔ ответ technicalsupport@lift-lt.ru.
        $domain = Str::after($from, '@');
        if ($domain === '' || $domain === $from || in_array($domain, self::FREE_MAIL_DOMAINS, true) || $this->isInternalDomain($domain)) {
            return null;
        }

        return SupplierInquiry::query()
            ->whereRaw("LOWER(split_part(supplier_email, '@', 2)) = ?", [$domain])
            ->where('subject', 'ilike', $like)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Бесплатные/публичные почтовые домены — для них домен-матч ответа
     * поставщика НЕ применяем (общий домен у разных контрагентов).
     */
    public const FREE_MAIL_DOMAINS = [
        'mail.ru', 'inbox.ru', 'list.ru', 'bk.ru', 'internet.ru',
        'gmail.com', 'yandex.ru', 'ya.ru', 'yandex.com',
        'rambler.ru', 'lenta.ru', 'autorambler.ru', 'myrambler.ru',
        'outlook.com', 'hotmail.com', 'live.com', 'icloud.com', 'me.com',
        'bk.com', 'proton.me', 'protonmail.com', 'gmx.com', 'gmx.de',
    ];

    /**
     * Найти запрос поставщику по ЛЮБОМУ коду в теме ответа: наш внутренний код
     * заявки (M-YYYY-NNNN) ИЛИ док-номер (6–9 цифр, напр. 363530 / 000363395).
     * Поставщик рвёт In-Reply-To, но сохраняет тему; код в теме — надёжная
     * ниточка к правильному инквайри. Без гарда на фразу «price request»: этот
     * матч зовём там, где отправитель УЖЕ известен как поставщик (blocklist).
     * Матч строго по паре «почта поставщика = отправитель» + «код есть в теме
     * инквайри». M-код приоритетнее док-номера; среди совпадений — открытый и
     * последний.
     */
    /** Regex токена RFQ в теме: `[RFQ-A3F9K2]`. */
    private const RFQ_TOKEN_RE = '/\[RFQ-([A-Z0-9]{4,12})\]/i';

    /**
     * Уникальный токен RFQ для нового инквайри. Ставится маркером в тему,
     * поставщик сохраняет тему при ответе → детерминированный матч ответа.
     */
    public function generateRfqToken(): string
    {
        do {
            $token = Str::upper(Str::random(7));
        } while (SupplierInquiry::query()->where('rfq_token', $token)->exists());

        return $token;
    }

    /** Маркер токена для добавления в тему письма-запроса. */
    public function rfqMarker(string $token): string
    {
        return '[RFQ-'.mb_strtoupper(trim($token)).']';
    }

    /** Извлечь токен RFQ из темы (для createFromOutbound и матча ответа). */
    public function extractRfqToken(?string $subject): ?string
    {
        if (preg_match(self::RFQ_TOKEN_RE, (string) $subject, $m) === 1) {
            return mb_strtoupper($m[1]);
        }

        return null;
    }

    /**
     * ДЕТЕРМИНИРОВАННЫЙ матч ответа поставщика по токену RFQ в теме. Самый
     * надёжный путь: токен уникален на инквайри (заявка/пул × поставщик),
     * поставщик сохраняет тему. Только inbound. Прочая переписка снабжения
     * (закупки/отгрузки/рекламации) токена не несёт → не матчится, игнорируется.
     */
    public function matchInboundByRfqToken(EmailMessage $message): ?SupplierInquiry
    {
        if ($message->direction !== MailDirection::Inbound) {
            return null;
        }
        $token = $this->extractRfqToken($message->subject);
        if ($token === null) {
            return null;
        }
        $inquiry = SupplierInquiry::query()->where('rfq_token', $token)->first();
        if ($inquiry === null) {
            return null;
        }

        // Токен в теме — ещё не доказательство, что пишет ТОТ поставщик: чужое
        // письмо могли переслать. Кейс UniSystem: нам вернули пересылку запроса,
        // отправленного Paul Schaab, с его токеном в теме. Класть такое письмо
        // в чужой тред нельзя — ни по токену, ни по фолбэку.
        return $this->sameParty((string) $inquiry->supplier_email, (string) $message->from_email)
            ? $inquiry
            : null;
    }

    /**
     * Наше исходящее — ответ в уже идущей переписке с поставщиком (менеджер ответил из
     * почтового клиента: «Dear Kid, 22.47m» на вопрос «сколько метров?», запрос #7937):
     * токен [RFQ-…] запроса в теме или In-Reply-To на письмо этого запроса — и получатель
     * тот же поставщик. Не новый запрос цены (его регистрирует классификатор), а продолжение
     * треда: без этого ответ не виден ни в запросе, ни в заявке.
     */
    public function matchOutboundReply(EmailMessage $message): ?SupplierInquiry
    {
        if ($message->direction !== MailDirection::Outbound) {
            return null;
        }
        $recipients = collect((array) ($message->to_recipients ?? []))
            ->map(fn ($r) => is_array($r) ? ($r['email'] ?? null) : $r)->filter()->map(fn ($e) => (string) $e)->values();
        if ($recipients->isEmpty()) {
            return null;
        }
        $toInquiry = fn (?SupplierInquiry $inquiry) => $inquiry !== null
            && $recipients->contains(fn ($e) => $this->sameParty((string) $inquiry->supplier_email, $e)) ? $inquiry : null;

        if (($token = $this->extractRfqToken($message->subject)) !== null
            && ($inquiry = $toInquiry(SupplierInquiry::query()->where('rfq_token', $token)->first())) !== null) {
            return $inquiry;
        }

        $parent = trim((string) $message->in_reply_to, '<> ');
        if ($parent !== '') {
            $inquiryId = EmailMessage::query()->whereIn('message_id', [$parent, '<'.$parent.'>'])->whereNotNull('supplier_inquiry_id')->value('supplier_inquiry_id');
            // Без токена — только в запрос цены и только если это его тема: в ветку уже попадали
            // заказы и отгрузки («Re: Order EVE…», inquiry 7400), за ними наши ответы не тянем.
            $inquiry = $inquiryId !== null ? $toInquiry(SupplierInquiry::query()->find($inquiryId)) : null;
            if ($inquiry !== null && self::isPriceRequest($inquiry) && self::looksLikeReplyTo($inquiry, $message)) {
                return $inquiry;
            }
        }

        return null;
    }

    /**
     * Запрос-владелец токена [RFQ-…] из темы, если письмо пришло НЕ от него
     * (переслали чужое письмо). Нужен, чтобы по заявке владельца найти тред
     * самого отправителя, а если его нет — завести новый уже с этой заявкой,
     * а не «висящий» тред без привязки.
     */
    private function inquiryByForeignRfqToken(EmailMessage $message): ?SupplierInquiry
    {
        $token = $this->extractRfqToken($message->subject);
        if ($token === null) {
            return null;
        }
        $owner = SupplierInquiry::query()->where('rfq_token', $token)->first();
        if ($owner === null) {
            return null;
        }

        return $this->sameParty((string) $owner->supplier_email, (string) $message->from_email)
            ? null
            : $owner;
    }

    public function matchInboundByAnyCode(EmailMessage $message): ?SupplierInquiry
    {
        if ($message->direction !== MailDirection::Inbound) {
            return null;
        }

        return $this->matchByCodeInSubject((string) $message->subject, (string) $message->from_email);
    }

    /**
     * Общий матч инквайри по коду в теме (M-код заявки / номер RFQ в скобках)
     * + адрес контрагента. Единая логика для входящих (matchInboundByAnyCode)
     * и для отправки (createFromOutbound) — чтобы дубли не плодились ни на
     * входящем, ни на исходящем пути. $counterpartEmail: для входящих это
     * from_email, для исходящих — e-mail получателя (поставщика). Пустой адрес
     * → только фоллбэк по «сильному» коду (уникальный номер RFQ / M-код).
     */
    public function matchByCodeInSubject(string $subject, string $counterpartEmail = ''): ?SupplierInquiry
    {
        $subject = trim($subject);
        if ($subject === '') {
            return null;
        }
        $from = mb_strtolower(trim($counterpartEmail));

        $codes = [];
        // M-код заявки (приоритетнее — уникальнее), затем док-номера 6–9 цифр
        // (наши RFQ несут [363530] / 000363395).
        foreach (\App\Support\RequestCode::all($subject) as $c) {
            $codes[] = $c;
        }
        preg_match_all('/\b\d{6,9}\b/u', $subject, $m2);
        foreach ($m2[0] ?? [] as $c) {
            $codes[] = $c;
        }
        $codes = array_values(array_unique($codes));
        if ($codes === []) {
            return null;
        }

        // Домен отправителя: RFQ часто уходит на один контакт поставщика
        // (sales@/amy@), а отвечает другой (ella@) того же домена. Точный e-mail
        // не совпадёт — матчим и по домену. Домен = один поставщик, а код
        // разводит внутри (один M-код мог уйти нескольким поставщикам — их
        // домены разные).
        if ($from !== '') {
            $domain = mb_strtolower(trim((string) substr((string) strrchr($from, '@'), 1)));

            foreach ($codes as $code) {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $code).'%';
                $base = fn () => SupplierInquiry::query()
                    ->where('subject', 'ilike', $like)
                    ->orderByRaw("case when status = 'open' then 0 else 1 end")
                    ->orderByDesc('id');

                $hit = (clone $base())->whereRaw('LOWER(supplier_email) = ?', [$from])->first();
                if ($hit !== null) {
                    return $hit;
                }
                if ($domain !== '' && ! $this->isInternalDomain($domain) && ! in_array($domain, self::FREE_MAIL_DOMAINS, true)) {
                    $hit = (clone $base())->whereRaw("split_part(lower(supplier_email), '@', 2) = ?", [$domain])->first();
                    if ($hit !== null) {
                        return $hit;
                    }
                }
            }
        }

        // Фоллбэк по коду БЕЗ совпадения адреса/домена: ответ мог прийти через
        // постороннего посредника (наш RFQ переслали, отвечает третий адрес
        // чужого домена — кейс fam-drive через inbox.ru). Наш код в теме
        // уникален, поэтому привязываем по нему — но ТОЛЬКО «сильные» коды:
        // M-код заявки и НАШ номер RFQ в скобках [363328]. Голые 6–9-значные
        // числа сюда НЕ берём (part-номер вроде 714280102 дал бы ложный матч).
        // Привязываем лишь если код указывает на РОВНО ОДИН инквайри (открытый —
        // приоритетно); неоднозначность (несколько поставщиков на одну заявку по
        // M-коду) → пропускаем, там нужен адрес/домен.
        $strong = [];
        foreach (\App\Support\RequestCode::all($subject) as $c) {
            $strong[] = $c;
        }
        preg_match_all('/\[(\d{6,9})\]/u', $subject, $mb);
        foreach ($mb[1] ?? [] as $c) {
            $strong[] = $c;
        }
        foreach (array_values(array_unique($strong)) as $code) {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $code).'%';
            $cands = SupplierInquiry::query()
                ->where('subject', 'ilike', $like)
                ->orderByRaw("case when status = 'open' then 0 else 1 end")
                ->orderByDesc('id')
                ->get();
            $open = $cands->where('status', 'open');
            if ($open->count() === 1) {
                return $open->first();
            }
            if ($cands->count() === 1) {
                return $cands->first();
            }
        }

        return null;
    }

    /**
     * Прицепить письмо к запросу поставщику: проставить supplier_inquiry_id +
     * для входящих category=supplier_reply (чтобы не уходило в client-pipeline
     * и mail-review). Идемпотентно.
     */
    /**
     * Письмо поставщика легло в заявку (менеджер привязал вручную или ответом в треде клиента), а к запросу
     * не привязалось — в заявке ровно один открытый запрос этой организации поставщика: письмо к нему,
     * цены разберутся. MZ2026-00795 (17.11.2026): STEP прислал КП новым письмом «Angebot» — без метки
     * и треда; цены не разобрали, а напоминания ушли дважды («шлю предложение третий раз»).
     * Организация — по справочнику поставщиков, иначе корпоративный домен (не бесплатная почта).
     * Два и больше подходящих запроса — не гадаем.
     */
    public function attachToSoleOrgInquiry(EmailMessage $message, int $requestId): ?SupplierInquiry
    {
        $from = mb_strtolower(trim((string) $message->from_email));
        if ($message->direction !== MailDirection::Inbound || $message->supplier_inquiry_id !== null || $from === '') {
            return null;
        }
        $open = SupplierInquiry::query()
            ->where('related_request_id', $requestId)
            ->where('status', 'open')
            ->has('items')
            ->where('created_at', '<=', $message->sent_at ?? now())
            ->get(['id', 'supplier_email']);
        if ($open->isEmpty()) {
            return null;
        }
        $orgOf = fn (string $email): ?int => ($id = \App\Models\Supplier::query()->where('email', mb_strtolower(trim($email)))->value('supplier_organization_id')) ? (int) $id : null;
        $domainOf = fn (string $email): string => mb_strtolower((string) substr((string) strrchr(trim($email), '@'), 1));
        $fromOrg = $orgOf($from);
        $fromDomain = $domainOf($from);
        $corporate = $fromDomain !== '' && ! in_array($fromDomain, self::FREE_MAIL_DOMAINS, true) && ! $this->isInternalDomain($fromDomain);

        $same = $open->filter(fn (SupplierInquiry $i) => ($fromOrg !== null && $orgOf((string) $i->supplier_email) === $fromOrg)
            || ($corporate && $domainOf((string) $i->supplier_email) === $fromDomain))->values();
        if ($same->count() !== 1) {
            return null;
        }
        $inquiry = SupplierInquiry::find($same->first()->id);
        $this->attachMessage($inquiry, $message);
        \Illuminate\Support\Facades\Log::info('SupplierInquiry: supplier letter in the request attached to the sole inquiry of its organization', [
            'email_message_id' => $message->id, 'supplier_inquiry_id' => $inquiry->id, 'request_id' => $requestId, 'from_email' => $from,
        ]);

        return $inquiry;
    }

    /**
     * @param  ?int  $markedForRequestId  тред заявки помечают «переписка с поставщиком» (markFromRequest) —
     *                                    запомнить прежнюю категорию, чтобы реанимация вернула письмо
     */
    public function attachMessage(SupplierInquiry $inquiry, EmailMessage $message, ?int $markedForRequestId = null): void
    {
        $fill = [];
        if ($markedForRequestId !== null && $message->supplier_inquiry_id === null && ! isset($message->detected_artifacts['supplier_mark'])) {
            $fill['detected_artifacts'] = array_merge((array) ($message->detected_artifacts ?? []), ['supplier_mark' => [
                'request_id' => $markedForRequestId, 'inquiry_id' => $inquiry->id, 'category' => $message->category,
            ]]);
        }
        if ($message->supplier_inquiry_id !== $inquiry->id) {
            $fill['supplier_inquiry_id'] = $inquiry->id;
        }
        if ($message->direction === MailDirection::Inbound
            && $message->category !== EmailCategory::SupplierReply->value) {
            $fill['category'] = EmailCategory::SupplierReply->value;
            $fill['category_reasoning'] = 'Переписка с поставщиком (запрос #'.$inquiry->id.')';
            // categorized_at — чтобы крон mail:categorize не переразбирал письмо
            // и оно не утекло в /mail-review (фильтр category=irrelevant).
            if ($message->categorized_at === null) {
                $fill['categorized_at'] = now();
            }
        }
        if ($fill !== []) {
            $message->forceFill($fill)->save();
        }

        // Фаза 3.3: входящий ответ поставщика на запрос С ПОЗИЦИЯМИ — разобрать
        // в предложения (async, идемпотентно по message_id).
        if ($message->direction === MailDirection::Inbound && $inquiry->items()->exists()) {
            ParseSupplierReplyJob::dispatch($message->id, $inquiry->id);
        }
    }

    /**
     * Коды в теме: M-код заявки и номера документов 6–9 цифр (без ведущих
     * нулей: «000367712» = КП 367712).
     *
     * @return list<string>
     */
    public static function subjectCodes(string $subject): array
    {
        preg_match_all('/\b\d{6,9}\b/u', $subject, $n);
        $codes = array_merge(\App\Support\RequestCode::all($subject), array_map(fn ($c) => ltrim($c, '0'), $n[0] ?? []));

        return array_values(array_unique(array_filter($codes, fn ($c) => $c !== '')));
    }

    /** Сколько дней после запроса письмо с новой темой ещё считаем ответом на него. */
    private const FRESH_REPLY_DAYS = 21;

    /**
     * Похоже ли письмо без треда, токена и номера заявки на ответ именно на
     * этот запрос по заявке. Фолбэк «последний запрос этому поставщику» вешал
     * на заявку всю текущую переписку поставщика: M-2026-10852 (13.10) —
     * поставки OSS («Next LS delivery», OSS-221, наклейки, PI на оплату) легли
     * в запрос цены Васюхно, первое письмо даже пришло за 2 минуты ДО запроса;
     * так же «Re: Order ES…», «Re: Заказ для YuanQi…», «Re: Счёт на оплату…».
     *
     *  - тема та же, что у запроса, или в ней номер из темы запроса — да;
     *  - письмо старше запроса — нет;
     *  - ответ/пересылка в другой переписке (Re:/Fwd: с чужой темой) — нет;
     *  - новая тема — да, если пришла вскоре после запроса и речь о цене/КП
     *    («КП ООО "КЕВ-РУС" на поставку пульта» на запрос по M-2026-18149).
     */
    public static function looksLikeReplyTo(SupplierInquiry $inquiry, EmailMessage $message): bool
    {
        $subject = (string) $message->subject;
        $own = self::baseSubject($subject);
        $theirs = self::baseSubject((string) $inquiry->subject);
        if (mb_strlen($own) >= 6 && mb_strlen($theirs) >= 6 && (str_contains($own, $theirs) || str_contains($theirs, $own))) {
            return true;
        }
        $codes = self::subjectCodes($subject);
        if ($codes !== [] && self::subjectHasAnyCode((string) $inquiry->subject, $codes)) {
            return true;
        }

        $sent = $message->sent_at ?? $message->created_at;
        $asked = $inquiry->created_at;
        if ($sent !== null && $asked !== null && $sent->lt($asked->copy()->subMinute())) {
            return false;
        }
        if (preg_match('/^\s*(re|fwd?|aw|wg|отв|ответ|пересл)\s*(\[\d+\])?\s*:/iu', $subject) === 1) {
            return false;
        }
        if ($sent !== null && $asked !== null && $sent->gt($asked->copy()->addDays(self::FRESH_REPLY_DAYS))) {
            return false;
        }

        $text = $subject.' '.mb_substr((string) $message->body_plain, 0, 1500);

        return preg_match('/\b(price|prices|quotation|quote|offer|lead\s*time|availability|in stock)\b|\bкп\b|коммерческ|предложени|\bцен[аыеу]\b|стоимост|расценк|в наличии|срок\w* поставки/iu', $text) === 1;
    }

    /**
     * Запрос цены (по заявке или из «Снабжения» с токеном RFQ), а не общая ветка
     * переписки с поставщиком. Только к запросу цены фолбэк по адресу цепляет письмо
     * с проверкой looksLikeReplyTo. Раньше проверяли только запросы по заявке, и в RFQ
     * без заявки ложилась вся текущая переписка поставщика: inquiry 7400 (13.10) —
     * «Re: Fwd: Order EVE … PIC25 260828-53» с фото отгрузки и обновлённый PI, из
     * которого парсер вынул 0,20 USD за звено цепи на позицию «направляющая ступеней».
     */
    public static function isPriceRequest(SupplierInquiry $inquiry): bool
    {
        return $inquiry->related_request_id !== null || $inquiry->rfq_token !== null;
    }

    /** Ветка общей переписки этого поставщика с той же темой (без Re:/Fwd:). */
    private function threadBySubject(string $email, EmailMessage $message): ?SupplierInquiry
    {
        $own = self::baseSubject((string) $message->subject);
        if (mb_strlen($own) < 6 || $email === '') {
            return null;
        }

        return SupplierInquiry::query()
            ->whereRaw('lower(supplier_email) = ?', [$email])
            ->whereNull('related_request_id')
            ->whereNull('rfq_token')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->first(fn (SupplierInquiry $i) => self::baseSubject((string) $i->subject) === $own);
    }

    /** Тема без префиксов Re:/Fw:/Fwd:/AW:/Ответ: (в любом количестве), в нижнем регистре. */
    private static function baseSubject(string $subject): string
    {
        $s = (string) preg_replace('/^(\s*(re|fwd?|aw|wg|отв|ответ|пересл)\s*(\[\d+\])?\s*:\s*)+/iu', '', $subject);

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $s)));
    }

    /** @param  list<string>  $codes */
    private static function subjectHasAnyCode(string $subject, array $codes): bool
    {
        $own = self::subjectCodes($subject);

        return array_intersect($own, $codes) !== [];
    }

    /**
     * Заявка по коду из темы: M-код, номер нашего КП/счёта или номер 1С.
     * Только однозначно — иначе null.
     *
     * @param  list<string>  $codes
     */
    public function requestIdByCodes(array $codes): ?int
    {
        $ids = [];
        foreach ($codes as $code) {
            if (\App\Support\RequestCode::is($code)) {
                $id = RequestModel::query()->where('internal_code', $code)->value('id');
                if ($id !== null) {
                    $ids[] = (int) $id;
                }

                continue;
            }
            $ids = array_merge(
                $ids,
                DB::table('outbound_quotes')->whereNotNull('request_id')
                    ->whereRaw("ltrim(regexp_replace(coalesce(document_number, ''), '\\D', '', 'g'), '0') = ?", [$code])
                    ->pluck('request_id')->map(fn ($v) => (int) $v)->all(),
                RequestModel::query()
                    ->whereRaw("ltrim(regexp_replace(coalesce(onec_number, ''), '\\D', '', 'g'), '0') = ?", [$code])
                    ->pluck('id')->map(fn ($v) => (int) $v)->all(),
            );
        }
        $ids = array_values(array_unique($ids));

        return count($ids) === 1 ? $ids[0] : null;
    }

    /** Является ли email поставщиком (есть хотя бы один помеченный запрос). */
    public function isKnownSupplier(string $email): bool
    {
        $email = mb_strtolower(trim($email));

        return $email !== '' && SupplierInquiry::query()
            ->whereRaw('lower(supplier_email) = ?', [$email])
            ->exists();
    }

    /**
     * Идентификаторы треда письма (In-Reply-To + References), без пустых.
     *
     * @return array<int, string>
     */
    private function threadRefs(EmailMessage $message): array
    {
        $refs = [];
        if (! empty($message->in_reply_to)) {
            $refs[] = (string) $message->in_reply_to;
        }
        foreach ((array) ($message->references_header ?? []) as $r) {
            if (is_string($r) && trim($r) !== '') {
                $refs[] = $r;
            }
        }

        return array_values(array_unique(array_filter($refs)));
    }

    /** Корень цепочки треда: самый ранний References, иначе In-Reply-To. */
    private function threadRoot(?EmailMessage $message): ?string
    {
        if ($message === null) {
            return null;
        }
        foreach ((array) ($message->references_header ?? []) as $r) {
            if (is_string($r) && trim($r) !== '') {
                return $r;
            }
        }

        return $message->in_reply_to ?: null;
    }
}
