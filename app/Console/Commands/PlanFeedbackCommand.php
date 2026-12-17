<?php

namespace App\Console\Commands;

use App\Models\PlanStepFeedback;
use Illuminate\Console\Command;

/**
 * Замечания менеджеров «Шаг неверный» (PlanStepFeedback) — разбор пачкой: что система не так поняла и как должно быть.
 * По ним правятся правила картины (RequestPictureBuilder / RequestPictureDialog / RequestNextStepRules) и промпты,
 * замечание становится тестом; разобранное помечается — что исправили или почему шаг был верным.
 *
 *   php artisan plan:feedback                       — неразобранные
 *   php artisan plan:feedback --all --days=30       — все за 30 дней
 *   php artisan plan:feedback --json=/tmp/fb.json   — со снимками картины, для разбора
 *   php artisan plan:feedback --review=12 --note="правило «передали на согласование», fea247cc"
 */
class PlanFeedbackCommand extends Command
{
    protected $signature = 'plan:feedback
        {--all : и разобранные}
        {--days=0 : только за N дней (0 — все)}
        {--json= : выгрузить со снимками картины в файл}
        {--review= : пометить замечание (id) разобранным}
        {--note= : что сделали по замечанию (для --review)}';

    protected $description = '«Мой план»: замечания менеджеров «Шаг неверный» — список, выгрузка, отметка о разборе';

    public function handle(): int
    {
        if ($this->option('review')) {
            $fb = PlanStepFeedback::query()->find((int) $this->option('review'));
            if ($fb === null) {
                $this->error('Замечание не найдено.');

                return self::FAILURE;
            }
            $fb->forceFill(['status' => PlanStepFeedback::REVIEWED, 'review_note' => (string) $this->option('note') ?: null, 'reviewed_at' => now()])->save();
            $this->info('Замечание '.$fb->id.' разобрано.');

            return self::SUCCESS;
        }

        $rows = PlanStepFeedback::query()->with(['request:id,internal_code', 'user:id,name'])
            ->when(! $this->option('all'), fn ($q) => $q->where('status', PlanStepFeedback::NEW))
            ->when((int) $this->option('days') > 0, fn ($q) => $q->where('created_at', '>=', now()->subDays((int) $this->option('days'))))
            ->orderBy('id')->get();

        if ($path = $this->option('json')) {
            file_put_contents($path, json_encode($rows->map(fn (PlanStepFeedback $f) => [
                'id' => $f->id, 'at' => $f->created_at?->format('Y-m-d H:i'), 'code' => $f->request?->internal_code, 'manager' => $f->user?->name,
                'step' => $f->action, 'verb' => $f->verb, 'basis' => $f->basis, 'reason' => $f->reason_key,
                'correct' => $f->correct_verb?->value, 'layer' => $f->layer?->value, 'comment' => $f->comment,
                'status' => $f->status, 'review_note' => $f->review_note, 'snapshot' => $f->snapshot,
            ])->all(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $this->info('Выгружено: '.$rows->count().' → '.$path);

            return self::SUCCESS;
        }

        foreach ($rows as $f) {
            $this->line(sprintf('#%d %s · %s · %s', $f->id, $f->created_at?->format('d.m H:i'), $f->request?->internal_code ?? '—', $f->user?->name ?? '—'));
            $this->line('   шаг: '.$f->action.($f->status === PlanStepFeedback::REVIEWED ? '  [разобрано: '.($f->review_note ?? '—').']' : ''));
            if ($f->correct_verb !== null || $f->reason_key !== null) {
                $this->line('   верно: '.($f->correct_verb?->label() ?? '—').' · причина: '
                    .(\App\Enums\StepWrongReason::tryFrom((string) $f->reason_key)?->label() ?? '—').' · слой: '.($f->layer?->label() ?? '—'));
            }
            $this->line('   менеджер: «'.$f->comment.'»');
        }
        $this->info('Замечаний: '.$rows->count());

        return self::SUCCESS;
    }
}
