<?php

namespace Tests\Unit\QuoteParts;

use App\Services\QuoteParts\RfqSnapshotDigest;
use PHPUnit\Framework\TestCase;

/** Снимок запроса для сводки «Актуализации цен»: без текстов, но со всем, что она считает (24.12.2026). */
class RfqSnapshotDigestTest extends TestCase
{
    public function test_keeps_what_the_page_counts_and_drops_texts(): void
    {
        $d = RfqSnapshotDigest::of(['attachments' => [['name' => 'a.pdf']], 'question_groups' => [1], 'suppliers' => [[
            'external_id' => 'org:7', 'sent' => true, 'sent_at' => '2026-12-17T16:07:00+03:00', 'reminders_sent' => 2,
            'letters' => [['text' => 'Long letter', 'at' => 'x'], ['text' => 'Second']],
            'thread' => [['direction' => 'in', 'at' => '2026-12-18T10:00:00+03:00', 'auto' => true, 'text' => 'Hello', 'files' => [1]]],
            'lines' => [['code' => 'M00001', 'name' => 'Плата', 'status' => 'pending', 'postpone_note' => null,
                'offers' => [['id' => 1]], 'offer' => ['id' => 1], 'candidates' => [['id' => 5, 'price' => 10]]]],
        ]]]);

        $this->assertSame(['suppliers'], array_keys($d));
        $s = $d['suppliers'][0];
        $this->assertSame(['org:7', true, 2], [$s['external_id'], $s['sent'], $s['reminders_sent']]);
        $this->assertCount(2, $s['letters']);
        $this->assertSame([['direction' => 'in', 'at' => '2026-12-18T10:00:00+03:00', 'auto' => true]], $s['thread']);
        $this->assertSame([['code' => 'M00001', 'name' => 'Плата', 'status' => 'pending', 'candidates' => [['id' => 5, 'price' => 10]]]], $s['lines']);
        $this->assertStringNotContainsString('Long letter', (string) json_encode($d));
    }

    public function test_empty_snapshot(): void
    {
        $this->assertSame(['suppliers' => []], RfqSnapshotDigest::of(null));
    }
}
