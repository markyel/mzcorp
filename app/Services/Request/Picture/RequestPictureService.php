<?php

namespace App\Services\Request\Picture;

use App\Jobs\Request\AnalyzeRequestDialogJob;
use App\Models\Request;
use App\Models\RequestPicture;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Картина заявки поддерживается по событиям: сборка из базы (RequestPictureBuilder) → разбор переписки ИИ
 * (RequestPictureDialog: новый — только при новых письмах и только в задаче разбора, иначе прошлый) → сверка с
 * прошлой картиной (RequestPictureDiff) → изменения в историю (request_picture_events) → история в хронику → запись.
 * Ничего не изменилось (тот же отпечаток) — только время проверки.
 */
class RequestPictureService
{
    public function __construct(
        private readonly RequestPictureBuilder $builder,
        private readonly RequestPictureDialog $dialog,
    ) {
    }

    /** Заявка в охвате картины: создана не раньше services.request_picture.since. */
    public static function covers(Request $r): bool
    {
        return (bool) config('services.request_picture.enabled', true)
            && $r->created_at !== null
            && $r->created_at->gte(Carbon::parse((string) config('services.request_picture.since', '2026-11-09')));
    }

    /** @return array{picture: array, text: string, events: list<array>} собранное без записи */
    public function preview(Request $r, bool $analyze = false): array
    {
        $old = RequestPicture::query()->where('request_id', $r->id)->first();
        [$picture] = $this->assemble($r, $old, $analyze);
        $events = $old !== null && (int) $old->version === RequestPictureBuilder::VERSION ? RequestPictureDiff::events($old->picture, $picture) : [];
        $picture = $this->withHistory($r, $picture, $events);

        return ['picture' => $picture, 'text' => RequestPictureText::render($picture), 'events' => $events];
    }

    /**
     * @param  bool  $analyze  разобрать новые письма моделью сейчас (задача разбора); false — прошлый разбор, а при
     *                         новых письмах поставить задачу разбора (если $queueDialog)
     */
    public function rebuild(Request $r, bool $analyze = false, bool $queueDialog = true): ?RequestPicture
    {
        $old = RequestPicture::query()->where('request_id', $r->id)->first();
        try {
            [$picture, $needsDialog] = $this->assemble($r, $old, $analyze);
        } catch (\Throwable $e) {
            Log::error('RequestPicture: build failed', ['request_id' => $r->id, 'error' => $e->getMessage()]);

            return null;
        }
        if ($needsDialog && $queueDialog && ! $analyze) {
            AnalyzeRequestDialogJob::dispatchFor($r->id);
        }
        // Отпечаток — по собранному, без истории: история сама меняет хронику.
        $fingerprint = hash('sha256', json_encode($picture, JSON_UNESCAPED_UNICODE));
        if ($old !== null && $old->fingerprint === $fingerprint && (int) $old->version === RequestPictureBuilder::VERSION) {
            $old->forceFill(['built_at' => now()])->save();
            $this->refreshStep($r, $old);

            return $old;
        }

        $saved = DB::transaction(function () use ($r, $picture, $fingerprint, $old) {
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
        $this->refreshStep($r, $saved);

        return $saved;
    }

    /** Шаг «Моего плана» по свежей картине (правилами; комментарий модели — фоном). Сбой не мешает картине. */
    private function refreshStep(Request $r, RequestPicture $picture): void
    {
        try {
            app(\App\Services\Plan\PlanStepService::class)->refresh($r, $picture);
        } catch (\Throwable $e) {
            Log::warning('RequestPicture: plan step refresh failed', ['request_id' => $r->id, 'error' => $e->getMessage()]);
        }
    }

    /** @return array{0: array, 1: bool} картина и «нужен новый разбор переписки» */
    private function assemble(Request $r, ?RequestPicture $old, bool $analyze): array
    {
        $facts = $this->builder->build($r);
        $previous = $old?->picture['dialog'] ?? null;
        if (is_array($previous)) {
            unset($previous['stale']);
        }
        $fp = RequestPictureDialog::fingerprint($facts);
        $current = is_array($previous) && ($previous['fingerprint'] ?? null) === $fp;
        $dialog = $previous;
        if ($analyze && ! $current) {
            $dialog = $this->dialog->analyze($facts, $previous) ?? $previous;
        }
        $needsDialog = RequestPictureDialog::humanLetters($facts) !== [] && ($dialog['fingerprint'] ?? null) !== $fp;

        return [RequestPictureDialog::apply($facts, $dialog), $needsDialog];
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
