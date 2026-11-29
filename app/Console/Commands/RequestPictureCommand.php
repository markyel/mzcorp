<?php

namespace App\Console\Commands;

use App\Models\Request;
use App\Models\RequestPicture;
use App\Services\Request\Picture\RequestPictureBuilder;
use App\Services\Request\Picture\RequestPictureService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Картина заявки (RequestPictureService): посмотреть текстом, как её прочитает ИИ; собрать заявки, у которых её нет;
 * досборка пропустивших событие (по расписанию ночью). Обычно картина поддерживается сама — по событиям заявки.
 *
 *   php artisan requests:picture MZ2026-03268 MZ2026-03280 --dry-run   # текст картины и изменения, без записи
 *   php artisan requests:picture MZ2026-03268 --json --dry-run         # структура
 *   php artisan requests:picture --backfill                            # заявки в охвате без картины (разово)
 *   php artisan requests:picture --stale                               # нет картины / событие после сборки / старая версия
 */
class RequestPictureCommand extends Command
{
    protected $signature = 'requests:picture
        {codes?* : номера заявок}
        {--dry-run : показать, не записывать}
        {--json : структура вместо текста}
        {--backfill : собрать заявки в охвате, у которых нет картины}
        {--stale : пересобрать устаревшие}
        {--limit=0 : не больше N заявок за запуск (0 — все)}';

    protected $description = 'Картина заявки: показать, собрать недостающие, пересобрать устаревшие';

    public function handle(RequestPictureService $pictures): int
    {
        $codes = (array) $this->argument('codes');
        if ($codes !== []) {
            foreach ($codes as $code) {
                $r = Request::query()->where('internal_code', $code)->first();
                if ($r === null) {
                    $this->warn($code.': не найдена');

                    continue;
                }
                if ($this->option('dry-run')) {
                    $p = $pictures->preview($r);
                    $this->line($this->option('json') ? json_encode($p['picture'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : $p['text']);
                    foreach ($p['events'] as $e) {
                        $this->line('  изменение: '.$e['text']);
                    }
                } else {
                    $saved = $pictures->rebuild($r);
                    $this->line($saved ? ($this->option('json') ? json_encode($saved->picture, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : $saved->text) : $code.': ошибка сборки (см. лог)');
                }
                $this->line(str_repeat('─', 100));
            }

            return self::SUCCESS;
        }

        if (! $this->option('backfill') && ! $this->option('stale')) {
            $this->error('Укажите номера заявок, --backfill или --stale.');

            return self::FAILURE;
        }

        $since = Carbon::parse((string) config('services.request_picture.since', '2026-11-09'));
        $query = Request::query()->whereNull('merged_into_id')->where('created_at', '>=', $since)->orderBy('id');
        if ($this->option('backfill')) {
            $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('request_pictures as p')->whereColumn('p.request_id', 'requests.id'));
        } else {
            $query->where(fn ($q) => $q
                ->whereNotExists(fn ($s) => $s->selectRaw('1')->from('request_pictures as p')->whereColumn('p.request_id', 'requests.id'))
                ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('request_pictures as p')->whereColumn('p.request_id', 'requests.id')
                    ->where(fn ($w) => $w->whereColumn('p.built_at', '<', 'requests.last_activity_at')->orWhere('p.version', '<', RequestPictureBuilder::VERSION))));
        }
        if ((int) $this->option('limit') > 0) {
            $query->limit((int) $this->option('limit'));
        }
        $built = $failed = 0;
        foreach ($query->cursor() as $r) {
            $this->option('dry-run') ? $pictures->preview($r) : (($pictures->rebuild($r) !== null) ? null : $failed++);
            $built++;
            if ($built % 100 === 0) {
                $this->line('… '.$built);
            }
        }
        $this->info(sprintf('Заявок: %d, ошибок: %d, картин всего: %d.', $built, $failed, RequestPicture::query()->count()));

        return self::SUCCESS;
    }
}
