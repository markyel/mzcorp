<?php

namespace Tests\Unit\Mail;

use App\Services\Mail\ReplyItemsReplay;
use PHPUnit\Framework\TestCase;

/** Оценка итога строки по эталону в экзамене mail:reply-items-replay. */
class ReplyItemsReplayJudgeTest extends TestCase
{
    public function test_outcomes_are_judged_by_what_happens_to_the_request(): void
    {
        $this->assertSame('ok', ReplyItemsReplay::judge('new', 'active')[0]);
        $this->assertSame('soft', ReplyItemsReplay::judge('new', 'pending')[0]);
        $this->assertSame('bad', ReplyItemsReplay::judge('new', 'same:2 (high)')[0]);

        $this->assertSame('ok', ReplyItemsReplay::judge('same:2', 'same:2 (low)')[0]);
        $this->assertSame('ok', ReplyItemsReplay::judge('same:2', 'same:?')[0]);
        $this->assertSame('bad', ReplyItemsReplay::judge('same:2', 'same:3 (high)')[0]);
        $this->assertSame('bad', ReplyItemsReplay::judge('same:2', 'active')[0]);
        $this->assertSame('soft', ReplyItemsReplay::judge('same:2', 'pending')[0]);

        $this->assertSame('bad', ReplyItemsReplay::judge('not_item', 'active')[0]);
        $this->assertSame('ok', ReplyItemsReplay::judge('not_item', 'pending')[0]);
        $this->assertSame('bad', ReplyItemsReplay::judge('not_item', 'same:1 (high)')[0]);
        $this->assertSame('ok', ReplyItemsReplay::judge('not_item', 'same:1 (low)')[0]);
    }
}
