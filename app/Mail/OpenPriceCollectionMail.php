<?php

namespace App\Mail;

use App\Models\Request;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Менеджеру: заявка закрыта, а поставщики ещё готовят цены по новой номенклатуре (OpenPriceCollection). Остановить —
 * кнопкой во вкладке «Поставщики» заявки. Письмом, а не «колокольчиком» (владелец продукта, 09.12.2026: «колокольчик
 * ненадёжно»). Шлётся через SystemNotificationMailer.
 */
class OpenPriceCollectionMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param  list<array{item: string, suppliers: list<string>, via: string}>  $rows */
    public function __construct(public Request $request, public array $rows) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'MyLift · '.$this->request->internal_code.' закрыта, а поставщики ещё готовят цены');
    }

    public function content(): Content
    {
        $button = 'display:inline-block;text-decoration:none;padding:9px 16px;border-radius:6px;font-weight:600;background:#D32027;color:#fff';
        $url = route('requests.show', ['request' => $this->request->id]).'?tab=suppliers';
        $li = implode('', array_map(fn ($r) => '<li style="margin:4px 0"><b>'.e($r['item']).'</b> — '.e(implode(', ', $r['suppliers']) ?: 'поставщики').' <span style="color:#6b7280">('.e($r['via']).')</span></li>', $this->rows));
        $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1f2937;line-height:1.5">'
            .'<p>Заявка <b>'.e((string) $this->request->internal_code).'</b> закрыта, а сбор цен по новым позициям ещё идёт — поставщики готовят предложения и получают от нас напоминания:</p>'
            .'<ul style="margin:8px 0 12px;padding-left:20px">'.$li.'</ul>'
            .'<p>Если предложения больше не нужны, остановите сбор: поставщики, которые ещё не ответили, получат короткое письмо «позиция снята, предложение можно не готовить», напоминания прекратятся.</p>'
            .'<p style="margin:14px 0"><a href="'.e($url).'" style="'.$button.'">Открыть заявку → «Поставщики»</a></p>'
            .'<p style="color:#6b7280;font-size:12px">Позиции каталога сюда не входят — их цены нужны для каталога и без заявки.</p>'
            .'</div>';

        return new Content(htmlString: $html);
    }
}
