<?php

namespace App\Services\QuoteParts;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * HTTP-клиент API QuoteParts. Только транспорт: что и когда слать — QuotePartsPoolService.
 */
class QuotePartsClient
{
    public function isConfigured(): bool
    {
        return (string) config('services.quoteparts.token') !== '';
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array{code:string, status:string, version:int, result:string, reasons:list<string>}>
     */
    public function syncItems(array $items): array
    {
        // Пачка позиций обрабатывается дольше обычного запроса — свой таймаут.
        $response = $this->http()->timeout((int) config('services.quoteparts.sync_timeout', 120))->post('/api/v1/items/sync', ['items' => $items]);

        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts items/sync: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 500));
        }

        return $response->json('items', []);
    }

    /**
     * Предварительные позиции (новый товар без M-артикула): временный код на каждую ссылку ref.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array{ref:string, code:string, status:string, result:string}>
     */
    public function createDrafts(array $items): array
    {
        $response = $this->http()->post('/api/v1/items/drafts', ['items' => $items]);

        if ($response->status() === 422) {
            throw new RuntimeException(collect($response->json('errors', []))->flatten()->implode(' ') ?: 'QuoteParts не принял позиции.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts items/drafts: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json('items', []);
    }

    /**
     * Предварительные позиции → постоянные: карточка как в sync + draft_code.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array{draft_code:string, code:?string, result:string}>
     */
    public function promoteDrafts(array $items): array
    {
        $response = $this->http()->post('/api/v1/items/promote', ['items' => $items]);

        if ($response->status() === 422) {
            // Код 422 — отказ по данным: promoteMatched повторит пачку по одной, а не остановится на ней.
            throw new RuntimeException(collect($response->json('errors', []))->flatten()->implode(' ') ?: 'QuoteParts не принял позиции.', 422);
        }
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts items/promote: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json('items', []);
    }

    /**
     * @param  list<string>  $codes
     * @return array{archived: list<string>, unknown: list<string>}
     */
    public function archiveItems(array $codes): array
    {
        $response = $this->http()->post('/api/v1/items/archive', ['codes' => $codes]);

        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts items/archive: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 500));
        }

        return ['archived' => $response->json('archived', []), 'unknown' => $response->json('unknown', [])];
    }

    /**
     * Решение по позициям на паузе (существенно изменилась карточка): same_product — тот же товар,
     * new_product — другой товар (версия растёт), retire — снять с работы.
     *
     * @param  list<array{code:string, decision:string}>  $items
     * @return list<array{code:string, status?:string, version?:int, error?:string}>
     */
    public function decideItems(array $items, ?string $by = null): array
    {
        $response = $this->http()->post('/api/v1/items/decide', array_filter(['items' => $items, 'by' => $by]));

        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts items/decide: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 500));
        }

        return $response->json('items', []);
    }

    /**
     * @param  list<string>  $codes
     * @return list<array{code:string, status:string, version:int, reasons:list<string>}>
     */
    public function itemStatuses(array $codes): array
    {
        $response = $this->http()->post('/api/v1/items/statuses', ['codes' => $codes]);

        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts items/statuses: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 500));
        }

        return $response->json('items', []);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{id:int, external_id:?string, status:string, terms_confirmed:bool, supplier_comment:?string}
     */
    public function inviteSupplier(array $payload): array
    {
        $response = $this->http()->post('/api/v1/supplier-invitations', $payload);

        if ($response->status() === 422) {
            throw new RuntimeException(collect($response->json('errors', []))->flatten()->implode(' ') ?: 'Проверьте данные приглашения.');
        }
        if ($response->status() === 503 && $response->json('message')) {
            throw new RuntimeException((string) $response->json('message'));
        }
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts supplier-invitations: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 500));
        }

        return $response->json();
    }

    /**
     * Режим переписки: завести поставщика (или ещё один его адрес) в QuoteParts без письма-приглашения.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function registerSupplier(array $payload): array
    {
        $response = $this->http()->post('/api/v1/supplier-links', $payload);

        if ($response->status() === 422) {
            throw new RuntimeException(collect($response->json('errors', []))->flatten()->implode(' ') ?: 'QuoteParts не принял поставщика.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts supplier-links: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json();
    }

    /**
     * @param  list<string>  $externalIds
     * @return list<array{id:int, external_id:?string, status:string, terms_confirmed:bool, supplier_comment:?string}>
     */
    /**
     * Ссылка для входа в кабинет поставщика от имени его человека (короткоживущая, QuoteParts её журналирует).
     *
     * @return array{url:string, email:string, expires_at:string}
     */
    public function supplierAccessLink(string $externalId, string $email, ?string $authorName): array
    {
        $response = $this->http()->post('/api/v1/supplier-links/'.rawurlencode($externalId).'/access-link', ['email' => $email, 'author_name' => $authorName]);
        if ($response->status() === 422) {
            throw new RuntimeException(collect($response->json('errors', []))->flatten()->implode(' ') ?: 'QuoteParts не выдал ссылку.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts access link: HTTP '.$response->status());
        }

        return $response->json();
    }

    public function supplierLinks(array $externalIds): array
    {
        $response = $this->http()->get('/api/v1/supplier-links', ['external_ids' => $externalIds]);

        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts supplier-links: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 500));
        }

        return $response->json('links', []);
    }

    /**
     * @param  array{dispatch_mode:string, contacts: list<array{email:string, name:?string, topics:list<string>, position:int}>}  $payload
     * @return array<string, mixed> the link as QuoteParts returns it
     */
    /**
     * Профиль, условия, карточка компании и сам ключ поставщика (временный «mz:{id}» → код 1С).
     * QuoteParts — место хранения поставщиков, mzcorp правит их через API (06.11.2026).
     *
     * @param  array<string, mixed>  $payload  external_id, company_name, country, locale, terms{}, profile{}
     */
    public function updateSupplier(string $key, array $payload): array
    {
        $response = $this->http()->patch('/api/v1/supplier-links/'.rawurlencode($key), $payload);

        if ($response->status() === 422) {
            throw new RuntimeException(collect($response->json('errors', []))->flatten()->implode(' ') ?: 'QuoteParts не принял изменения поставщика.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts supplier: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json();
    }

    /** Матрица ассортимента поставщика (наши категории и веса); null — очистить. */
    public function setSupplierMatrix(string $key, ?array $matrix): array
    {
        $response = $this->http()->put('/api/v1/supplier-links/'.rawurlencode($key).'/matrix', ['matrix' => $matrix]);
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts matrix: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json();
    }

    /**
     * Все поставщики (или изменённые с момента) — профиль, условия, матрица, контакты с телефонами.
     *
     * @return list<array<string, mixed>>
     */
    public function allSupplierLinks(?string $updatedSince = null): array
    {
        $response = $this->http()->get('/api/v1/supplier-links', array_filter(['updated_since' => $updatedSince]));
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts links: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return (array) $response->json('links', []);
    }

    public function setContacts(string $key, array $payload): array
    {
        $response = $this->http()->put('/api/v1/supplier-links/'.rawurlencode($key).'/contacts', $payload);

        if ($response->status() === 422) {
            throw new RuntimeException(collect($response->json('errors', []))->flatten()->implode(' ') ?: 'QuoteParts не принял контакты.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts contacts: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json();
    }

    /**
     * Снять все наши контакты со связи поставщика — его вклеили в другого (SupplierMergeService):
     * люди, ни разу не входившие в кабинет, освобождаются, и их адреса может взять оставшийся поставщик.
     */
    public function releaseContacts(string $key): array
    {
        $response = $this->http()->delete('/api/v1/supplier-links/'.rawurlencode($key).'/contacts');

        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts release contacts: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json();
    }

    /**
     * Поставщик — агент (ищет поставщиков для нас): в каждой его цене — реальный поставщик, на позицию
     * несколько цен (по поставщику).
     *
     * @return array<string, mixed> связь, как её вернул QuoteParts
     */
    public function setAgent(string $key, bool $agent): array
    {
        $response = $this->http()->put('/api/v1/supplier-links/'.rawurlencode($key).'/agent', ['agent' => $agent]);
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts agent: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json();
    }

    /** Показывать поставщику наш внутренний код позиции (M-артикул): кабинет, письма платформы, шаблоны прайсов. */
    public function setShowInternalCode(string $key, bool $show): array
    {
        $response = $this->http()->put('/api/v1/supplier-links/'.rawurlencode($key).'/internal-code', ['show' => $show]);
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts internal code: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json();
    }

    /**
     * Какие группы товаров (cn / ru / eu) поставщик видит в кабинете; null — все.
     *
     * @param  list<string>|null  $groups
     * @return array<string, mixed> связь, как её вернул QuoteParts
     */
    public function setSupplierGroups(string $key, ?array $groups): array
    {
        $response = $this->http()->put('/api/v1/supplier-links/'.rawurlencode($key).'/groups', ['groups' => $groups]);
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts groups: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json();
    }

    /**
     * @param  array{items: list<array{code:string, quantity:float, note:?string}>, suppliers: list<string>, addresses?: ?array<string, list<string>>, reply_by:?string, message:?string, external_ref:?string, subject_refs?:list<string>}  $payload
     * @return array<string, mixed>
     */
    public function createRfq(array $payload): array
    {
        // Одна попытка и долгое ожидание (services.quoteparts.create_timeout): повтор POST после тайм-аута создавал
        // второй запрос и второе письмо поставщикам, а MyLift знал только второй (29 двойников, 10.11–03.12.2026).
        $response = $this->http()
            ->timeout((int) config('services.quoteparts.create_timeout', 180))
            ->retry(1, 0, throw: false)
            ->post('/api/v1/rfqs', $payload);

        if ($response->status() === 422) {
            throw new RuntimeException(collect($response->json('errors', []))->flatten()->implode(' ') ?: 'QuoteParts не принял запрос.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts rfqs: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 500));
        }

        return $response->json();
    }

    /**
     * Наш ответ поставщику по запросу (обычно на его вопрос): письмо в его переписку.
     *
     * @return array<string, mixed> обновлённый снимок запроса
     */
    /** @param  array{files?: list<array{name:string, mime:string, content:string}>, cc?: list<string>, signature?: ?string}  $extra */
    public function answerSupplier(int $remoteId, string $externalId, string $text, ?string $authorName, array $extra = []): array
    {
        $response = $this->http()->timeout(120)->post('/api/v1/rfqs/'.$remoteId.'/suppliers/'.rawurlencode($externalId).'/answer', [
            'text' => $text,
            'author_name' => $authorName,
        ] + array_filter($extra, fn ($v) => $v !== null && $v !== [] && $v !== ''));

        if (in_array($response->status(), [422, 502], true)) {
            throw new RuntimeException((string) ($response->json('message') ?: collect($response->json('errors', []))->flatten()->implode(' ')) ?: 'QuoteParts не отправил ответ.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts answer: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json();
    }

    /**
     * Повторить запрос молчащему поставщику сейчас — то же напоминание, что QuoteParts шлёт по расписанию.
     *
     * @return array<string, mixed> обновлённый снимок запроса
     */
    public function remindSupplier(int $remoteId, string $externalId): array
    {
        $response = $this->http()->timeout(60)->post('/api/v1/rfqs/'.$remoteId.'/suppliers/'.rawurlencode($externalId).'/remind');
        if ($response->status() === 422) {
            throw new RuntimeException((string) collect($response->json('errors', []))->flatten()->implode(' ') ?: 'QuoteParts не отправил напоминание.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts remind: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json();
    }

    /**
     * Снять позиции с запроса: клиент отказался, предложения больше не нужны. Строки, по которым поставщик ещё не
     * ответил, останавливаются, такие поставщики получают одно письмо «предложение можно не готовить» (QuoteParts
     * RfqWithdrawService). Только кнопкой менеджера.
     *
     * @param  list<string>  $codes  коды позиций (черновые T-…)
     * @return array<string, mixed> снимок запроса + withdrawn, letters, closed
     */
    public function withdrawItems(int $remoteId, array $codes): array
    {
        $response = $this->http()->timeout(90)->post('/api/v1/rfqs/'.$remoteId.'/withdraw', ['codes' => array_values($codes)]);
        if ($response->status() === 422) {
            throw new RuntimeException((string) collect($response->json('errors', []))->flatten()->implode(' ') ?: 'QuoteParts не снял позиции.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts withdraw: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json();
    }

    /**
     * Решение по цене «на проверке» (разбор не уверен): accept — учесть (можно с валютой, «это наша позиция»,
     * артикулом аналога), reject — не учитывать.
     *
     * @param  array{action: string, currency?: ?string, as_item?: bool, part_number?: ?string}  $decision
     * @return array<string, mixed> обновлённый снимок запроса
     */
    public function decideCandidate(int $remoteId, int $candidateId, array $decision): array
    {
        $response = $this->http()->timeout(60)->post('/api/v1/rfqs/'.$remoteId.'/candidates/'.$candidateId, array_filter($decision, fn ($v) => $v !== null && $v !== ''));
        if ($response->status() === 422) {
            throw new RuntimeException((string) collect($response->json('errors', []))->flatten()->implode(' ') ?: 'QuoteParts не принял решение.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts candidate: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json();
    }

    /**
     * Ответ на группу одинаковых вопросов: каждому спросившему — в его переписку, текст по поставщику.
     *
     * @param  list<array{supplier:string, text:string}>  $answers
     * @return array<string, mixed> обновлённый снимок запроса
     */
    /** Закрыть вопросы без ответа (поставщику ничего не уходит): группу или вопросы одного поставщика. */
    public function closeQuestions(int $remoteId, ?int $groupId, ?string $supplier, ?string $authorName): array
    {
        $response = $this->http()->post('/api/v1/rfqs/'.$remoteId.'/questions/close', array_filter([
            'group_id' => $groupId, 'supplier' => $supplier, 'author_name' => $authorName,
        ], fn ($v) => $v !== null));
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts close questions: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json();
    }

    /** @param  array{files?: list<array{name:string, mime:string, content:string}>, signature?: ?string}  $extra */
    public function answerQuestionGroup(int $remoteId, int $groupId, array $answers, ?string $memory, ?string $authorName, array $extra = []): array
    {
        $response = $this->http()->timeout(120)->post('/api/v1/rfqs/'.$remoteId.'/question-groups/'.$groupId.'/answer', [
            'answers' => $answers,
            'memory' => $memory,
            'author_name' => $authorName,
        ] + array_filter($extra, fn ($v) => $v !== null && $v !== [] && $v !== ''));

        if (in_array($response->status(), [422, 502], true)) {
            throw new RuntimeException((string) ($response->json('message') ?: collect($response->json('errors', []))->flatten()->implode(' ')) ?: 'QuoteParts не отправил ответ.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts group answer: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json();
    }

    /**
     * @return array<string, mixed>
     */
    public function rfq(int $remoteId): array
    {
        $response = $this->http()->get('/api/v1/rfqs/'.$remoteId);

        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts rfq '.$remoteId.': HTTP '.$response->status());
        }

        return $response->json();
    }

    /**
     * Обращения к поставщику вне запросов (переписка по темам).
     *
     * @return list<array<string, mixed>>
     */
    public function conversations(string $supplierKey): array
    {
        $response = $this->http()->get('/api/v1/conversations', ['supplier' => $supplierKey]);
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts conversations: HTTP '.$response->status());
        }

        return $response->json('conversations', []);
    }

    /**
     * Письма на support@quoteparts.net: обращения на тему support — от поставщиков и от тех, кого
     * среди поставщиков нет (supplier = null, кто писал — contact_email/contact_name).
     *
     * @return list<array<string, mixed>>
     */
    public function supportConversations(): array
    {
        $response = $this->http()->get('/api/v1/conversations', ['topic' => 'support']);
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts support conversations: HTTP '.$response->status());
        }

        return $response->json('conversations', []);
    }

    /**
     * @param  array<string, mixed>  $fields  supplier, topic, subject, text, author_ref, author_name, external_ref
     * @param  list<array{path:string, name:string}>  $files  локальные файлы
     * @return array<string, mixed>
     */
    public function startConversation(array $fields, array $files = []): array
    {
        return $this->multipart('/api/v1/conversations', $fields, $files, 'conversations');
    }

    /**
     * $letter — ответ из богатого редактора: html (картинки в нём по cid: — inline-файлы с этими именами),
     * cc / bcc — копии и скрытые копии; text тогда — plain-вариант письма.
     *
     * @param  list<array{path:string, name:string}>  $files
     * @param  array{html?:?string, cc?:list<string>, bcc?:list<string>, inline?:list<array{path:string, name:string}>}  $letter
     * @return array<string, mixed>
     */
    public function sendConversationMessage(int $id, string $text, ?string $authorName, array $files = [], array $letter = []): array
    {
        $fields = ['text' => $text, 'author_name' => $authorName, 'html' => $letter['html'] ?? null,
            'cc' => array_values($letter['cc'] ?? []) ?: null, 'bcc' => array_values($letter['bcc'] ?? []) ?: null];

        return $this->multipart('/api/v1/conversations/'.$id.'/messages', $fields, $files, 'conversation message', $letter['inline'] ?? []);
    }

    /** @return array<string, mixed> */
    /** $resolution — почему закрыли (resolved | no_action), $authorName — кто; без них просто «закрыто». */
    public function closeConversation(int $id, ?string $resolution = null, ?string $authorName = null): array
    {
        $response = $this->http()->post('/api/v1/conversations/'.$id.'/close', array_filter(['resolution' => $resolution, 'author_name' => $authorName]));
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts close conversation: HTTP '.$response->status());
        }

        return $response->json();
    }

    /** Вернуть закрытое обращение в работу (отметку поставили по ошибке). */
    public function reopenConversation(int $id): array
    {
        $response = $this->http()->post('/api/v1/conversations/'.$id.'/reopen');
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts reopen conversation: HTTP '.$response->status());
        }

        return $response->json();
    }

    /** Файл сообщения обращения: [содержимое, имя, тип]. @return array{0:string, 1:string, 2:string} */
    public function conversationFile(int $id, int $messageId, int $index): array
    {
        $response = $this->http()->get('/api/v1/conversations/'.$id.'/messages/'.$messageId.'/attachments/'.$index);
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts file: HTTP '.$response->status());
        }
        $name = 'file';
        if (preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";]+)"?/i', (string) $response->header('Content-Disposition'), $m)) {
            $name = rawurldecode($m[1]);
        }

        return [$response->body(), $name, (string) ($response->header('Content-Type') ?: 'application/octet-stream')];
    }

    /**
     * Куда QuoteParts шлёт копии сообщений поставщиков из переписки (ответ на копию уходит поставщику).
     *
     * @param  list<string>  $emails
     * @return list<string>
     */
    public function setConversationMirror(array $emails): array
    {
        $response = $this->http()->put('/api/v1/conversation-mirror', ['emails' => array_values($emails)]);
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts conversation-mirror: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json('emails', []);
    }

    /**
     * Ящик внесистемных поставщиков в QuoteParts (orders@): подключён ли, когда читался, ошибка.
     *
     * @return array{connected: bool, address: ?string, auth: ?string, checked_at: ?string, error: ?string}
     */
    public function offsystemMailbox(): array
    {
        $response = $this->http()->get('/api/v1/mailboxes/offsystem');
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts mailboxes: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json();
    }

    /**
     * Подключить ящик внесистемных поставщиков токенами входа через Яндекс (их получил mzCorp):
     * QuoteParts проверяет вход под этим адресом и дальше сам обновляет токен.
     *
     * @param  array{address:string, access_token:string, refresh_token:string, expires_in:int}  $payload
     * @return array<string, mixed>
     */
    public function connectOffsystemMailbox(array $payload): array
    {
        $response = $this->http()->put('/api/v1/mailboxes/offsystem', $payload);
        if ($response->status() === 422) {
            throw new RuntimeException(collect($response->json('errors', []))->flatten()->implode(' ') ?: 'QuoteParts не принял ящик.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts mailboxes: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json();
    }

    /**
     * Файл письма или вопроса поставщика в переписке по запросу: [содержимое, имя, тип].
     *
     * @return array{0:string, 1:string, 2:string}
     */
    public function rfqFile(int $rfqId, int $messageId, int $index, bool $relay = false): array
    {
        // relay — файл нашего ответа поставщику, иначе — письма поставщика.
        $response = $this->http()->get('/api/v1/rfqs/'.$rfqId.'/messages/'.$messageId.'/files/'.$index, $relay ? ['relay' => 1] : []);
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts request file: HTTP '.$response->status());
        }
        $name = 'file';
        if (preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";]+)"?/i', (string) $response->header('Content-Disposition'), $m)) {
            $name = rawurldecode($m[1]);
        }

        return [$response->body(), $name, (string) ($response->header('Content-Type') ?: 'application/octet-stream')];
    }

    /**
     * Файл, ушедший поставщикам с самим запросом (фото из каталога, загруженное снабженцем).
     *
     * @return array{0:string, 1:string, 2:string} [содержимое, имя, тип]
     */
    public function rfqAttachment(int $rfqId, int $index): array
    {
        $response = $this->http()->get('/api/v1/rfqs/'.$rfqId.'/attachments/'.$index);
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts request attachment: HTTP '.$response->status());
        }
        $name = 'file';
        if (preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";]+)"?/i', (string) $response->header('Content-Disposition'), $m)) {
            $name = rawurldecode($m[1]);
        }

        return [$response->body(), $name, (string) ($response->header('Content-Type') ?: 'application/octet-stream')];
    }

    /** Фото предложения поставщика: [содержимое, тип]. @return array{0:string, 1:string} */
    public function offerPhoto(int $offerId, int $index): array
    {
        $response = $this->http()->get('/api/v1/offers/'.$offerId.'/photos/'.$index);
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts offer photo: HTTP '.$response->status());
        }

        return [$response->body(), (string) ($response->header('Content-Type') ?: 'application/octet-stream')];
    }

    /**
     * Офферы поставщиков, изменившиеся с момента $since (null — все).
     *
     * @return list<array<string, mixed>>
     */
    public function offers(?string $since = null): array
    {
        $response = $this->http()->get('/api/v1/offers', array_filter(['since' => $since]));
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts offers: HTTP '.$response->status());
        }

        return $response->json('offers', []);
    }

    /**
     * Отметки поставщиков «не сможем предложить» (в силе и снятые), изменённые с момента $since.
     *
     * @return list<array<string, mixed>>
     */
    public function itemDeclines(?string $since = null): array
    {
        $response = $this->http()->get('/api/v1/item-declines', array_filter(['since' => $since]));
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts item declines: HTTP '.$response->status());
        }

        return $response->json('declines', []);
    }

    /**
     * Письма, которые QuoteParts не привязал к запросу сам («Не разобрано», 12.11.2026): отправитель, тема,
     * начало текста, поставщики отправителя, метки [QP-…] из темы, вложения.
     *
     * @return list<array<string, mixed>>
     */
    public function inboundLetters(): array
    {
        $response = $this->http()->get('/api/v1/inbound-letters');
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts inbound letters: HTTP '.$response->status());
        }

        return $response->json('letters', []);
    }

    /** Письмо целиком (text). @return array<string, mixed> */
    public function inboundLetter(int $id): array
    {
        $response = $this->http()->get('/api/v1/inbound-letters/'.$id);
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts inbound letter: HTTP '.$response->status());
        }

        return $response->json();
    }

    /** Вложение письма: [содержимое, имя, тип]. @return array{0:string, 1:string, 2:string} */
    public function inboundLetterFile(int $id, int $index): array
    {
        $response = $this->http()->get('/api/v1/inbound-letters/'.$id.'/attachments/'.$index);
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts inbound letter file: HTTP '.$response->status());
        }
        $name = 'file';
        if (preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";]+)"?/i', (string) $response->header('Content-Disposition'), $m)) {
            $name = rawurldecode($m[1]);
        }

        return [$response->body(), $name, (string) ($response->header('Content-Type') ?: 'application/octet-stream')];
    }

    /** Привязать письмо к поставщику запроса: дальше QuoteParts разбирает его как обычный ответ. @return array<string, mixed> */
    public function assignInboundLetter(int $id, int $rfqRemoteId, string $supplierKey): array
    {
        $response = $this->http()->post('/api/v1/inbound-letters/'.$id.'/assign', ['rfq_id' => $rfqRemoteId, 'supplier' => $supplierKey]);
        if ($response->status() === 422) {
            throw new RuntimeException(collect($response->json('errors', []))->flatten()->implode(' ') ?: 'QuoteParts не принял привязку.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts assign letter: HTTP '.$response->status());
        }

        return $response->json();
    }

    /** @return array<string, mixed> */
    public function ignoreInboundLetter(int $id): array
    {
        $response = $this->http()->post('/api/v1/inbound-letters/'.$id.'/ignore');
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts ignore letter: HTTP '.$response->status());
        }

        return $response->json();
    }

    /** @return list<array<string, mixed>> */
    public function priceLists(): array
    {
        $response = $this->http()->get('/api/v1/price-lists');
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts price lists: HTTP '.$response->status());
        }

        return $response->json('price_lists', []);
    }

    /** @return array<string, mixed> */
    public function priceList(int $id, ?string $status = null): array
    {
        $response = $this->http()->get('/api/v1/price-lists/'.$id, array_filter(['status' => $status]));
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts price list: HTTP '.$response->status());
        }

        return $response->json();
    }

    /** @return array<string, mixed> */
    public function acceptPriceListRow(int $id, int $rowId, ?string $code): array
    {
        $response = $this->http()->post('/api/v1/price-lists/'.$id.'/rows/'.$rowId.'/accept', array_filter(['code' => $code]));
        if ($response->status() === 422) {
            throw new RuntimeException(collect($response->json('errors', []))->flatten()->implode(' ') ?: 'QuoteParts не принял строку.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts accept row: HTTP '.$response->status());
        }

        return $response->json();
    }

    /** @return array<string, mixed> */
    public function rejectPriceListRow(int $id, int $rowId): array
    {
        $response = $this->http()->post('/api/v1/price-lists/'.$id.'/rows/'.$rowId.'/reject');
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts reject row: HTTP '.$response->status());
        }

        return $response->json();
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  list<array{path:string, name:string}>  $files
     * @return array<string, mixed>
     */
    /** @param  list<array{path:string, name:string}>  $inline  картинки в тексте письма (поле inline[]) */
    private function multipart(string $url, array $fields, array $files, string $what, array $inline = []): array
    {
        $request = $this->http();
        foreach ($files as $file) {
            $request = $request->attach('files[]', (string) file_get_contents($file['path']), $file['name']);
        }
        foreach ($inline as $file) {
            $request = $request->attach('inline[]', (string) file_get_contents($file['path']), $file['name']);
        }
        $fields = array_filter($fields, fn ($v) => $v !== null);
        // С файлами запрос уходит multipart: список — отдельными полями cc[0], cc[1]… (без файлов — JSON как есть).
        if ($files !== [] || $inline !== []) {
            foreach ($fields as $key => $value) {
                if (is_array($value)) {
                    unset($fields[$key]);
                    foreach (array_values($value) as $i => $item) {
                        $fields[$key.'['.$i.']'] = $item;
                    }
                }
            }
        }
        $response = $request->post($url, $fields);

        if ($response->status() === 422) {
            throw new RuntimeException(collect($response->json('errors', []))->flatten()->implode(' ') ?: 'QuoteParts не принял '.$what.'.');
        }
        if ($response->status() === 502 && $response->json('message')) {
            throw new RuntimeException((string) $response->json('message'));
        }
        if (! $response->successful()) {
            throw new RuntimeException('QuoteParts '.$what.': HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }

        return $response->json();
    }

    private function http(): PendingRequest
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('QuoteParts не настроен: нет QUOTEPARTS_API_TOKEN.');
        }

        return Http::baseUrl(rtrim((string) config('services.quoteparts.url'), '/'))
            ->withToken((string) config('services.quoteparts.token'))
            ->acceptJson()
            ->timeout((int) config('services.quoteparts.timeout', 30))
            ->retry(2, 1000, throw: false);
    }
}
