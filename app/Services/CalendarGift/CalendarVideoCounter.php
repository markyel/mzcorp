<?php

namespace App\Services\CalendarGift;

use App\Models\CalendarVideo;
use App\Models\CalendarVideoView;
use Illuminate\Support\Collection;

/** Просмотры роликов календаря: открыли страницу, запустили, досмотрели. Заглушку «Ещё рано» и клип считаем отдельно. */
class CalendarVideoCounter
{
    public const OPEN = 'open';

    public const PLAY = 'play';

    public const FINISH = 'finish';

    public const EVENTS = [self::OPEN, self::PLAY, self::FINISH];

    public function record(string $code, string $event, string $visitor): void
    {
        $video = CalendarVideo::query()->where('code', $code)->first();
        if ($video === null) {
            return;
        }
        $key = ['calendar_video_id' => $video->id, 'day' => now()->toDateString(), 'visitor' => $visitor, 'of_clip' => $video->has_clip];
        CalendarVideoView::query()->insertOrIgnore($key + ['plays' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $view = CalendarVideoView::query()->where($key);
        match ($event) {
            self::PLAY => $view->increment('plays'),
            self::FINISH => $view->whereNull('finished_at')->update(['finished_at' => now()]),
            default => null,
        };
    }

    /**
     * Ролики по порядку листов и их цифры; людей считаем по одному разу за всё время.
     *
     * @return Collection<int, array{video: CalendarVideo, clip: array<string, int>, stub: array<string, int>}>
     */
    public function summary(): Collection
    {
        $views = CalendarVideoView::query()->whereIn('calendar_video_id', CalendarVideo::query()->current()->select('id'))
            ->selectRaw('calendar_video_id, of_clip, count(distinct visitor) as opened, count(distinct case when plays > 0 then visitor end) as watched,
                count(distinct case when finished_at is not null then visitor end) as finished, sum(plays) as plays')
            ->groupBy('calendar_video_id', 'of_clip')->get()->groupBy('calendar_video_id');
        $numbers = fn (?CalendarVideoView $v): array => array_map(fn (string $k) => (int) ($v?->getAttribute($k) ?? 0),
            ['opened' => 'opened', 'watched' => 'watched', 'finished' => 'finished', 'plays' => 'plays']);

        return CalendarVideo::query()->current()->get()->sortBy(fn (CalendarVideo $v) => $v->month ?? 0)->values()
            ->map(fn (CalendarVideo $v) => ['video' => $v,
                'clip' => $numbers($views->get($v->id)?->first(fn ($r) => $r->of_clip)),
                'stub' => $numbers($views->get($v->id)?->first(fn ($r) => ! $r->of_clip))]);
    }
}
