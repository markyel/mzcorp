<?php

namespace App\Services\Supplier;

use App\Models\EmailMessage;
use App\Models\Supplier;
use App\Models\SupplierInquiry;
use App\Models\User;
use App\Services\Mail\EmailDraftService;
use App\Services\Mail\OutgoingMailSender;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Авто-напоминания поставщикам по открытым запросам расценки без ответа
 * (Фаза 3.5). Напоминание уходит ОТВЕТОМ в том же треде (In-Reply-To на наш
 * исходный RFQ → MIME-builder процитирует оригинал), на языке поставщика.
 * Интервал/лимит — config services.suppliers.reminder.*. См. `suppliers:remind`.
 */
class SupplierReminderService
{
    public function __construct(
        private readonly EmailDraftService $drafts,
        private readonly OutgoingMailSender $sender,
        private readonly SupplierThreadDraftFactory $draftFactory,
    ) {
    }

    /**
     * Открытые запросы, которым пора напомнить: с позициями (request-центричные
     * из карточки заявки И позиция-центричные из «Снабжения»), БЕЗ ответа
     * поставщика, тишина ≥ first_after, лимит не исчерпан, интервал с прошлого
     * напоминания выдержан. Авторегистрируемые треды из почтового клиента
     * (без позиций) отсекает has('items').
     *
     * @return Collection<int, SupplierInquiry>
     */
    public function dueInquiries(): Collection
    {
        if (! (bool) config('services.suppliers.reminder.enabled', true)) {
            return collect();
        }

        $firstAfter = (int) config('services.suppliers.reminder.first_after_days', 3);
        $interval = (int) config('services.suppliers.reminder.interval_days', 3);
        $max = (int) config('services.suppliers.reminder.max', 2);

        return SupplierInquiry::query()
            ->where('status', 'open')
            ->has('items')
            ->whereDoesntHave('messages', fn ($q) => $q->where('direction', 'inbound'))
            // Гард от ложного напоминания: тот же поставщик (по ДОМЕНУ) уже
            // ответил по этой заявке. Ответ мог прийти с ДРУГОГО контакта того же
            // домена (RFQ на amy@, ответ с ella@ es-escalatorpart.com) и лечь в
            // соседний инквайри, либо остаться непривязанным. Номер RFQ [NNNNNN]
            // ОБЩИЙ на заявку (не различает поставщиков) — различаем по домену.
            // Не шлём повтор, если по этой заявке от нашего домена уже есть
            // входящий supplier_reply (в любом инквайри заявки ИЛИ непривязанный
            // с M-кодом заявки в теме). Кейс: 8602/10149/10451/10669/10940.
            // Ещё: письмо того же домена уже лежит в этой заявке и пришло после запроса — любой категории
            // и без кода в теме. MZ2026-00795: STEP прислал КП новым письмом «Angebot», менеджер привязал
            // его к заявке, а напоминания ушли дважды («шлю предложение третий раз», 17.11.2026).
            ->whereRaw("NOT EXISTS (
                SELECT 1 FROM email_messages em
                WHERE em.direction = 'inbound'
                  AND split_part(lower(em.from_email), '@', 2) = split_part(lower(supplier_inquiries.supplier_email), '@', 2)
                  AND (
                    (em.category = 'supplier_reply' AND (
                        em.supplier_inquiry_id IN (
                            SELECT sib.id FROM supplier_inquiries sib
                            WHERE sib.related_request_id = supplier_inquiries.related_request_id
                        )
                        OR (
                            em.supplier_inquiry_id IS NULL
                            AND supplier_inquiries.related_request_id IS NOT NULL
                            AND EXISTS (
                                SELECT 1 FROM requests r
                                WHERE r.id = supplier_inquiries.related_request_id
                                  AND em.subject ILIKE '%' || r.internal_code || '%'
                            )
                        )
                    ))
                    OR (
                        supplier_inquiries.related_request_id IS NOT NULL
                        AND em.related_request_id = supplier_inquiries.related_request_id
                        AND em.sent_at >= supplier_inquiries.created_at
                        AND (
                            lower(em.from_email) = lower(supplier_inquiries.supplier_email)
                            OR NOT (split_part(lower(em.from_email), '@', 2) = ANY (?::text[]))
                        )
                    )
                  )
            )", ['{'.implode(',', SupplierInquiryService::FREE_MAIL_DOMAINS).'}'])
            ->where('reminders_sent', '<', $max)
            ->where('created_at', '<', now()->subDays($firstAfter))
            ->where(fn ($q) => $q->whereNull('last_reminder_at')->orWhere('last_reminder_at', '<', now()->subDays($interval)))
            ->orderBy('id')
            ->get();
    }

    /**
     * Отправить напоминание поставщику в треде запроса. Возвращает true при
     * успешной отправке. Идемпотентность спейсинга — на вызывающем (dueInquiries
     * / ручной триггер).
     */
    public function remind(SupplierInquiry $inquiry, ?User $author = null): bool
    {
        $sent = $this->sendInThread($inquiry, $author, fn (string $name, string $lang) => $this->reminderBody($name, $lang));
        if ($sent) {
            $inquiry->forceFill([
                'reminders_sent' => (int) $inquiry->reminders_sent + 1,
                'last_reminder_at' => now(),
            ])->save();
        }

        return $sent;
    }

    /**
     * Позиции сняты: клиент отказался, предложение больше не нужно (MZ2026-03813, 09.12.2026) — письмо в треде запроса,
     * как напоминание, и запрос закрыт (напоминаний больше не будет). Решает менеджер (OpenPriceCollection).
     *
     * @param  list<string>  $items  названия снятых позиций
     */
    public function notifyWithdrawn(SupplierInquiry $inquiry, array $items, User $author): bool
    {
        $sent = $this->sendInThread($inquiry, $author, fn (string $name, string $lang) => $this->withdrawnBody($name, $lang, $items));
        $inquiry->forceFill([
            'status' => 'closed',
            'notes' => trim(((string) $inquiry->notes)."\nСбор цен остановлен: клиент отказался ({$author->name}, ".now()->format('d.m.Y').')'.($sent ? '' : '; письмо поставщику не ушло')),
        ])->save();

        return $sent;
    }

    /**
     * Письмо поставщику в треде запроса (напоминание, снятие позиций). Возвращает true при успешной отправке.
     *
     * @param  \Closure(string $name, string $lang): array{0: string, 1: string}  $body  [plain, html]
     */
    private function sendInThread(SupplierInquiry $inquiry, ?User $author, \Closure $body): bool
    {
        $author ??= $inquiry->createdBy;
        // relatedRequest может быть null — позиция-центричный RFQ из «Снабжения».
        $request = $inquiry->relatedRequest;
        if ($author === null) {
            Log::warning('SupplierReminder: no author', ['inquiry_id' => $inquiry->id]);

            return false;
        }
        if (trim((string) $inquiry->supplier_email) === '') {
            return false;
        }

        // Оригинальный RFQ (первое наше исходящее) — якорь треда для цитаты.
        $orig = $inquiry->messages()->where('direction', 'outbound')->orderBy('id')->first();

        $supplier = Supplier::query()->where('email', mb_strtolower(trim((string) $inquiry->supplier_email)))->first();
        $lang = $supplier && $supplier->language === 'en' ? 'en' : 'ru';

        $draft = null;
        try {
            $draft = $request !== null
                ? $this->drafts->createCompose($request, $author)
                : $this->draftFactory->standaloneDraft($inquiry, $orig, $author);
            if ($draft === null) {
                Log::warning('SupplierReminder: no mailbox for standalone reminder', ['inquiry_id' => $inquiry->id]);

                return false;
            }

            // Тред: In-Reply-To + References на исходный RFQ → MIME-builder
            // подклеит цитату оригинала с позициями.
            if ($orig && $orig->message_id) {
                $refs = array_values(array_unique(array_merge(
                    (array) ($orig->references_header ?? []),
                    [$orig->message_id],
                )));
                $draft->forceFill(['in_reply_to' => $orig->message_id, 'references_header' => $refs])->save();
            }

            // Обращение — к контактному лицу из карточки поставщика; иначе
            // название (supplier_name инквайри), иначе «коллеги».
            $name = $supplier?->greetingName()
                ?? (trim((string) ($inquiry->supplier_name ?: '')) ?: null)
                ?? ($lang === 'en' ? 'colleagues' : 'коллеги');
            $subject = $this->reminderSubject($orig?->subject ?: $inquiry->subject, $lang);
            [$plain, $html] = $body($name, $lang);

            $this->drafts->update($draft, [
                'to_recipients' => [['email' => $inquiry->supplier_email, 'name' => $inquiry->supplier_name ?: '']],
                'subject' => $subject,
                'body_html' => $html,
                'body_plain' => $plain,
            ]);

            $result = $this->sender->sendDraft($draft->id);
            if (! ($result['success'] ?? false)) {
                Log::warning('SupplierReminder: send failed', ['inquiry_id' => $inquiry->id, 'error' => $result['error'] ?? 'unknown']);
                $this->discardFailedDraft($draft);

                return false;
            }

            // Исходящее напоминание — это переписка с поставщиком, не тред заявки.
            $sent = $result['draft'];
            $sent->forceFill(['supplier_inquiry_id' => $inquiry->id, 'related_request_id' => null])->save();

            return true;
        } catch (\Throwable $e) {
            Log::error('SupplierReminder: exception', ['inquiry_id' => $inquiry->id, 'error' => $e->getMessage()]);
            $this->discardFailedDraft($draft);

            return false;
        }
    }

    /**
     * Неотправленное напоминание — не черновик менеджера: следующий прогон
     * suppliers:remind пришлёт его заново (отправка не засчитана). Без
     * удаления оно висело «Черновиком» в треде заявки от имени менеджера
     * (сбой SMTP Яндекса 2026-10-11 — 23 таких).
     */
    private function discardFailedDraft(?EmailMessage $draft): void
    {
        if ($draft === null) {
            return;
        }
        try {
            $draft->refresh();
            if ($draft->is_draft) {
                $this->drafts->delete($draft);
            }
        } catch (\Throwable $e) {
            Log::warning('SupplierReminder: failed draft cleanup failed', ['draft_id' => $draft->id, 'error' => $e->getMessage()]);
        }
    }

    private function reminderSubject(?string $base, string $lang): string
    {
        $base = trim((string) $base);
        if ($base === '') {
            $base = $lang === 'en' ? 'Price request' : 'Запрос расценки';
        }
        // Re: один раз.
        if (! preg_match('/^\s*re:/i', $base)) {
            $base = 'Re: ' . $base;
        }

        return mb_substr($base, 0, 255);
    }

    /**
     * @param  list<string>  $items
     * @return array{0:string, 1:string}  [plain, html]
     */
    private function withdrawnBody(string $name, string $lang, array $items): array
    {
        $list = implode("\n", array_map(fn ($i, $n) => ($n + 1).'. '.$i, $items, array_keys($items)));
        $plain = $lang === 'en'
            ? "Hello {$name},\n\nOur client no longer needs ".(count($items) > 1 ? 'these items' : 'this item').', so we withdraw '.(count($items) > 1 ? 'them' : 'it')
                ." from our price request below — there is no need to quote:\n{$list}\n\nThank you for your time, and sorry for the trouble."
            : "Здравствуйте, {$name}!\n\nНаш клиент отказался от ".(count($items) > 1 ? 'этих позиций, поэтому снимаем их' : 'позиции, поэтому снимаем её')
                ." с запроса расценки ниже — предложение можно не готовить:\n{$list}\n\nСпасибо за уделённое время и извините за беспокойство.";
        $html = '<p style="font-size:14px;margin:0 0 12px;white-space:pre-line">'.e($plain).'</p>';

        return [$plain, $html];
    }

    /**
     * @return array{0:string, 1:string}  [plain, html]
     */
    private function reminderBody(string $name, string $lang): array
    {
        if ($lang === 'en') {
            $plain = "Hello {$name},\n\nA gentle reminder about our price request below. "
                . 'We would appreciate your price, availability and lead time for the requested items. Thank you!';
        } else {
            $plain = "Здравствуйте, {$name}!\n\nНапоминаем о нашем запросе расценки ниже. "
                . 'Будем признательны за цену, наличие и срок поставки по запрошенным позициям. Спасибо!';
        }
        $html = '<p style="font-size:14px;margin:0 0 12px;white-space:pre-line">' . e($plain) . '</p>';

        return [$plain, $html];
    }
}
