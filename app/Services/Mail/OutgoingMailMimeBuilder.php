<?php

namespace App\Services\Mail;

use App\Models\EmailMessage;
use App\Models\Mailbox;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email as SymfonyEmail;

/**
 * Сборка Symfony Email из EmailMessage-draft (Phase 1.9).
 *
 * - Заголовки In-Reply-To / References + наши кастомные.
 * - Message-ID генерируем явно, сохраняем в EmailMessage для дедупа при
 *   Sent-sync (см. MessagePersister обновление в Commit 4).
 * - Attachments читаются стримом из storage (не грузим в память целиком).
 *
 * Финальный body клиенту строится **здесь**:
 *   <user text → HTML> + <signature> + <quoted original>.
 *
 * В draft.body_plain/body_html лежит ТОЛЬКО то, что менеджер ввёл в textarea.
 * Подпись и quote клеятся при build, чтобы менеджер видел в форме чистый
 * текст, а не сырой HTML.
 */
class OutgoingMailMimeBuilder
{
    /** CID логотипа в подписи; клиент цитирует его в ответах — разбор позиций его пропускает. */
    public const LOGO_CID = 'mylift-logo';

    public function __construct(
        private readonly MailQuoteBuilder $quoteBuilder,
        private readonly EmailSignatureService $signatureService,
        private readonly \App\Services\Marketing\MarketingBlockService $marketing,
        private readonly OutboundHtmlPostProcessor $postProcessor = new OutboundHtmlPostProcessor(),
    ) {
    }

    /** detected_artifacts драфта: body_html — готовая вёрстка, без email-safe правки. */
    public const ARTIFACT_HTML_VERBATIM = 'html_verbatim';

    /**
     * Сгенерировать Message-ID, который и пойдёт в MIME, и сохранится в
     * email_messages.message_id (нужно вызвать ДО build()).
     */
    public function generateMessageId(): string
    {
        return Str::uuid()->toString() . '@mzcorp.ru';
    }

    /**
     * Финальный body, который реально уйдёт клиенту и сохранится в треде.
     * Используется и при send (build), и при пост-send update'е draft'а
     * (чтобы в треде CRM показывалось то же, что увидит клиент).
     *
     * @return array{html: string, plain: string}
     */
    public function composeFinalBody(EmailMessage $draft): array
    {
        $userText = (string) ($draft->body_plain ?? '');

        $author = $draft->draft_author_user_id
            ? User::find($draft->draft_author_user_id)
            : null;
        $signature = $this->formatSignature($this->signatureAuthor($draft, $author));

        $quote = ['html' => '', 'plain' => ''];
        if ($draft->in_reply_to) {
            $replyTo = EmailMessage::query()
                ->where('message_id', $draft->in_reply_to)
                ->where('is_draft', false)
                ->first();
            if ($replyTo) {
                $quote = $this->quoteBuilder->build($replyTo);
            }
        }

        // Footer с internal_code — safety net для linker'а (Level 3 +
        // matchBySubjectCode): если клиент уберёт `[M-2026-NNNN]` из subject
        // или Outlook потеряет In-Reply-To при ответе, код останется в теле,
        // и InboundReplyLinker сматчит обратно к нужной Request.
        $footer = $this->buildRequestCodeFooter($draft);

        // HTML-часть письма. Авто-уведомления (ClientNotificationService)
        // кладут в body_html уже отрендеренный из Markdown HTML — берём его
        // как есть (иначе plainToHtml покажет клиенту сырой `**…**`). Ручной
        // reply менеджера хранит body_html='' → собираем из plain. В обоих
        // случаях ниже доклеиваются ОБЩИЕ подпись + футер + цитата, поэтому
        // авто-уведомление выглядит как обычное письмо в треде, с подписью
        // и цитатой оригинала (без отдельной «карточки»-обёртки).
        // Email-safe inline-стили (рамки таблиц, max-width картинок) — ТОЛЬКО
        // для текста менеджера из редактора. Подпись, реклама, футер и цитата
        // свёрстаны сами и трогать их нельзя (кейс 2026-09-07: таблица
        // телефонов в подписи получила рамки ячеек).
        // Готовая вёрстка (пресс-релиз редакциям) уходит как есть: emailSafe
        // дорисовал бы рамки её табличной раскладке.
        $prerenderedHtml = trim((string) ($draft->body_html ?? ''));
        $verbatim = (bool) data_get($draft->detected_artifacts, self::ARTIFACT_HTML_VERBATIM, false);
        $userHtml = $prerenderedHtml !== ''
            ? ($verbatim ? (string) $draft->body_html : $this->postProcessor->emailSafe((string) $draft->body_html))
            : $this->plainToHtml($userText);

        // Рекламный блок над или под подписью (глобальная настройка
        // marketing.block_position; только письма клиентам — исключения
        // поставщиков/внутренних решает MarketingBlockService). Выбор случайный,
        // но один на письмо: id фиксируется в detected_artifacts драфта.
        $promo = $this->resolvePromo($draft);
        $promoAbove = $promo['html'] !== '' && $this->marketing->isAboveSignature();
        $promoPlain = $promo['plain'] !== '' ? $promo['plain'] : '';
        $promoHtml = $promo['html'] !== '' ? $promo['html'] : '';

        $plain = $userText
            . ($promoAbove ? $promoPlain . "\n" : '')
            . ($signature['plain'] !== '' ? "\n" . $signature['plain'] : '')
            . ($promoAbove ? '' : $promoPlain)
            . ($footer['plain'] !== '' ? "\n\n" . $footer['plain'] : '')
            . ($quote['plain'] !== '' ? "\n\n" . $quote['plain'] : '');

        $html = $userHtml
            . ($promoAbove ? $promoHtml : '')
            . ($signature['html'] !== '' ? $signature['html'] : '')
            . ($promoAbove ? '' : $promoHtml)
            . ($footer['html'] !== '' ? $footer['html'] : '')
            . ($quote['html'] !== '' ? $quote['html'] : '');

        return ['html' => $html, 'plain' => $plain];
    }

    /**
     * Рекламный блок для драфта. Fail-soft: сбой маркетинга не должен
     * ронять отправку письма клиенту.
     *
     * @return array{html: string, plain: string, image_url: ?string, image_path: ?string}
     */
    private function resolvePromo(EmailMessage $draft): array
    {
        try {
            $promo = $this->marketing->resolveForDraft($draft);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('OutgoingMailMimeBuilder: marketing block failed (non-fatal)', [
                'draft_id' => $draft->id,
                'error' => $e->getMessage(),
            ]);
            $promo = null;
        }

        return $promo ?? ['html' => '', 'plain' => '', 'image_url' => null, 'image_path' => null];
    }

    /**
     * Невзрачный footer с № заявки. Клиент видит мелкий «—\n№ заявки:
     * M-2026-NNNN» в конце письма; для нас это надёжный матчер на случай
     * сломанных headers / удалённого префикса в subject.
     *
     * @return array{html: string, plain: string}
     */
    private function buildRequestCodeFooter(EmailMessage $draft): array
    {
        if (! $draft->related_request_id) {
            return ['html' => '', 'plain' => ''];
        }
        $request = \App\Models\Request::query()->find($draft->related_request_id, ['internal_code']);
        if (! $request || ! $request->internal_code) {
            return ['html' => '', 'plain' => ''];
        }

        $code = $request->internal_code;
        $plain = "—\n№ заявки: {$code}";
        $html = '<div style="margin-top:18px;color:#94a3b8;font-size:12px;font-family:Arial,sans-serif">'
            . '— <br>№ заявки: <span style="font-family:monospace">' . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '</span>'
            . '</div>';

        return ['html' => $html, 'plain' => $plain];
    }

    public function build(EmailMessage $draft, Mailbox $fromMailbox): SymfonyEmail
    {
        $email = new SymfonyEmail();

        $fromName = $draft->from_name ?: $fromMailbox->name ?: '';
        $email->from(new Address($fromMailbox->email, $fromName));

        foreach ((array) ($draft->to_recipients ?? []) as $rcpt) {
            $email->addTo($this->toAddress($rcpt));
        }
        foreach ((array) ($draft->cc_recipients ?? []) as $rcpt) {
            $email->addCc($this->toAddress($rcpt));
        }
        // Скрытая копия: адресаты попадают в SMTP-конверт, а заголовок Bcc
        // Symfony Mime сам убирает из отправляемого письма (Message::getPreparedHeaders).
        foreach ((array) ($draft->bcc_recipients ?? []) as $rcpt) {
            $email->addBcc($this->toAddress($rcpt));
        }

        $email->subject((string) ($draft->subject ?: ''));

        $finalBody = $this->composeFinalBody($draft);
        if ($finalBody['plain'] !== '') {
            $email->text($finalBody['plain']);
        }
        // Картинки из редактора: ссылки на inline-роут → cid:, файлы — inline-
        // части MIME (multipart/related). Неиспользуемые inline-вложения
        // черновика (картинку вставили и удалили) в письмо не попадают.
        $usedCids = [];
        if ($finalBody['html'] !== '') {
            $html = $this->embedSignatureLogo($email, $finalBody['html']);
            $html = $this->embedPromoImage($email, $html, $draft);
            $cidified = $this->postProcessor->cidify($html, (int) $draft->id);
            $usedCids = $cidified['cids'];
            $email->html($cidified['html']);
        }

        // Threading headers (RFC 5322 §3.6.4).
        //
        // Санитизация ОБЯЗАТЕЛЬНА: некоторые клиенты (mail.ru) разделяют
        // References запятыми, а не пробелами — при IMAP-парсинге токены
        // сохраняются с хвостовой запятой, а одиночная ',' становится
        // отдельным «ID». Symfony Address тогда роняет весь send:
        // «Email "," does not comply with addr-spec» (кейс 2026-07-09,
        // mailbox 13 — менеджер не мог ответить, revival_offer падал).
        $headers = $email->getHeaders();
        $inReplyTo = $this->sanitizeMessageIds([(string) $draft->in_reply_to]);
        if ($inReplyTo !== []) {
            $headers->addIdHeader('In-Reply-To', $inReplyTo[0]);
        }
        $refs = $this->sanitizeMessageIds((array) ($draft->references_header ?? []));
        if ($refs !== []) {
            // Symfony addIdHeader умеет принимать массив.
            $headers->addIdHeader('References', $refs);
        }

        // Message-ID: используем уже сохранённый в draft (если он не draft.*
        // временный) либо генерим новый. Sender проставит его в БД до send.
        $messageId = $draft->message_id;
        if (! $messageId || str_starts_with($messageId, 'draft.')) {
            $messageId = $this->generateMessageId();
        }
        $headers->addIdHeader('Message-ID', $messageId);

        // Анти-loop маркеры для нашего же Sent-sync (Commit 4 — дедуп
        // по этому заголовку перед созданием новой EmailMessage). НЕ
        // X-MyLift-Forwarded, чтобы MailRouter::isLoopMessage не дропнул.
        $headers->addTextHeader('X-MyLift-Reply', '1');
        $authorId = (string) ($draft->headers['X-MyLift-Author-User-Id'] ?? '');
        if ($authorId !== '') {
            $headers->addTextHeader('X-MyLift-Author-User-Id', $authorId);
        }

        // Attachments: inline-картинки тела (is_inline + content_id, на которые
        // ссылается HTML) — embed по cid; остальные — обычные вложения.
        foreach ($draft->attachments as $attachment) {
            $diskPath = Storage::disk($attachment->disk)->path($attachment->file_path);
            $cid = trim((string) ($attachment->content_id ?? ''), "<> \t");
            if ($attachment->is_inline && $cid !== '') {
                if (in_array($cid, $usedCids, true)) {
                    $email->embedFromPath($diskPath, $cid, $attachment->mime_type ?: null);
                }

                continue;
            }
            $email->addPart(new \Symfony\Component\Mime\Part\DataPart(
                new \Symfony\Component\Mime\Part\File($diskPath),
                $attachment->filename,
                $attachment->mime_type ?: 'application/octet-stream',
            ));
        }

        return $email;
    }

    /**
     * Inline-логотип подписи как CID-вложение (multipart/related).
     *
     * EmailSignatureService рендерит <img src="<http-url>"> — это нужно для
     * CRM-превью в браузере. В реальном письме заменяем src на cid:-ссылку и
     * встраиваем PNG inline-вложением: Gmail вырезает data:image base64, а
     * внешние http-картинки часть клиентов прячет до «показать изображения».
     * CID показывается inline везде без оговорок.
     *
     * Если файла лого нет — оставляем http-src как fallback (Gmail подгрузит
     * через свой image-proxy).
     */
    private function embedSignatureLogo(SymfonyEmail $email, string $html): string
    {
        $logoUrl = $this->signatureService->logoPublicUrl();
        $logoPath = $this->signatureService->logoLocalPath();

        if ($logoUrl === '' || $logoPath === null) {
            return $html;
        }
        // В html src проходит через htmlspecialchars; для нашего URL спецсимволов
        // нет, поэтому строковое совпадение надёжно. Если src не найден —
        // подпись legacy/без лого, встраивать нечего.
        if (! str_contains($html, $logoUrl)) {
            return $html;
        }

        $cid = self::LOGO_CID;
        $email->embedFromPath($logoPath, $cid);

        return str_replace($logoUrl, 'cid:'.$cid, $html);
    }

    /**
     * Inline-картинка рекламного блока как CID-вложение — по тем же причинам,
     * что и логотип (Gmail режет data:, внешние http-картинки прячутся до
     * «показать изображения»). В html src экранирован htmlspecialchars, поэтому
     * ищем и сырой URL, и экранированный. Нет файла — оставляем http-src
     * (роут за auth: в треде CRM покажется, в почте клиента — как «картинка
     * не загружена»; блок при этом остаётся читаемым текстом).
     */
    private function embedPromoImage(SymfonyEmail $email, string $html, EmailMessage $draft): string
    {
        $promo = $this->resolvePromo($draft);
        $url = $promo['image_url'];
        $path = $promo['image_path'];
        if ($url === null || $path === null || ! is_file($path) || ! is_readable($path)) {
            return $html;
        }
        $needles = array_unique([$url, htmlspecialchars($url, ENT_QUOTES, 'UTF-8')]);
        $found = false;
        foreach ($needles as $n) {
            if (str_contains($html, $n)) {
                $found = true;
                break;
            }
        }
        if (! $found) {
            return $html;
        }

        $cid = \App\Services\Marketing\MarketingBlockService::IMAGE_CID;
        $email->embedFromPath($path, $cid);

        return str_replace($needles, 'cid:'.$cid, $html);
    }

    /**
     * Plain user text → безопасный HTML. Двойной перенос → <p>, одиночный → <br>.
     * Не верим HTML-разметке в input'е менеджера — пропускаем через
     * htmlspecialchars (XSS guard в случае если в textarea вставили <script>).
     */
    private function plainToHtml(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        $paragraphs = preg_split('/\r?\n\s*\r?\n/', $text) ?: [];
        $out = [];
        foreach ($paragraphs as $p) {
            $escaped = htmlspecialchars($p, ENT_QUOTES, 'UTF-8');
            $escaped = nl2br($escaped);
            $out[] = '<p>' . $escaped . '</p>';
        }
        return implode("\n", $out);
    }

    /**
     * 2026-05-21: подпись теперь рендерится EmailSignatureService —
     * шаблонизированная версия с общей частью (компания, ЭДО, info@,
     * websites) из config('services.company.signature') и персональной
     * (User.name, name_en, email, phone_extension, mobile_phone).
     * Legacy User.email_signature (free-text) если заполнен — берётся
     * как override без шаблона.
     *
     * @return array{html: string, plain: string}
     */
    private function formatSignature(?User $author): array
    {
        return $this->signatureService->render($author);
    }

    /**
     * Чьё имя в подписи. Письма из ящика маркетинга (пресс-релизы, ответы
     * редакциям) подписаны пресс-службой с адресом этого ящика, а не тем, кто
     * нажал «Отправить»: у админа в профиле служебное имя и личная почта.
     */
    private function signatureAuthor(EmailMessage $draft, ?User $author): ?User
    {
        $mailbox = $draft->mailbox;
        if ($mailbox === null || ! $mailbox->isMarketingMailbox()) {
            return $author;
        }

        return (new User())->forceFill([
            'name' => (string) config('services.marketing.press.signature_name'),
            'name_en' => (string) config('services.marketing.press.signature_name_en'),
            'email' => (string) $mailbox->email,
        ]);
    }

    /**
     * Очистить список Message-ID для In-Reply-To/References: срезать
     * угловые скобки, запятые/точки с запятой по краям, выбросить пустые
     * и явный мусор (без '@' или с пробелами) — Symfony валидирует каждый
     * ID как addr-spec и один битый токен роняет всю отправку.
     *
     * @param  array<int, string>  $ids
     * @return list<string>
     */
    private function sanitizeMessageIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $id = trim((string) $id, " \t\r\n<>,;");
            // Ровно один «@»: склейка нескольких Message-ID (разбор References
            // без пробелов, 12.10.2026) иначе роняет сборку письма в Symfony.
            if ($id === '' || substr_count($id, '@') !== 1 || preg_match('/[\s<>]/', $id)) {
                continue;
            }
            // Пустая часть до/после «@» (minudo.ru шлёт Message-ID «uuid@»,
            // 12.10.2026) и прочее, что Symfony не примет как addr-spec:
            // проверяем тем же Address, что и IdentificationHeader, и
            // выбрасываем только этот ID — тред держится на остальных.
            [$local, $domain] = explode('@', $id);
            if ($local === '' || $domain === '') {
                continue;
            }
            try {
                new Address($id);
            } catch (\Throwable) {
                continue;
            }
            $out[] = $id;
        }

        return array_values(array_unique($out));
    }

    /**
     * @param  array{email: string, name?: string}|string  $rcpt
     */
    private function toAddress(mixed $rcpt): Address
    {
        if (is_string($rcpt)) {
            return new Address($rcpt);
        }
        $email = (string) ($rcpt['email'] ?? '');
        $name = (string) ($rcpt['name'] ?? '');

        return $name !== '' ? new Address($email, $name) : new Address($email);
    }
}
