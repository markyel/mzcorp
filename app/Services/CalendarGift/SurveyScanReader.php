<?php

namespace App\Services\CalendarGift;

use App\Enums\SurveyGrade;
use App\Models\CalendarGiftRecipient;
use App\Models\CalendarGiftSurvey;
use App\Models\CalendarGiftSurveyScan;
use App\Prompts\CalendarGift\ReadSurveyScanPrompt;
use App\Services\AI\OpenAIChatService;
use App\Services\AI\RouterAiGateway;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Чтение скана анкеты двумя моделями (services.routerai.vision_cross_check, первая — основная): где разошлись, сотрудник
 * увидит «сверьте». Сама CRM анкету не сохраняет — только после проверки (CalendarSurveyScanService::accept).
 */
class SurveyScanReader
{
    private const MAX_TOKENS = 2000;

    /** Поля, где расхождение моделей важно: по ним календарь попадёт к человеку. */
    private const CONTACTS = ['contact_name', 'company_name', 'phone', 'email', 'invoice_number'];

    public function __construct(
        private readonly OpenAIChatService $ai,
        private readonly RouterAiGateway $router,
        private readonly SurveyScanImage $image,
        private readonly ReadSurveyScanPrompt $prompt,
    ) {}

    public function read(CalendarGiftSurveyScan $scan): void
    {
        $jpeg = $this->image->page($scan);
        Storage::disk(CalendarGiftSurveyScan::DISK)->put($scan->pagePath(), $jpeg);
        $messages = $this->prompt->build('data:image/jpeg;base64,'.base64_encode($jpeg));

        $models = array_values(array_filter(array_map('trim', explode(',', (string) config('services.routerai.vision_cross_check', '')))));
        [$first, $firstModel] = $this->ask($messages, $models[0] ?? null);
        $second = null;
        if (($first['is_form'] ?? true) !== false && count($models) > 1 && $this->router->enabled()) {
            try {
                [$second, $secondModel] = $this->ask($messages, $models[1]);
                // Основной канал лежит — в резерве на обе проверки отвечает одна и та же модель: это не сверка (28.12.2026).
                $second = RouterAiGateway::sameModel($firstModel, $secondModel) ? null : $second;
            } catch (\Throwable $e) {
                Log::warning('CalendarGift: survey scan not cross-checked', ['scan_id' => $scan->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }
        $answers = self::normalize($first, $second);
        $scan->forceFill([
            'status' => $answers === null ? CalendarGiftSurveyScan::STATUS_NOT_FORM : CalendarGiftSurveyScan::STATUS_READ,
            'answers' => $answers,
            'read_at' => now(),
        ])->save();
        Log::info('CalendarGift: survey scan read', ['scan_id' => $scan->id, 'status' => $scan->status, 'checked' => $second !== null, 'doubts' => $answers['doubts'] ?? []]);
    }

    /** @param  list<array<string, mixed>>  $messages  @return array{0: array<string, mixed>, 1: string} ответ и модель, которая его дала */
    private function ask(array $messages, ?string $model): array
    {
        $r = $this->ai->chat($messages, (string) config('services.openai.vision_model'), ['temperature' => 0, 'max_tokens' => self::MAX_TOKENS,
            'response_format' => ['type' => 'json_object']] + ($model !== null ? ['routerai_model' => $model] : []));
        $data = json_decode((string) $r['content'], true);
        if (! is_array($data) || ! array_key_exists('is_form', $data)) {
            throw new RuntimeException('Модель не вернула анкету: '.mb_substr((string) $r['content'], 0, 200));
        }

        return [$data, (string) ($r['raw']['model'] ?? $model)];
    }

    /**
     * Ответ модели → черновик для проверки; null — на странице не анкета.
     * doubts — поля, которые сотрудник обязан сверить: отметок нет или несколько, модели прочитали по-разному.
     *
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>|null  $second  null — второй проверки не было
     * @return array<string, mixed>|null
     */
    public static function normalize(array $first, ?array $second): ?array
    {
        if (($first['is_form'] ?? true) === false) {
            return null;
        }
        $out = ['checked' => $second !== null];
        $doubts = [];
        foreach (array_keys(CalendarGiftSurvey::RATINGS) as $q) {
            $marks = self::marks($first[$q] ?? null);
            $out[$q] = count($marks) === 1 ? $marks[0] : null;
            $out[$q.'_comment'] = self::text($first[$q]['comment'] ?? null);
            if (count($marks) !== 1 || ($second !== null && self::marks($second[$q] ?? null) !== $marks)) {
                $doubts[] = $q;
            }
            if (self::unclear($out[$q.'_comment'], $second === null ? null : self::text($second[$q]['comment'] ?? null), $second !== null)) {
                $doubts[] = $q.'_comment';
            }
        }
        foreach (array_keys(CalendarGiftSurvey::TEXTS) as $q) {
            $out[$q] = self::text($first[$q] ?? null);
            if (self::unclear($out[$q], $second === null ? null : self::text($second[$q] ?? null), $second !== null)) {
                $doubts[] = $q;
            }
        }
        foreach (self::CONTACTS as $field) {
            $out[$field] = self::text($first[$field] ?? null);
            if (str_contains($out[$field], '[…]') || ($second !== null && self::key($out[$field], $field) !== self::key(self::text($second[$field] ?? null), $field))) {
                $doubts[] = $field;
            }
        }
        $out['delivery'] = self::delivery($first);
        if ($out['delivery'] === null || ($second !== null && self::delivery($second) !== $out['delivery'])) {
            $doubts[] = 'delivery';
        }
        $out['consent'] = ($first['consent'] ?? false) === true;
        $out['signed'] = ($first['signed'] ?? false) === true;
        $out['doubts'] = $doubts;

        return $out;
    }

    /** @return list<int> отмеченные оценки, от лучшей к худшей */
    private static function marks(mixed $answer): array
    {
        $marks = array_map(fn ($m) => mb_strtolower(trim((string) (is_scalar($m) ? $m : ''))), (array) ($answer['marks'] ?? []));

        return array_values(array_map(fn (SurveyGrade $g) => $g->value,
            array_filter(SurveyGrade::cases(), fn (SurveyGrade $g) => in_array(mb_strtolower($g->label()), $marks, true))));
    }

    private static function text(mixed $value): string
    {
        $text = is_scalar($value) && ! is_bool($value) ? trim((string) $value) : '';

        return in_array(mb_strtolower($text), ['null', '-', '—'], true) ? '' : $text;
    }

    /** Слово не разобрано, или одна модель увидела текст, а другая — пустую строку. */
    private static function unclear(string $text, ?string $other, bool $checked): bool
    {
        return str_contains($text, '[…]') || ($checked && ($text === '') !== ($other === ''));
    }

    private static function key(string $value, string $field): string
    {
        if ($field === 'phone') {
            return substr((string) preg_replace('/\D+/', '', $value), -10);
        }

        return (string) preg_replace('/[^\p{L}\d@]+/u', '', str_replace('ё', 'е', mb_strtolower($value)));
    }

    private static function delivery(array $answer): ?string
    {
        $pickup = ($answer['pickup'] ?? false) === true;
        $order = ($answer['with_order'] ?? false) === true;

        return $pickup === $order ? null : ($pickup ? CalendarGiftRecipient::DELIVERY_PICKUP : CalendarGiftRecipient::DELIVERY_WITH_ORDER);
    }
}
