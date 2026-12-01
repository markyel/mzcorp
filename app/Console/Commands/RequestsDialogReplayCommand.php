<?php

namespace App\Console\Commands;

use App\Models\RequestPicture;
use App\Services\Request\Picture\PictureDialogReplay;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Экзамен разбора переписки заявки (App\Services\Request\Picture\PictureDialogReplay). Перед выкладкой правок
 * PictureDialogPrompt / RequestPictureDialog или смены модели разбора — прогон и сравнение с прежним.
 *
 * В storage/app/mail-corpus (в git не попадает — там тексты писем):
 *   dialog.jsonl             — корпус: вход модели и полные тексты писем (--build);
 *   dialog-gold.json         — эталон: код => {questions, claims};
 *   dialog-run-*.jsonl       — итоги прогонов.
 *
 * Модель отвечает не строго одинаково — версии сравнивайте парой прогонов. 150 заявок ≈ 150 вызовов модели
 * (Qwen 3.6 ≈ 55 ₽); --shard=i/n — часть, --report собирает.
 *
 *   php artisan requests:dialog-replay --tag=v4 --shard=0/3   (и 1/3, 2/3 параллельно)
 *   php artisan requests:dialog-replay --report --tag=v4 --tag=v3
 *   php artisan requests:dialog-replay --tag=dsk --model=deepseek/deepseek-v4.1-flash
 *   php artisan requests:dialog-replay --tag=s1 --steps --shard=0/6   (пошаговый: вызов на письмо, ~1 000 на корпус)
 */
class RequestsDialogReplayCommand extends Command
{
    protected $signature = 'requests:dialog-replay
        {--build : собрать корпус из открытых заявок (≥3 писем людей)}
        {--limit=150 : сколько заявок в корпус}
        {--shard=0/1 : часть корпуса i/n}
        {--tag=* : метка прогона (при --report — одна или несколько)}
        {--model= : модель RouterAI для разбора на этот прогон}
        {--steps : пошаговый разбор (письма по одному) вместо полного}
        {--report : сравнить прогоны с эталоном}
        {--show=20 : сколько ошибок показать}';

    protected $description = 'Экзамен разбора переписки заявки на корпусе и эталоне';

    public function handle(PictureDialogReplay $replay): int
    {
        $dir = storage_path('app/mail-corpus');
        File::ensureDirectoryExists($dir);
        [$shard, $shards] = array_map('intval', explode('/', (string) $this->option('shard')) + [1 => 1]);
        $shards = max(1, $shards);

        if ($this->option('build')) {
            $out = fopen("$dir/dialog.jsonl", 'w');
            $n = 0;
            $rows = RequestPicture::query()->whereHas('request', fn ($q) => $q->whereNull('closed_at')->whereNull('merged_into_id'))->get(['id', 'request_id', 'picture'])
                ->sortBy(fn ($r) => md5((string) $r->request_id));
            foreach ($rows as $row) {
                if ($n >= (int) $this->option('limit')) {
                    break;
                }
                if (($rec = $replay->record($row)) !== null) {
                    fwrite($out, json_encode($rec, JSON_UNESCAPED_UNICODE)."\n");
                    $n++;
                }
            }
            fclose($out);
            $this->info("Корпус: $n заявок → $dir/dialog.jsonl. Эталон размечается по полным текстам писем (dialog-gold.json).");

            return self::SUCCESS;
        }

        $tags = (array) $this->option('tag') ?: ['current'];
        $corpus = [];
        foreach (new \SplFileObject("$dir/dialog.jsonl") as $line) {
            $r = json_decode((string) $line, true);
            if ($r) {
                $corpus[$r['code']] = $r;
            }
        }

        if ($this->option('report')) {
            $gold = (array) json_decode((string) @file_get_contents("$dir/dialog-gold.json"), true);
            if ($gold === []) {
                $this->error("Эталона нет: $dir/dialog-gold.json");

                return self::INVALID;
            }
            foreach ($tags as $tag) {
                $test = [];
                foreach (glob("$dir/dialog-run-$tag-*.jsonl") ?: [] as $file) {
                    foreach (file($file) as $line) {
                        $r = json_decode($line, true);
                        if ($r && $r['questions'] !== null) {
                            $test[$r['code']] = $r;
                        }
                    }
                }
                $res = PictureDialogReplay::compare($gold, $test, $corpus);
                $this->line("== $tag (заявок ".count($test).')');
                foreach (['мы>клиент', 'клиент>мы', 'поставщик>мы', 'мы>поставщик'] as $d) {
                    if (isset($res['dirs'][$d])) {
                        $x = $res['dirs'][$d];
                        $this->line(sprintf('  %-14s верно %3d · потеряно %3d · лишних %3d', $d, $x['tp'], $x['fn'], $x['fp']));
                    }
                }
                $this->line('  позиции у открытых наших вопросов: '.json_encode($res['positions'], JSON_UNESCAPED_UNICODE));
                foreach (array_slice($res['misses'], 0, (int) $this->option('show')) as $m) {
                    $this->line('    '.$m);
                }
            }

            return self::SUCCESS;
        }

        if ($model = $this->option('model')) {
            config(['services.routerai.by_caller' => json_encode(['RequestPictureDialog' => $model, 'RequestPictureDialogSteps' => $model])]);
        }
        $out = fopen("$dir/dialog-run-{$tags[0]}-$shard.jsonl", 'w');
        $k = 0;
        $n = 0;
        foreach ($corpus as $code => $r) {
            if ($k++ % $shards !== $shard) {
                continue;
            }
            try {
                $res = $this->option('steps') ? $replay->runSteps($r) : $replay->run($r);
            } catch (\Throwable $e) {
                $this->warn("$code: ".$e->getMessage());
                $res = null;
            }
            fwrite($out, json_encode(['code' => $code, 'questions' => $res['questions'] ?? null, 'claims' => $res['claims'] ?? null], JSON_UNESCAPED_UNICODE)."\n");
            $n++;
        }
        fclose($out);
        $this->info("Прогон {$tags[0]}: $n заявок");

        return self::SUCCESS;
    }
}
