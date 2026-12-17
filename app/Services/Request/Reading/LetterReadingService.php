<?php

namespace App\Services\Request\Reading;

use App\Models\Request;
use App\Models\RequestReading;
use App\Prompts\Request\LetterReadingPrompt;
use App\Services\AI\OpenAIChatService;
use App\Services\Calendar\RussianWorkingDayService;
use App\Services\Settings\SettingsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Новое чтение писем (v4): факты из базы → модель отвечает на закрытые вопросы с цитатами → шаг по таблице. Один вызов
 * модели на новое письмо: читается вся лента заявки. Пока работает рядом с боевой картиной и на менеджера не влияет.
 */
class LetterReadingService
{
    public function __construct(
        private readonly RequestFacts $facts,
        private readonly OpenAIChatService $chat,
        private readonly RussianWorkingDayService $calendar,
        private readonly SettingsService $settings,
    ) {}

    public static function covers(Request $r): bool
    {
        return (bool) config('services.request_reading.enabled', false) && ! $r->merged_into_id && $r->created_at !== null
            && $r->created_at->gte(Carbon::parse((string) config('services.request_reading.since', '2026-12-18')));
    }

    /** Прочитать заявку, если с прошлого раза пришли письма. Null — читать нечего или модель не ответила (след — в error). */
    public function read(Request $r, bool $force = false): ?RequestReading
    {
        $f = $this->facts->build($r);
        $last = RequestReading::latestFor($r->id);
        if (! $force && $last !== null && $last->letters_hash === $f['hash'] && $last->prompt_version === LetterReadingPrompt::VERSION) {
            return $last;
        }
        $row = ['request_id' => $r->id, 'letters_hash' => $f['hash'], 'evaluated_at' => $f['hard']['T'], 'facts' => $f['hard'], 'input' => $f['text'], 'prompt_version' => LetterReadingPrompt::VERSION];
        try {
            $res = $this->ask($f['text']);
            $answers = self::clean($res['answers'], $f['hard']);

            return RequestReading::query()->create($row + ['answers' => $answers, 'step' => $this->table()->decide($f['hard'], $answers), 'model' => $res['model']]);
        } catch (\Throwable $e) {
            Log::warning('LetterReading: not read', ['request_id' => $r->id, 'error' => $e->getMessage()]);
            RequestReading::query()->create($row + ['error' => mb_substr($e->getMessage(), 0, 500)]);

            return null;
        }
    }

    /**
     * Ответы модели на один вход. $system — другой промпт: проверка правки на контрольном наборе.
     *
     * @return array{answers: array<string, mixed>, model: string}
     */
    public function ask(string $text, ?string $system = null): array
    {
        $res = $this->chat->chat([['role' => 'system', 'content' => $system ?? LetterReadingPrompt::system()], ['role' => 'user', 'content' => $text]],
            (string) config('services.request_reading.model', 'gpt-4o-mini'), ['response_format' => ['type' => 'json_object'], 'temperature' => 0, 'max_tokens' => 9000]);
        $answers = json_decode((string) ($res['content'] ?? ''), true);
        if (! is_array($answers) || ! isset($answers['positions'], $answers['threads'])) {
            throw new \RuntimeException('ответ без разбора: '.mb_substr((string) ($res['content'] ?? ''), 0, 120));
        }

        return ['answers' => $answers, 'model' => mb_substr((string) ($res['raw']['model'] ?? ''), 0, 64)];
    }

    /**
     * Шаг на сейчас по уже готовому чтению: сроки и статусы меняются и без новых писем, модель для этого не нужна.
     *
     * @return array<string, mixed>|null
     */
    public function stepNow(Request $r, RequestReading $reading): ?array
    {
        try {
            return $this->table()->decide($this->facts->build($r)['hard'], (array) $reading->answers);
        } catch (\Throwable $e) {
            Log::warning('LetterReading: step not built', ['request_id' => $r->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** Таблица шагов с нормами и порогами из настроек системы. */
    public function table(): RequestStepTable
    {
        return new RequestStepTable(
            (array) config('services.request_picture.remind_days', []),
            [
                'clarification_days' => (int) $this->settings->get('auto_close.clarification_days', 4),
                'quote_days' => (int) $this->settings->get('auto_close.quote_days', 5),
                'invoice_days' => (int) $this->settings->get('auto_close.invoice_days', 5),
                'reminder_grace_days' => (int) $this->settings->get('auto_close.reminder_grace_days', 3),
            ],
            fn (string $at, int $n): string => $this->calendar->addBusinessDays(Carbon::parse($at), $n)->toDateString(),
        );
    }

    /** Только то, что спрашивали, по позициям, которые есть: лишнее и выдуманные номера не храним. */
    public static function clean(array $answers, array $hard): array
    {
        $ns = array_map(fn ($p) => (int) $p['n'], $hard['positions']);
        $list = fn (string $k) => array_values(array_filter((array) ($answers[$k] ?? []), 'is_array'));

        return [
            'positions' => array_values(array_filter($list('positions'), fn ($p) => in_array((int) ($p['n'] ?? 0), $ns, true))),
            'missing' => $list('missing'), 'threads' => $list('threads'), 'reminders' => $list('reminders'),
            'decision' => is_array($answers['decision'] ?? null) ? $answers['decision'] : ['value' => 'не видно'],
            'unseen' => array_values((array) ($answers['unseen'] ?? [])), 'mismatch' => (array) ($answers['mismatch'] ?? []), 'deadline' => $answers['deadline'] ?? null,
            'reader_step' => is_array($answers['reader_step'] ?? null) ? $answers['reader_step'] : null, 'notes' => mb_substr((string) ($answers['notes'] ?? ''), 0, 1000),
        ];
    }
}
