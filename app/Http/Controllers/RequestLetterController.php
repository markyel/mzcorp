<?php

namespace App\Http\Controllers;

use App\Enums\EmailCategory;
use App\Livewire\Concerns\RendersEmailBody;
use App\Models\EmailMessage;
use App\Models\Request;
use Illuminate\Http\Request as HttpRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * Тело письма из переписки заявки — документ для iframe карточки (partials/email-body).
 *
 * Раньше тела вшивались в саму страницу (srcdoc): переписка в 23 письма весила 6 МБ и уходила браузеру при открытии
 * карточки и заново при каждом клике в ней (24.12.2026, заявка 25341). Отдельным адресом письмо грузится, когда до
 * него дошли, и второй раз берётся из кэша браузера.
 */
class RequestLetterController extends Controller
{
    use RendersEmailBody;

    /**
     * Письмо — чужой HTML на нашем домене: без sandbox в заголовке открытый напрямую адрес выполнил бы скрипты письма.
     * Разрешения те же, что у iframe.
     */
    private const CSP = "sandbox allow-same-origin allow-popups allow-popups-to-escape-sandbox; script-src 'none'; object-src 'none'; frame-ancestors 'self'";

    public function show(HttpRequest $http, Request $request, int $letter): Response
    {
        $user = $http->user();
        abort_unless($request->isViewableBy($user), 403);

        // Только письма этой карточки: привязанные к заявке и письмо-основание (у наследника оно в треде родителя).
        // Переписка с поставщиками — во вкладке «Поставщики», здесь её нет (Detail::mount).
        $email = EmailMessage::query()
            ->withoutRawSource()
            ->visibleTo($user)
            ->whereKey($letter)
            ->where(fn ($q) => $q->where('related_request_id', $request->id)
                ->when($request->email_message_id, fn ($w) => $w->orWhere('id', $request->email_message_id)))
            ->whereNull('supplier_inquiry_id')
            ->where(fn ($q) => $q->whereNull('category')->orWhere('category', '!=', EmailCategory::SupplierReply->value))
            ->with('attachments:id,email_message_id,content_id')
            ->first();
        $html = $email ? $this->bodyHtmlFor($email) : null;
        abort_if($html === null, 404);

        // srcdoc браузер всегда показывает в стандартном режиме; письма без DOCTYPE (или со старым) отдельным
        // документом попали бы в режим совместимости и выглядели иначе.
        $html = '<!DOCTYPE html>'.preg_replace('/<!DOCTYPE[^>]*>/i', '', $html, 1);

        $response = response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
        ]);
        // Версия письма — в адресе (?v=), поэтому кэш не покажет старый текст.
        $response->setPrivate()->setMaxAge($http->query('v') ? 86400 : 0);

        return $response;
    }
}
