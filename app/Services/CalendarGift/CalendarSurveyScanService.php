<?php

namespace App\Services\CalendarGift;

use App\Models\CalendarGiftSurveyScan;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** Сканы бумажных анкет: сохранить и убрать. Содержимое не разбирается — в сводку оценок сканы не попадают. */
class CalendarSurveyScanService
{
    /** @return bool false — такой файл уже загружен */
    public function store(UploadedFile $file, User $by): bool
    {
        $campaign = (string) config('services.calendar_gift.campaign');
        $sha1 = (string) sha1_file($file->getRealPath());
        if (CalendarGiftSurveyScan::query()->current()->where('sha1', $sha1)->exists()) {
            return false;
        }
        $mime = (string) $file->getMimeType();
        $size = (int) $file->getSize();
        $path = $file->store('calendar-gift/'.$campaign.'/scans', CalendarGiftSurveyScan::DISK);
        if (! is_string($path)) {
            throw new RuntimeException('Не удалось сохранить скан анкеты.');
        }
        $scan = CalendarGiftSurveyScan::query()->create([
            'campaign' => $campaign, 'path' => $path, 'name' => mb_substr($file->getClientOriginalName(), 0, 200),
            'mime' => $mime, 'size' => $size, 'sha1' => $sha1, 'uploaded_by_user_id' => $by->id,
        ]);
        Log::info('CalendarGift: survey scan stored', ['scan_id' => $scan->id, 'user_id' => $by->id]);

        return true;
    }

    public function remove(CalendarGiftSurveyScan $scan, User $by): void
    {
        $scan->delete();
        Log::info('CalendarGift: survey scan removed', ['scan_id' => $scan->id, 'user_id' => $by->id]);
    }
}
