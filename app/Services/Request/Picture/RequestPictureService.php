<?php

namespace App\Services\Request\Picture;

use App\Models\Request;
use App\Models\RequestPicture;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Картина заявки поддерживается по событиям: сборка из базы (RequestPictureBuilder) → сверка с прошлой
 * (RequestPictureDiff) → изменения в историю (request_picture_events) → история в хронику → запись.
 * Ничего не изменилось (тот же отпечаток) — только время проверки.
 */
class RequestPictureService
{
    public function __construct(private readonly RequestPictureBuilder $builder)
    {
    }

    /** Заявка в охвате картины: создана не раньше services.request_picture.since. */
    public static function covers(Request $r): bool
    {
        return (bool) config('services.request_picture.enabled', true)
            && $r->created_at !== null
            && $r->created_at->gte(Carbon::parse((string) config('services.request_picture.since', '2026-11-09')));
    }

    /** @return array{picture: array, text: string, events: list<array>} собранное без записи */
    public function preview(Request $r): array
    {
        $picture = $this->builder->build($r);
        $old = RequestPicture::query()->where('request_id', $r->id)->first();
        $events = $old !== null && (int) $old->version === RequestPictureBuilder::VERSION ? RequestPictureDiff::events($old->picture, $picture) : [];
        $picture = $this->withHistory($r, $picture, $events);

        return ['picture' => $picture, 'text' => RequestPictureText::render($picture), 'events' => $events];
    }

    public function rebuild(Request $r): ?RequestPicture
    {
        try {
            $picture = $this->builder->build($r);
        } catch (\Throwable $e) {
            Log::error('RequestPicture: build failed', ['request_id' => $r->id, 'error' => $e->getMessage()]);

            return null;
        }
        // Отпечаток — по собранному из базы, без истории: история сама меняет хронику.
        $fingerprint = hash('sha256', json_encode($picture, JSON_UNESCAPED_UNICODE));
        $old = RequestPicture::query()->where('request_id', $r->id)->first();
        if ($old !== null && $old->fingerprint === $fingerprint && (int) $old->version === RequestPictureBuilder::VERSION) {
            $old->forceFill(['built_at' => now()])->save();

            return $old;
        }

        return DB::transaction(function () use ($r, $picture, $fingerprint, $old) {
            // Прошлая версия структуры — сравнивать нечего: пересобираем без событий.
            $events = $old !== null && (int) $old->version === RequestPictureBuilder::VERSION ? RequestPictureDiff::events($old->picture, $picture) : [];
            $now = now();
            foreach ($events as $e) {
                DB::table('request_picture_events')->insert([
                    'request_id' => $r->id, 'happened_at' => $now, 'kind' => $e['kind'], 'text' => $e['text'],
                    'payload' => json_encode($e['payload'], JSON_UNESCAPED_UNICODE), 'created_at' => $now,
                ]);
            }
            $full = $this->withHistory($r, $picture, []);

            return RequestPicture::query()->updateOrCreate(['request_id' => $r->id], [
                'version' => RequestPictureBuilder::VERSION,
                'picture' => $full,
                'text' => RequestPictureText::render($full),
                'fingerprint' => $fingerprint,
                'built_at' => $now,
                'changed_at' => $now,
            ]);
        });
    }

    /** История картины (что менялось между сборками) — в хронику, по времени. */
    private function withHistory(Request $r, array $picture, array $pending): array
    {
        $history = DB::table('request_picture_events')->where('request_id', $r->id)->orderBy('happened_at')->orderBy('id')->get(['happened_at', 'kind', 'text'])
            ->map(fn ($e) => ['at' => RequestPictureBuilder::at($e->happened_at), 'kind' => 'change', 'text' => $e->text])->all();
        foreach ($pending as $e) {
            $history[] = ['at' => RequestPictureBuilder::at(now()), 'kind' => 'change', 'text' => $e['text']];
        }
        $picture['chronicle'] = array_merge($picture['chronicle'], $history);
        usort($picture['chronicle'], fn ($a, $b) => strcmp((string) $a['at'], (string) $b['at']));

        return $picture;
    }
}
