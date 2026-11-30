<?php

namespace App\Console\Commands;

use App\Services\Mail\ReplyItemsReplay;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Экзамен разбора позиций из ответов клиентов на корпусе реальных писем (App\Services\Mail\ReplyItemsReplay). Перед
 * выкладкой правок второго прохода (DecideClarificationsPrompt, RequestItemParsingService::decideClarifications,
 * отсевы RequestItemPersister) — прогон и сравнение с прежним итогом.
 *
 * Корпус и эталон лежат в storage/app/mail-corpus (в git не попадают — там тексты писем клиентов):
 *   reply-items.jsonl        — замороженный вход второго прохода, по письму в строке (--build);
 *   reply-items-gold.json    — эталон: «msg:i» => {label: new|same:N|not_item|dup:i, unsure, why};
 *   reply-items-run-*.jsonl  — итоги прогонов.
 *
 * Модель отвечает не строго одинаково — сравнивая версии, прогоняйте каждую дважды. Прогон ~663 писем — это столько же
 * вызовов модели; --shard=i/n запускает часть, --report собирает части.
 *
 *   php artisan mail:reply-items-replay --build --from=2026-11-16 --to=2026-12-01 --shard=0/4
 *   php artisan mail:reply-items-replay --tag=v5 --shard=0/4        (и 1/4, 2/4, 3/4 параллельно)
 *   php artisan mail:reply-items-replay --report --tag=v5 --tag=v4
 */
class MailReplyItemsReplayCommand extends Command
{
    protected $signature = 'mail:reply-items-replay
        {--build : собрать корпус: первый проход заново по ответам клиентов за период}
        {--from= : начало периода сборки (дата)}
        {--to= : конец периода сборки (не включая)}
        {--shard=0/1 : часть корпуса i/n — для параллельного запуска}
        {--tag=* : метка прогона (при --report — одна или несколько для сравнения)}
        {--report : свести прогоны по меткам и сравнить с эталоном}
        {--show=30 : сколько «плохих» строк показать}';

    protected $description = 'Экзамен разбора позиций из ответов клиентов на корпусе реальных писем и эталоне';

    public function handle(ReplyItemsReplay $replay): int
    {
        $dir = storage_path('app/mail-corpus');
        File::ensureDirectoryExists($dir);
        [$shard, $shards] = array_map('intval', explode('/', (string) $this->option('shard')) + [1 => 1]);
        $shards = max(1, $shards);

        if ($this->option('build')) {
            if (! $this->option('from') || ! $this->option('to')) {
                $this->error('Для --build нужны --from и --to.');

                return self::INVALID;
            }
            $path = $shards > 1 ? "$dir/reply-items.$shard.jsonl" : "$dir/reply-items.jsonl";
            $out = fopen($path, 'w');
            $n = 0;
            foreach ($replay->replyIds((string) $this->option('from'), (string) $this->option('to')) as $id) {
                if ($id % $shards !== $shard) {
                    continue;
                }
                try {
                    $rec = $replay->record($id);
                } catch (\Throwable $e) {
                    $this->warn("письмо $id: ".$e->getMessage());

                    continue;
                }
                if ($rec !== null) {
                    fwrite($out, json_encode($rec, JSON_UNESCAPED_UNICODE)."\n");
                    $n++;
                }
            }
            fclose($out);
            $this->info("Корпус: $n писем → $path".($shards > 1 ? ' (части склейте в reply-items.jsonl)' : ''));

            return self::SUCCESS;
        }

        $tags = (array) $this->option('tag') ?: ['current'];
        if ($this->option('report')) {
            return $this->report($dir, $tags, (int) $this->option('show'));
        }

        $corpus = "$dir/reply-items.jsonl";
        if (! File::exists($corpus)) {
            $this->error("Корпуса нет: $corpus — сначала --build.");

            return self::INVALID;
        }
        $out = fopen("$dir/reply-items-run-{$tags[0]}-$shard.jsonl", 'w');
        $n = 0;
        foreach (new \SplFileObject($corpus) as $line) {
            $r = json_decode((string) $line, true);
            if (! $r || $r['candidates'] === [] || $r['msg'] % $shards !== $shard) {
                continue;
            }
            try {
                $o = $replay->outcome($r);
            } catch (\Throwable $e) {
                $this->warn("письмо {$r['msg']}: ".$e->getMessage());

                continue;
            }
            fwrite($out, json_encode(['msg' => $r['msg']] + $o, JSON_UNESCAPED_UNICODE)."\n");
            $n++;
        }
        fclose($out);
        $this->info("Прогон {$tags[0]}: $n писем");

        return self::SUCCESS;
    }

    private function report(string $dir, array $tags, int $show): int
    {
        $gold = (array) json_decode((string) @file_get_contents("$dir/reply-items-gold.json"), true);
        if ($gold === []) {
            $this->error("Эталона нет: $dir/reply-items-gold.json");

            return self::INVALID;
        }
        $corpus = [];
        foreach (new \SplFileObject("$dir/reply-items.jsonl") as $line) {
            $r = json_decode((string) $line, true);
            if ($r) {
                $corpus[$r['msg']] = $r;
            }
        }
        foreach ($tags as $tag) {
            $t = ['ok' => 0, 'soft' => 0, 'bad' => 0];
            $reasons = [];
            $bad = [];
            foreach (glob("$dir/reply-items-run-$tag-*.jsonl") ?: [] as $file) {
                foreach (file($file) as $line) {
                    $r = json_decode($line, true);
                    foreach ((array) ($r['res'] ?? []) as $i => $o) {
                        $g = $gold["{$r['msg']}:$i"] ?? null;
                        if ($g === null) {
                            continue;
                        }
                        [$v, $why] = ReplyItemsReplay::judge((string) $g['label'], (string) $o);
                        $t[$v]++;
                        if ($why !== '') {
                            $reasons["$v: $why"] = ($reasons["$v: $why"] ?? 0) + 1;
                        }
                        if ($v === 'bad') {
                            $c = $corpus[$r['msg']] ?? [];
                            $bad[] = sprintf('  %s · письмо %d · строка %d · %s · эталон %s → %s | %s', $c['code'] ?? '', $r['msg'], $i, $c['intent'] ?? '—',
                                $g['label'], $o, mb_substr((string) ($c['candidates'][$i]['name'] ?? ''), 0, 70));
                        }
                    }
                }
            }
            $sum = max(1, array_sum($t));
            $this->line(sprintf('%-12s строк %d · хорошо %d (%.0f%%) · менеджеру %d · ПЛОХО %d (%.1f%%)', $tag, array_sum($t), $t['ok'], 100 * $t['ok'] / $sum, $t['soft'], $t['bad'], 100 * $t['bad'] / $sum));
            arsort($reasons);
            foreach ($reasons as $k => $v) {
                $this->line("    $k: $v");
            }
            foreach (array_slice($bad, 0, $show) as $b) {
                $this->line($b);
            }
        }

        return self::SUCCESS;
    }
}
