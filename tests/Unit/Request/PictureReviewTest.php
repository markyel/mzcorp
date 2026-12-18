<?php

namespace Tests\Unit\Request;

use App\Enums\StepVerb;
use App\Models\PictureReviewCase as ReviewCase;
use App\Models\RequestStepOutcome;
use App\Services\Request\Picture\PictureReviewQueue;
use App\Services\Request\Picture\PictureReviewService;
use App\Services\Request\Picture\ReviewTimeline;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Раздел кураторов «Разбор шагов» лентой: отбор, что нового увидела система в точке, отметки по точкам, итоги. */
class PictureReviewTest extends TestCase
{
    public function test_the_queue_takes_sources_in_order_and_one_case_per_request(): void
    {
        $c = fn (int $id, string $s) => ['request_id' => $id, 'source' => $s];
        $picked = PictureReviewQueue::take([
            collect([$c(1, 'feedback'), $c(1, 'feedback')]),
            collect([$c(2, 'differ'), $c(1, 'differ'), $c(9, 'differ')]),
            collect([$c(3, 'unclear'), $c(4, 'unclear')]),
        ], 3, busy: [9]);

        $this->assertSame([[1, 'feedback'], [2, 'differ'], [3, 'unclear']], $picked->map(fn ($x) => [$x['request_id'], $x['source']])->all());
        $this->assertCount(0, PictureReviewQueue::take([collect([$c(1, 'feedback')])], 0, []));
        // Из одного источника — не больше cap, остальное место — следующим.
        $capped = PictureReviewQueue::take([collect([$c(1, 'differ'), $c(2, 'differ'), $c(3, 'differ')]), collect([$c(4, 'unclear')])], 5, [], cap: 2);
        $this->assertSame([1, 2, 4], $capped->pluck('request_id')->all());
    }

    public function test_unclear_readings_and_the_live_step_at_a_moment(): void
    {
        $this->assertTrue(PictureReviewQueue::unclear([], 'Проверить: не видно'));
        $this->assertTrue(PictureReviewQueue::unclear(['positions' => [['n' => 1, 'asked' => 'не видно']]], 'Подготовить КП'));
        $this->assertTrue(PictureReviewQueue::unclear(['decision' => ['value' => 'не видно']], 'Ждать клиента'));
        $this->assertFalse(PictureReviewQueue::unclear(['positions' => [['n' => 1, 'asked' => 'да']], 'decision' => ['value' => 'нет']], 'Подготовить КП'));

        $o = fn (string $verb, string $from, ?string $to) => new RequestStepOutcome(['verb' => $verb, 'step_verb' => StepVerb::fromLive($verb), 'recommended_at' => $from, 'superseded_at' => $to]);
        $history = [$o('Ждать клиента', '2026-12-18 09:08', '2026-12-18 10:09'), $o('Ответить клиенту', '2026-12-18 10:09', null)];
        // Нынешняя картина пересобирается чуть позже чтения — момент сдвинут на 3 минуты.
        $this->assertSame(StepVerb::Reply, PictureReviewQueue::liveAt($history, Carbon::parse('2026-12-18 10:07'))?->step_verb);
        $this->assertSame(StepVerb::WaitClient, PictureReviewQueue::liveAt($history, Carbon::parse('2026-12-18 10:05'))?->step_verb);
        $this->assertNull(PictureReviewQueue::liveAt($history, Carbon::parse('2026-12-18 08:00')));
    }

    public function test_a_point_shows_only_what_the_system_saw_anew(): void
    {
        $q = ['kind' => 'вопрос клиента', 'about' => 'самовывоз сегодня', 'opened' => 5, 'closed' => null, 'quote' => 'Можно?'];
        $first = ['positions' => [['n' => 1, 'asked' => 'да']], 'threads' => [], 'decision' => ['value' => 'нет']];
        $this->assertSame(['pos'], array_column(ReviewTimeline::changes(null, $first), 'mark'));

        $second = ['positions' => [['n' => 1, 'asked' => 'да']], 'threads' => [$q], 'decision' => ['value' => 'принял']];
        $c = ReviewTimeline::changes($first, $second);
        $this->assertSame(['open', 'decision'], array_column($c, 'mark'));
        $this->assertSame('клиент спросил: самовывоз сегодня', $c[0]['text']);
        $this->assertSame('решение клиента: нет → принял', $c[1]['text']);

        // Ответили — закрылось; та же нить, названная иначе и уже закрытая, — пересказ старого, не показываем.
        $third = $second + [];
        $third['threads'] = [['closed' => ['how' => 'отвечено']] + $q, ['kind' => 'просьба к заказу', 'about' => 'самовывоз', 'opened' => 5, 'closed' => ['how' => 'отвечено']]];
        $c = ReviewTimeline::changes($second, $third);
        $this->assertSame(['close'], array_column($c, 'mark'));
        $this->assertStringEndsWith('— закрыто: отвечено', $c[0]['text']);
        $this->assertSame([], ReviewTimeline::changes($third, $third));
    }

    public function test_a_closed_thread_names_its_letter_and_a_vanished_one_is_flagged(): void
    {
        // MZ2026-06137: наш вопрос о фото закрыт письмом клиента 11:33; вопрос клиента о фильтре просто пропал.
        $ours = ['kind' => 'наш вопрос', 'about' => 'фото фильтра', 'opened' => 3431530, 'closed' => null];
        $theirs = ['kind' => 'вопрос клиента', 'about' => 'наличие фильтра', 'opened' => 3432100, 'closed' => null];
        $before = ['threads' => [$ours, $theirs]];
        $after = ['threads' => [['closed' => ['by' => 3433324, 'how' => 'отвечено']] + $ours]];

        $c = ReviewTimeline::changes($before, $after, [], [3433324 => ['at' => '2026-12-18 11:33', 'who' => 'client']]);

        $this->assertSame(['close', 'lost'], array_column($c, 'mark'));
        $this->assertSame('мы спросили: фото фильтра — закрыто: отвечено (письмом клиента 11:33)', $c[0]['text']);
        $this->assertStringStartsWith('клиент спросил: наличие фильтра — пропал без объяснения', $c[1]['text']);
    }

    public function test_rows_put_a_point_after_letters_of_its_minute_and_mark_documents(): void
    {
        $rows = ReviewTimeline::rows(
            [['id' => 1, 'at' => '2026-12-18 09:08', 'who' => 'we_client', 'snippet' => 'КП во вложении'], ['id' => 2, 'at' => '2026-12-18 09:14', 'who' => 'client', 'snippet' => 'Счёт, пожалуйста']],
            [['at' => '2026-12-18 09:04', 'by' => 'manager', 'type' => 'onec', 'text' => ''], ['at' => '2026-12-18 09:08', 'by' => 'manager', 'type' => 'kp', 'text' => '']],
            [['id' => 10, 'at' => '2026-12-18 09:08:59', 'step' => ['verb' => 'Ждать клиента'], 'answers' => []], ['id' => 11, 'at' => '2026-12-18 09:15:37', 'step' => ['verb' => 'Ждать клиента'], 'answers' => []]],
        );

        $this->assertSame(['action', 'letter', 'point', 'letter', 'point'], array_column($rows, 'type'));
        $this->assertSame('КП', $rows[1]['doc']);
        $this->assertSame([false, true], [$rows[2]['same'], $rows[4]['same']]);
    }

    public function test_a_point_stands_under_the_letter_that_caused_it_not_under_the_autoreply(): void
    {
        // MZ2026-06137: письмо клиента 10:38, автоответ 10:39, перечитывание 10:40 (ждало описаний фото).
        $rows = ReviewTimeline::rows(
            [['id' => 1, 'at' => '2026-12-18 10:38', 'who' => 'client', 'snippet' => 'Нужна стоимость'], ['id' => 2, 'at' => '2026-12-18 10:39', 'who' => 'auto', 'snippet' => 'Номер вашей заявки']],
            [],
            [['id' => 10, 'at' => '2026-12-18 10:40:02', 'step' => ['verb' => 'Запросить цену у поставщиков'], 'answers' => []]],
        );

        $this->assertSame(['letter', 'point', 'letter'], array_column($rows, 'type'));
        $this->assertSame('письма клиента 10:38', $rows[1]['after']);
    }

    public function test_positions_are_named_and_reasons_are_spelled_out(): void
    {
        $names = [1 => 'Пускатель Siemens 3RH1122-2BF40', 2 => 'Фильтр к пускателю', 3 => 'Плата RS-14'];
        $answers = ['positions' => [['n' => 1, 'asked' => 'да'], ['n' => 2, 'asked' => 'нет', 'why_not' => 'часть комплекта', 'dup_of' => 1], ['n' => 3, 'asked' => 'не видно']]];

        $this->assertSame([
            'Пускатель Siemens 3RH1122-2BF40 — клиент просит',
            'Фильтр к пускателю — отдельно не считаем: входит в комплект с «Пускатель Siemens 3RH1122-2BF40»',
            'Плата RS-14 — не видно, просит ли клиент',
        ], array_column(ReviewTimeline::changes(null, $answers, $names), 'text'));
        // Без названий и с незнакомой причиной — всё равно понятно.
        $this->assertSame(['позиция 4 — клиент не просит: что-то новое'], array_column(ReviewTimeline::changes(null, ['positions' => [['n' => 4, 'asked' => 'нет', 'why_not' => 'что-то новое']]]), 'text'));
    }

    public function test_letter_text_drops_the_signature(): void
    {
        $this->assertSame('Добрый день! КП во вложении', ReviewTimeline::text('Добрый день! КП во вложении -- С уважением / With best regards, Андрей'));
        $this->assertSame('Спасибо!', ReviewTimeline::text('Спасибо! С уважением, Мария Tel: +7 495'));
        $this->assertSame('Скан во вложении', ReviewTimeline::text('Скан во вложении [client]'));
        $this->assertSame('Цена 10 -- 12 тыс', ReviewTimeline::text('Цена 10 -- 12 тыс'));
    }

    public function test_marks_need_what_went_wrong_and_keep_the_step_only_if_it_differs(): void
    {
        $readings = [['id' => 1, 'at' => '2026-12-18 09:09:06', 'verb' => StepVerb::WaitClient], ['id' => 2, 'at' => '2026-12-18 10:10:11', 'verb' => StepVerb::WaitClient]];
        $live = fn (string $at) => $at > '2026-12-18 10' ? StepVerb::Reply : StepVerb::WaitClient;

        [, $error] = PictureReviewService::points($readings, [2 => ['step' => 'reply', 'what' => '']], $live);
        $this->assertStringContainsString('10:10', (string) $error);

        [$points, $error] = PictureReviewService::points($readings, ['2' => ['step' => 'reply', 'what' => 'rule', 'note' => ' самовывоз ']], $live);
        $this->assertNull($error);
        $this->assertSame([false, true], array_column($points, 'wrong'));
        $this->assertSame([null, 'reply'], array_column($points, 'right'));
        $this->assertSame(['wait_client', 'reply'], array_column($points, 'live'));
        $this->assertSame('самовывоз', $points[1]['note']);

        // Шаг тот же — ошибка в понимании, шаг верен.
        [$points] = PictureReviewService::points($readings, [1 => ['step' => 'wait_client', 'what' => 'misread']], $live);
        $this->assertSame([true, null], [$points[0]['wrong'], $points[0]['right']]);
    }

    public function test_both_systems_are_compared_on_the_same_points_and_weeks_count_points(): void
    {
        $p = fn (string $verb, ?string $live, ?string $right = null, bool $wrong = false) => ['verb' => $verb, 'live' => $live, 'right' => $right, 'wrong' => $wrong || $right !== null, 'what' => $wrong || $right ? 'rule' : null];
        $cases = [
            new ReviewCase(['verdict' => 'right', 'reviewed_at' => '2026-12-18 10:00', 'points' => [$p('wait_client', 'wait_client'), $p('invoice', 'reply')]]),
            new ReviewCase(['verdict' => 'wrong', 'reviewed_at' => '2026-12-22 10:00', 'points' => [$p('wait_client', 'reply', 'reply'), $p('wait_client', null, null, true)]]),
        ];

        $this->assertSame(['cases' => 2, 'total' => 4, 'reading' => 3, 'understood' => 2, 'live_total' => 3, 'live' => 2], PictureReviewService::compare($cases));

        $weeks = PictureReviewService::byWeek(array_merge($cases, [new ReviewCase(['verdict' => 'unseen', 'reviewed_at' => '2026-12-23 10:00', 'points' => [$p('reply', null)]])]));
        $this->assertSame(['2026-12-21', '2026-12-14'], $weeks->keys()->all());
        $this->assertSame([2, 1, 1], [$weeks['2026-12-21']['total'], $weeks['2026-12-21']['right'], $weeks['2026-12-21']['unseen']]);
        $this->assertSame([2, 2], [$weeks['2026-12-14']['total'], $weeks['2026-12-14']['right']]);

        $m = PictureReviewService::mistakesOf($cases);
        $this->assertSame(['Ждать клиента', 'Ответить клиенту', 'поняла верно, шаг выбрала не тот', 1], array_values($m->first()));
    }
}
