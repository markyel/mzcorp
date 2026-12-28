<?php

namespace App\Http\Controllers;

use App\Models\CalendarGiftSurveyScan;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Скан анкеты для встроенного просмотрщика. Роли — на маршруте (MANAGE_ROLES, как вкладка «Анкеты»). */
class CalendarSurveyScanController extends Controller
{
    public function __invoke(CalendarGiftSurveyScan $scan): StreamedResponse
    {
        $disk = Storage::disk(CalendarGiftSurveyScan::DISK);
        abort_unless($disk->exists($scan->path), 404);

        return $disk->response($scan->path, $scan->name, [
            'Content-Type' => $scan->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
