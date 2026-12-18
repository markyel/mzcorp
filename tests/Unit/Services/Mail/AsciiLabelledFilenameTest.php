<?php

namespace Tests\Unit\Services\Mail;

use App\Services\Mail\MessagePersister;
use PHPUnit\Framework\TestCase;

/**
 * Имя вложения, помеченное US-ASCII, а внутри — UTF-8.
 *
 * Кейс MZ2026-06137 (18.12.2026): клиент с yandex.ru прислал фото
 * «=?US-ASCII?B?0J/Qu9Cw0YLQsC5qcGc=?=» (= «Плата.jpg»). iconv и mbstring
 * честно читали ASCII и меняли каждую русскую букву на «?» — в базу и в
 * интерфейс уходило «?????.jpg».
 */
class AsciiLabelledFilenameTest extends TestCase
{
    public function test_utf8_bytes_under_an_ascii_label_are_kept(): void
    {
        $persister = new MessagePersister;

        $this->assertSame('Плата.jpg', $persister->decodeMimeHeader('=?US-ASCII?B?0J/Qu9Cw0YLQsC5qcGc=?='));
        $this->assertSame('Пускатель 2.jpg', $persister->decodeMimeHeader('=?US-ASCII?B?0J/Rg9GB0LrQsNGC0LXQu9GMIDIuanBn?='));
        $this->assertSame('Плата обратка.jpg', $persister->decodeMimeHeader('=?us-ascii?B?0J/Qu9Cw0YLQsCDQvtCx0YDQsNGC0LrQsC5qcGc=?='));
    }

    public function test_plain_ascii_and_utf8_names_are_unchanged(): void
    {
        $persister = new MessagePersister;

        $this->assertSame('report.pdf', $persister->decodeMimeHeader('=?US-ASCII?B?cmVwb3J0LnBkZg==?='));
        $this->assertSame('Плата.jpg', $persister->decodeMimeHeader('=?UTF-8?B?0J/Qu9Cw0YLQsC5qcGc=?='));
        $this->assertSame('Плата.jpg', $persister->decodeMimeHeader('Плата.jpg'));
    }
}
