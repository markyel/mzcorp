<?php

namespace Tests\Unit\Mail;

use App\Models\EmailAttachment;
use App\Services\Mail\NestedAttachmentUnpacker;
use Tests\TestCase;

/** Какие вложения раскрываем перед разбором позиций; .rar — с 17.12.2026 (MZ2026-05923, 13 фото в Pictures.rar). */
class NestedAttachmentKindTest extends TestCase
{
    public function test_container_kinds(): void
    {
        $kind = fn (string $name, string $mime = 'application/octet-stream') => app(NestedAttachmentUnpacker::class)
            ->containerKind((new EmailAttachment)->forceFill(['filename' => $name, 'mime_type' => $mime]));

        $this->assertSame('rar', $kind('Pictures.RAR'));
        $this->assertSame('rar', $kind('без имени', 'application/x-rar'));
        $this->assertSame('zip', $kind('фото.zip'));
        $this->assertSame('eml', $kind('Фото от Павла.eml'));
        $this->assertNull($kind('фото.jpg', 'image/jpeg'));
    }
}
