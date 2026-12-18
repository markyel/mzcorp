<?php

namespace App\Console\Commands;

use App\Enums\StepVerb;
use App\Models\PictureReviewCase as ReviewCase;
use App\Models\RequestReading;
use App\Prompts\Request\LetterReadingPrompt;
use App\Services\Request\Reading\LetterReadingService;
use App\Services\Request\Reading\ReadingQuestions;
use Illuminate\Console\Command;

/**
 * Прогон контрольного набора нового чтения писем: случаи с ответами кураторов и (--corpus) собранные при разработке
 * заявки. Вопрос один: после правки промпта или модели стало лучше или хуже. Хуже — код выхода 1, правку не выкладываем.
 * Читает по одной заявке, без параллельных запросов к модели.
 */
class RequestsReadingReplayCommand extends Command
{
    protected $signature = 'requests:reading-replay
        {--prompt= : файл с другим текстом промпта (по умолчанию — нынешний)}
        {--corpus : и заявки из storage/app/reading-corpus, а не только проверенные кураторами}
        {--limit=0 : не больше стольких случаев}
        {--show=20 : сколько расхождений показать}';

    protected $description = 'Новое чтение писем: прогнать контрольный набор и сравнить с прежними ответами';

    public function handle(LetterReadingService $reading): int
    {
        $system = null;
        if ($this->option('prompt')) {
            $system = is_file((string) $this->option('prompt')) ? (string) file_get_contents((string) $this->option('prompt')) : '';
            if (trim($system) === '') {
                $this->error('Файл промпта не найден или пуст.');

                return self::FAILURE;
            }
        }
        $cases = $this->cases();
        if ($cases === []) {
            $this->warn('Контрольный набор пуст: кураторы ещё не проверили ни одного чтения.');

            return self::SUCCESS;
        }
        $was = $now = ['positions' => [0, 0], 'decision' => [0, 0], 'threads' => [0, 0], 'step' => [0, 0]];
        $worse = [];
        $failed = 0;
        $table = $reading->table();
        foreach ($cases as $c) {
            try {
                $answers = LetterReadingService::clean($reading->ask($c['input'], $system)['answers'], $c['facts']);
            } catch (\Throwable $e) {
                $failed++;
                $this->warn($c['code'].': '.$e->getMessage());

                continue;
            }
            $right = $c['right'] ?? StepVerb::fromLive($table->decide($c['facts'], $c['gold'])['verb']);
            $before = $this->score($c['before'], $c, $right, $table);
            $after = $this->score($answers, $c, $right, $table);
            foreach ($after as $k => [$hit, $all]) {
                $was[$k] = [$was[$k][0] + $before[$k][0], $was[$k][1] + $all];
                $now[$k] = [$now[$k][0] + $hit, $now[$k][1] + $all];
                if ($hit < $before[$k][0]) {
                    $worse[] = [$c['code'], self::LABELS[$k], $before[$k][0].' → '.$hit.' из '.$all];
                }
            }
        }
        $pct = fn (array $x) => $x[1] ? $x[0].' из '.$x[1].' ('.round(100 * $x[0] / $x[1]).'%)' : '—';
        $this->info('Промпт '.($system === null ? LetterReadingPrompt::VERSION : basename((string) $this->option('prompt'))).', случаев '.(count($cases) - $failed).($failed ? ', не прочитано '.$failed : ''));
        $this->table(['', 'было', 'стало'], array_map(fn ($k) => [self::LABELS[$k], $pct($was[$k]), $pct($now[$k])], array_keys($now)));
        if ($worse !== [] && (int) $this->option('show') > 0) {
            $this->line('Стало хуже:');
            $this->table(['заявка', 'что', 'совпало с эталоном'], array_slice($worse, 0, (int) $this->option('show')));
        }
        $ok = $failed === 0 && self::notWorse($was, $now);
        $ok ? $this->info('Не хуже прежнего — можно выкладывать.') : $this->error($failed ? 'Прочитаны не все случаи — вывода нет.' : 'Хуже прежнего — не выкладывать.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private const LABELS = ['positions' => 'просил ли клиент', 'decision' => 'решение клиента', 'threads' => 'что открыто', 'step' => 'шаг'];

    /** Шаг — главное: он не должен просесть; из остальных ответов в сумме тоже не меньше прежнего. */
    public static function notWorse(array $was, array $now): bool
    {
        $sum = fn (array $x) => $x['positions'][0] + $x['decision'][0] + $x['threads'][0];

        return $now['step'][0] >= $was['step'][0] && $sum($now) >= $sum($was);
    }

    private function score(array $answers, array $c, ?StepVerb $right, \App\Services\Request\Reading\RequestStepTable $table): array
    {
        $verb = StepVerb::fromLive($table->decide($c['facts'], $answers)['verb']);

        // У точек кураторов эталон — шаг: ответы по отдельности куратор не размечает.
        $answersScore = $c['gold'] !== null ? ReadingQuestions::score($answers, $c['gold'], $c['facts']) : ['positions' => [0, 0], 'decision' => [0, 0], 'threads' => [0, 0]];

        return $answersScore + ['step' => $right === null ? [0, 0] : [(int) ($verb === $right), 1]];
    }

    /** @return list<array{code: string, input: string, facts: array, before: array, gold: ?array, right: ?StepVerb}> */
    private function cases(): array
    {
        // Точки лент, разобранных кураторами: верный шаг на момент чтения (молчание у точки — шаг системы верен).
        $out = [];
        $cases = ReviewCase::query()->whereIn('verdict', [ReviewCase::RIGHT, ReviewCase::WRONG])->whereNotNull('points')->with('request:id,internal_code')->orderBy('id')->get();
        $readings = RequestReading::query()->whereIn('id', $cases->flatMap(fn (ReviewCase $c) => array_column((array) $c->points, 'reading')))->get()->keyBy('id');
        foreach ($cases as $c) {
            foreach ((array) $c->points as $p) {
                $r = $readings[$p['reading']] ?? null;
                $right = StepVerb::tryFrom((string) ($p['right'] ?? $p['verb']));
                if ($r !== null && $right !== null) {
                    $out[] = ['code' => $c->request?->internal_code.' '.$r->created_at->format('d.m H:i'), 'input' => (string) $r->input, 'facts' => (array) $r->facts,
                        'before' => (array) $r->answers, 'gold' => null, 'right' => $right];
                }
            }
        }
        if ($this->option('corpus')) {
            foreach (glob(storage_path('app/reading-corpus/*.json')) ?: [] as $file) {
                $c = json_decode((string) file_get_contents($file), true);
                if (is_array($c) && isset($c['input'], $c['facts'], $c['gold'])) {
                    $out[] = ['code' => (string) ($c['code'] ?? basename($file, '.json')), 'input' => $c['input'], 'facts' => $c['facts'], 'before' => $c['before'] ?? $c['gold'], 'gold' => $c['gold'], 'right' => null];
                }
            }
        }
        $limit = (int) $this->option('limit');

        return $limit > 0 ? array_slice($out, 0, $limit) : $out;
    }
}
