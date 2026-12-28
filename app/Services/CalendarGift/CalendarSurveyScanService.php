<?php

namespace App\Services\CalendarGift;

use App\Jobs\CalendarGift\ReadSurveyScanJob;
use App\Models\CalendarGiftRecipient;
use App\Models\CalendarGiftSurvey;
use App\Models\CalendarGiftSurveyScan;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Сканы бумажных анкет: загрузить (каждая страница — своя анкета), прочитать, после проверки сотрудником сохранить анкетой и
 * записать получателя, убрать.
 */
class CalendarSurveyScanService
{
    /** Календарь отдали сразу, как клиент заполнил анкету. */
    public const HOW_GIVEN = 'given';

    public const HOW = [
        self::HOW_GIVEN => 'Уже отдан',
        CalendarGiftRecipient::DELIVERY_PICKUP => 'Заберёт из офиса',
        CalendarGiftRecipient::DELIVERY_WITH_ORDER => 'Поедет с заказом',
    ];

    /** Пачка анкет в одном PDF; больше — скорее всего, не анкеты. */
    public const MAX_PAGES = 50;

    public function __construct(
        private readonly CalendarSurveyService $surveys,
        private readonly CalendarGiftService $gifts,
    ) {}

    /** @return int сколько анкет поставлено на чтение; 0 — такой файл уже загружен */
    public function store(UploadedFile $file, User $by): int
    {
        $campaign = (string) config('services.calendar_gift.campaign');
        $sha1 = (string) sha1_file($file->getRealPath());
        if (CalendarGiftSurveyScan::query()->current()->where('sha1', $sha1)->exists()) {
            return 0;
        }
        $mime = (string) $file->getMimeType();
        $size = (int) $file->getSize();
        $pages = min(self::MAX_PAGES, SurveyScanImage::pages($file->getRealPath(), $mime));
        $path = $file->store('calendar-gift/'.$campaign.'/scans', CalendarGiftSurveyScan::DISK);
        if (! is_string($path)) {
            throw new RuntimeException('Не удалось сохранить скан анкеты.');
        }
        for ($page = 1; $page <= $pages; $page++) {
            $scan = CalendarGiftSurveyScan::query()->create([
                'campaign' => $campaign, 'path' => $path, 'name' => mb_substr($file->getClientOriginalName(), 0, 200), 'page' => $page,
                'mime' => $mime, 'size' => $size, 'sha1' => $sha1, 'uploaded_by_user_id' => $by->id,
            ]);
            $this->queue($scan);
        }
        Log::info('CalendarGift: survey scan stored', ['path' => $path, 'pages' => $pages, 'user_id' => $by->id]);

        return $pages;
    }

    public function queue(CalendarGiftSurveyScan $scan): void
    {
        if ($scan->status === CalendarGiftSurveyScan::STATUS_SAVED || $scan->isReading()) {
            return;
        }
        $scan->forceFill(['status' => CalendarGiftSurveyScan::STATUS_QUEUED, 'updated_at' => now()])->save();
        ReadSurveyScanJob::dispatch($scan->id);
    }

    public function remove(CalendarGiftSurveyScan $scan, User $by): void
    {
        $scan->delete();
        Log::info('CalendarGift: survey scan removed', ['scan_id' => $scan->id, 'user_id' => $by->id]);
    }

    /**
     * Проверенная анкета: ответы — в общую сводку, человек — в список получателей или к своей записи ($existing).
     *
     * @param  array<string, mixed>  $data  ответы и контакты, проверенные сотрудником
     * @param  string  $how  ключ HOW
     * @return CalendarGiftRecipient|null null — скан уже сохранён или у этого получателя анкета уже есть
     */
    public function accept(CalendarGiftSurveyScan $scan, array $data, string $how, ?CalendarGiftRecipient $existing, User $by): ?CalendarGiftRecipient
    {
        return DB::transaction(function () use ($scan, $data, $how, $existing, $by) {
            $scan = CalendarGiftSurveyScan::query()->lockForUpdate()->findOrFail($scan->id);
            if ($scan->status === CalendarGiftSurveyScan::STATUS_SAVED
                || ($existing !== null && CalendarGiftSurvey::query()->where('recipient_id', $existing->id)->exists())) {
                return null;
            }
            $r = $existing ?? $this->register($data, $how, $by);
            if ($existing !== null && $how === self::HOW_GIVEN && ! $existing->isIssued()) {
                $this->gifts->issue($existing, $by, $existing->quantity);
            } elseif ($existing?->delivery === CalendarGiftRecipient::DELIVERY_WITH_ORDER && ! $existing->invoice_number && ($data['invoice_number'] ?? '') !== '') {
                // Записался без счёта, а на бланке номер уже есть.
                $this->gifts->setInvoice($existing, $data['invoice_number']);
            }
            $survey = CalendarGiftSurvey::query()->create(['campaign' => $r->campaign, 'recipient_id' => $r->id]
                + array_map(fn ($v) => $v === '' ? null : $v, $data));
            $scan->forceFill(['status' => CalendarGiftSurveyScan::STATUS_SAVED, 'survey_id' => $survey->id])->save();
            Log::info('CalendarGift: survey scan accepted', ['scan_id' => $scan->id, 'recipient_id' => $r->id, 'how' => $how, 'new' => $existing === null, 'user_id' => $by->id]);

            return $r;
        });
    }

    /** @param  array<string, mixed>  $data */
    private function register(array $data, string $how, User $by): CalendarGiftRecipient
    {
        if ($how === self::HOW_GIVEN) {
            $r = $this->gifts->giveWithoutList(['source' => CalendarGiftRecipient::SOURCE_SURVEY, 'company_name' => $data['company_name'],
                'contact_name' => $data['contact_name'], 'phone' => $data['phone'] ?? null, 'quantity' => 1], $by);
        } else {
            $r = $this->surveys->register(['delivery' => $how] + $data);
            $r->created_by_user_id = $by->id;
        }
        $r->forceFill(['consent_at' => ($data['consent'] ?? false) ? now() : null])->save();

        return $r;
    }
}
