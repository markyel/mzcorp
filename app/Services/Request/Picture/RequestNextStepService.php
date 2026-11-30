<?php

namespace App\Services\Request\Picture;

use App\Prompts\Request\NextStepPrompt;
use App\Services\AI\OpenAIChatService;
use Illuminate\Support\Facades\Log;

/**
 * Совет менеджеру по заявке: следующий шаг выбирают правила по картине (RequestNextStepRules), модель пишет предмет
 * и комментарий (NextStepPrompt). Модель не ответила — шаг всё равно есть, с основанием от правил.
 */
class RequestNextStepService
{
    public function __construct(private readonly OpenAIChatService $chat)
    {
    }

    /** @return array{verb: string, object: string, comment: string, basis: string, acts: bool} */
    public function advise(array $picture): array
    {
        return $this->describe($picture, RequestNextStepRules::decide($picture, now(), \App\Models\ClientNotificationTemplate::enabledTypes()));
    }

    /**
     * Шаг, выбранный правилами, — с предметом и комментарием от модели.
     *
     * @param  array{verb: string, owed: ?array, family: list<string>, why: string}  $rule
     * @return array{verb: string, object: string, comment: string, basis: string, acts: bool}
     */
    public function describe(array $picture, array $rule): array
    {
        $step = ['verb' => $rule['verb'], 'object' => '', 'comment' => '', 'basis' => $rule['why'],
            'acts' => ! in_array($rule['verb'], RequestNextStepRules::IDLE, true)];
        if ($rule['verb'] === 'Ничего не делать') {
            return $step;
        }
        try {
            // Текст с днями «прошло / осталось», посчитанными кодом на сейчас.
            $res = $this->chat->chat([
                ['role' => 'system', 'content' => NextStepPrompt::system()],
                ['role' => 'user', 'content' => NextStepPrompt::user(RequestPictureText::render($picture, now()), now()->format('d.m.y H:i'), $rule['family'], $rule['why'])],
            ], 'gpt-4o-mini', ['response_format' => ['type' => 'json_object'], 'temperature' => 0, 'max_tokens' => 800]);
            $a = json_decode((string) ($res['content'] ?? ''), true);
        } catch (\Throwable $e) {
            Log::warning('RequestNextStep: model failed', ['error' => $e->getMessage()]);

            return $step;
        }
        if (is_array($a)) {
            // Глагол — только из данных правилами; иное — оставляем шаг правил.
            if (in_array($a['verb'] ?? null, $rule['family'], true)) {
                $step['verb'] = $a['verb'];
            }
            $step['object'] = mb_substr(trim((string) ($a['object'] ?? '')), 0, 80);
            $step['comment'] = mb_substr(trim((string) ($a['comment'] ?? '')), 0, 300);
        }

        return $step;
    }
}
