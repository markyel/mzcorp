<?php

namespace Tests\Unit\Request;

use App\Enums\StepLayer;
use App\Enums\StepVerb;
use App\Models\PictureReviewCase as ReviewCase;
use App\Services\Request\Picture\PictureReviewQueue;
use App\Services\Request\Picture\PictureReviewService;
use Tests\TestCase;

/** Раздел кураторов «Разбор шагов» (план v4, этап 3): отбор по приоритету, полнота вердикта, доля верных по неделям. */
class PictureReviewTest extends TestCase
{
    public function test_the_queue_takes_sources_in_order_and_one_case_per_request(): void
    {
        $c = fn (int $id, string $s) => ['request_id' => $id, 'source' => $s];
        $picked = PictureReviewQueue::take([
            collect([$c(1, 'feedback'), $c(1, 'feedback')]),
            collect([$c(2, 'other'), $c(1, 'other'), $c(9, 'other')]),
            collect([$c(3, 'loss'), $c(4, 'loss')]),
        ], 3, busy: [9]);

        $this->assertSame([[1, 'feedback'], [2, 'other'], [3, 'loss']], $picked->map(fn ($x) => [$x['request_id'], $x['source']])->all());
        $this->assertCount(0, PictureReviewQueue::take([collect([$c(1, 'feedback')])], 0, []));
    }

    public function test_a_wrong_verdict_needs_the_right_step_and_the_layer(): void
    {
        $m = fn (string $v, ?StepVerb $correct = null, ?StepLayer $layer = null) => PictureReviewService::missing($v, $correct, $layer, StepVerb::WaitClient);

        $this->assertNull($m(ReviewCase::RIGHT));
        $this->assertNull($m(ReviewCase::UNSEEN));
        $this->assertNotNull($m(''));
        $this->assertNotNull($m(ReviewCase::EXPIRED)); // ставит только система
        $this->assertStringContainsString('верный шаг', (string) $m(ReviewCase::WRONG));
        $this->assertStringContainsString('где ошибка', (string) $m(ReviewCase::WRONG, StepVerb::Reply));
        $this->assertStringContainsString('совпадает', (string) $m(ReviewCase::WRONG, StepVerb::WaitClient, StepLayer::Rule));
        $this->assertNull($m(ReviewCase::WRONG, StepVerb::Reply, StepLayer::Reading));
    }

    public function test_weeks_count_right_steps_and_leave_unseen_aside(): void
    {
        $c = fn (string $v, string $at) => new ReviewCase(['verdict' => $v, 'reviewed_at' => $at]);
        $weeks = PictureReviewService::byWeek([$c('right', '2026-12-14 10:00'), $c('right', '2026-12-18 10:00'), $c('wrong', '2026-12-16 10:00'), $c('unseen', '2026-12-16 11:00'), $c('wrong', '2026-12-21 09:00')]);

        $this->assertSame(['2026-12-21', '2026-12-14'], $weeks->keys()->all());
        $this->assertSame([3, 2, 1], [$weeks['2026-12-14']['total'], $weeks['2026-12-14']['right'], $weeks['2026-12-14']['unseen']]);
        $this->assertSame([1, 0], [$weeks['2026-12-21']['total'], $weeks['2026-12-21']['right']]);
    }
}
