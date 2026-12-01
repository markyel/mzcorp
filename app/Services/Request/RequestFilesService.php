<?php

namespace App\Services\Request;

use App\Enums\EmailCategory;
use App\Models\EmailAttachment;
use App\Models\EmailMessage;
use App\Models\Mailbox;
use App\Models\OutboundQuote;
use App\Models\Request;
use App\Models\User;
use App\Services\Mail\SupplierCcInboxService;
use App\Services\RequestItemParsingService;
use Illuminate\Support\Str;

/**
 * Файлы заявки для «Моего плана»: вложения клиентской переписки (как вкладка «Файлы» карточки — без переписки с
 * поставщиками и чужих черновиков) и PDF наших КП и счетов. Наш логотип и баннер из подписи — не файлы заявки.
 */
class RequestFilesService
{
    /**
     * @return list<array{id: int, name: string, mime: ?string, at: ?string, preview: string, download: string, image: bool, pdf: bool, doc: ?string}>
     */
    public function forRequest(Request $r, User $viewer): array
    {
        $cc = Mailbox::query()->whereRaw('LOWER(email) = ?', [app(SupplierCcInboxService::class)->inboxEmail()])->pluck('id')->all() ?: [0];
        $messages = EmailMessage::query()
            ->withoutRawSource()
            ->where('related_request_id', $r->id)
            ->whereNull('supplier_inquiry_id')
            ->where(fn ($q) => $q->whereNull('category')->orWhere('category', '!=', EmailCategory::SupplierReply->value))
            ->whereNotIn('mailbox_id', $cc)
            ->visibleTo($viewer)
            ->with('attachments:id,email_message_id,filename,size_bytes,mime_type,content_id,is_inline')
            ->orderByRaw('sent_at IS NULL, sent_at ASC')
            ->get();
        $docs = OutboundQuote::query()->where('request_id', $r->id)->where('status', OutboundQuote::STATUS_MATCHED)->whereNotNull('email_attachment_id')
            ->get(['id', 'email_attachment_id', 'document_type', 'document_number'])->keyBy('email_attachment_id');

        $atts = EmailMessage::dropDuplicateCopies($messages)
            ->flatMap(fn (EmailMessage $m) => $m->attachments->map(fn ($a) => [$a, $m->sent_at]))
            ->reject(fn ($x) => RequestItemParsingService::isOwnEmbeddedImage($x[0]) || EmailAttachment::isSignatureImage($x[0]));
        // PDF КП, ушедший письмом без связи с заявкой, — тоже файл заявки (как во вкладке «Файлы»).
        $have = $atts->map(fn ($x) => $x[0]->id)->all();
        $extra = EmailAttachment::query()->whereIn('id', $docs->keys()->diff($have))->with('emailMessage:id,sent_at')
            ->get(['id', 'email_message_id', 'filename', 'size_bytes', 'mime_type', 'content_id', 'is_inline'])
            ->map(fn ($a) => [$a, $a->emailMessage?->sent_at]);

        return $atts->concat($extra)->unique(fn ($x) => $x[0]->id)->values()->map(function ($x) use ($docs) {
            [$a, $at] = $x;
            $mime = strtolower((string) $a->mime_type);
            $ext = strtolower(Str::afterLast((string) $a->filename, '.'));
            $doc = $docs->get($a->id);

            return [
                'id' => (int) $a->id,
                'name' => (string) ($a->filename ?: 'Без имени'),
                'mime' => $a->mime_type,
                'at' => $at?->format('d.m.y H:i'),
                'preview' => route('attachments.preview', $a),
                'download' => route('attachments.download', $a),
                'image' => (str_starts_with($mime, 'image/') && $mime !== 'image/svg+xml') || in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true),
                'pdf' => str_contains($mime, 'pdf') || $ext === 'pdf',
                'doc' => $doc ? (str_contains((string) $doc->getRawOriginal('document_type'), 'invoice') ? 'Счёт' : 'КП').($doc->document_number ? ' №'.$doc->document_number : '') : null,
            ];
        })->all();
    }
}
