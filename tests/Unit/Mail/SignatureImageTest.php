<?php

namespace Tests\Unit\Mail;

use App\Models\EmailAttachment;
use Tests\TestCase;

/** Картинки подписи — не фото клиента (MZ2026-03752: фото отправителя, иконки «сайт» и «почта»). */
class SignatureImageTest extends TestCase
{
    private function att(string $name, int $kb, bool $inline = false, ?string $cid = '<x@y>', string $mime = 'image/png'): object
    {
        return (object) ['filename' => $name, 'mime_type' => $mime, 'size_bytes' => $kb * 1024, 'is_inline' => $inline, 'content_id' => $cid];
    }

    public function test_small_embedded_images_with_signature_names_are_the_signature(): void
    {
        $this->assertTrue(EmailAttachment::isSignatureImage($this->att('image001.png', 27)));
        $this->assertTrue(EmailAttachment::isSignatureImage($this->att('image003.png', 3)));
        $this->assertTrue(EmailAttachment::isSignatureImage($this->att('mailrusigimg_lyjOX3jY.PNG', 49, true, null)));
        $this->assertTrue(EmailAttachment::isSignatureImage($this->att('anything.png', 5)));
    }

    public function test_photos_and_screenshots_stay(): void
    {
        $this->assertFalse(EmailAttachment::isSignatureImage($this->att('image001.jpg', 180)));          // фото, вставленное в текст
        $this->assertFalse(EmailAttachment::isSignatureImage($this->att('Снимок экрана — 2026-11-17 в 12.50.21.png', 33)));
        $this->assertFalse(EmailAttachment::isSignatureImage($this->att('B07DFBFF-3022-4792-BAE3-2C60470F0223.WEBP', 47, false, '<a@b>', 'image/webp')));
        $this->assertFalse(EmailAttachment::isSignatureImage($this->att('IMG_2031.jpg', 20, false, null)));  // обычное вложение
        $this->assertFalse(EmailAttachment::isSignatureImage($this->att('Счет.pdf', 20, false, '<a@b>', 'application/pdf')));
    }
}
