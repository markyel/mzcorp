<?php

namespace App\Services\AI;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * RouterAI (routerai.ru) — основной канал моделей (16.11.2026): OpenAI-совместимый API с оплатой в рублях,
 * под одним ключом Qwen, Gemini, GPT и др. Модель — см. modelFor(). Не ответил, ответил ошибкой или пустым
 * ответом — OpenAIChatService шлёт тот же запрос напрямую в OpenAI, как раньше.
 *
 * Предохранитель: RouterAI лежит (нет соединения / таймаут — сразу, 5xx/429 — два раза подряд) — следующие
 * ROUTERAI_DOWN_MINUTES минут запросы идут сразу в OpenAI, без ожидания; раз в час — ошибка в лог.
 * Ошибки отдельного запроса (400, пустой ответ модели) предохранитель не трогают.
 *
 * Включается ROUTERAI_ENABLED и ключом ROUTERAI_API_KEY.
 */
class RouterAiGateway
{
    private const DOWN_KEY = 'routerai:down';

    private const FAILURES_KEY = 'routerai:failures';

    /** Другому провайдеру даём не меньше: ему может достаться длинное КП или пачка фото. */
    private const SECOND_SECONDS = 90;

    public function enabled(): bool
    {
        return (bool) config('services.routerai.enabled') && trim((string) config('services.routerai.api_key')) !== '';
    }

    /** Предохранитель сработал — RouterAI пропускаем до истечения паузы. */
    public static function isDown(): bool
    {
        try {
            return Cache::has(self::DOWN_KEY);
        } catch (Throwable) {
            return false;
        }
    }

    public static function recordSuccess(): void
    {
        try {
            Cache::forget(self::FAILURES_KEY);
        } catch (Throwable) {
        }
    }

    /**
     * Таймаут после начала ответа: cURL 28 «Operation timed out after 120002 milliseconds with 1320 bytes received» —
     * соединение есть, модель не успела. «with 0 bytes received», «Connection timed out», «Resolving timed out» — канала нет.
     */
    public static function slowAnswer(string $why): bool
    {
        return preg_match('/Operation timed out after \d+ milliseconds with ([1-9]\d*) (?:out of \d+ )?bytes received/i', $why) === 1;
    }

    /**
     * Сбой RouterAI: нет ответа (соединение, таймаут без ответа) или нет денег (402) — пауза сразу; 5xx/429 — со
     * второго подряд. Прочие ошибки (400 «модель не принимает параметр», пустой ответ, медленный ответ) — проблема
     * запроса, не канала.
     */
    public static function recordFailure(?Response $response, string $why): void
    {
        try {
            // 402 — нет денег на счёте: пауза сразу. 03.12.2026 без неё каждый из 643 запросов сначала стучался в
            // RouterAI, потом шёл в обход; баланс общий с соседним проектом — пополнят, через паузу RouterAI снова в деле.
            $noMoney = $response?->status() === 402;
            if ($response !== null && ! $noMoney && ! ($response->serverError() || $response->status() === 429)) {
                return;
            }
            // RouterAI ответил, а модель не успела за таймаут — медленный запрос (письмо с 18 фото), а не упавший
            // канал: всех в резерв не шлём. 15.12.2026 так 41 раз за день весь разбор на 5 минут уходил в резерв
            // (polza пуст, у Reg.cloud 20 запросов в минуту) — заявки заводились без позиций (MZ2026-05652).
            if ($response === null && self::slowAnswer($why)) {
                return;
            }
            if ($response !== null && ! $noMoney) {
                $failures = (int) Cache::get(self::FAILURES_KEY, 0) + 1;
                Cache::put(self::FAILURES_KEY, $failures, now()->addMinutes(10));
                if ($failures < 2) {
                    return;
                }
            }
            $minutes = max(1, (int) config('services.routerai.down_minutes', 5));
            Cache::put(self::DOWN_KEY, now()->toIso8601String(), now()->addMinutes($minutes));
            Cache::forget(self::FAILURES_KEY);
            if (Cache::add('routerai:down:noticed', now()->toIso8601String(), now()->addHour())) {
                Log::error('RouterAI unavailable — requests go the reserve way', ['minutes' => $minutes, 'why' => mb_substr($why, 0, 300)]);
            }
        } catch (Throwable) {
        }
    }

    /**
     * Название модели у RouterAI: замена по задаче (класс, вызвавший модель — «RequestItemParsingService»),
     * затем по нашей модели, затем модель по умолчанию; не задана — та же модель OpenAI (gpt-4o → openai/gpt-4o).
     * По задаче — потому что одна gpt-4o разбирает и позиции заявки, и цены поставщика.
     * Запрос с картинкой — модель чтения фото (services.routerai.vision_model), если задана: на 40 фото позиций DeepSeek
     * V4.1 Flash читала маркировку лучше Qwen 3.6 и втрое дешевле (25.11.2026, MZ2026-02962: KLE-MAU-02B прочитано как KLE-HAU-028).
     *
     * @param  list<array<string, mixed>>  $messages
     */
    public static function modelFor(string $model, ?string $caller = null, array $messages = []): string
    {
        // ROUTERAI_BY_CALLER поверх замен по умолчанию (caller_defaults: посты медиаплана — своя модель).
        $byCaller = self::map('services.routerai.by_caller') + array_filter((array) config('services.routerai.caller_defaults', []));
        $caller ??= AiUsageMeter::caller();
        if (isset($byCaller[$caller])) {
            return (string) $byCaller[$caller];
        }
        $vision = trim((string) config('services.routerai.vision_model', ''));
        if ($vision !== '' && self::hasImage($messages)) {
            return $vision;
        }
        $map = self::map('services.routerai.models');
        if (isset($map[$model])) {
            return (string) $map[$model];
        }
        $default = trim((string) config('services.routerai.default_model'));

        return $default !== '' ? $default : (str_contains($model, '/') ? $model : 'openai/'.$model);
    }

    /**
     * Модель запроса у RouterAI: заданная вызывающим (options.routerai_model — сверка фото двумя моделями,
     * RequestItemParsingService::visionChat), иначе по правилам modelFor.
     *
     * @param  array<string, mixed>  $options  опции запроса (или всё тело с messages)
     */
    public static function routedModel(string $model, array $options, array $messages = []): string
    {
        $explicit = trim((string) ($options['routerai_model'] ?? ''));

        return $explicit !== '' ? $explicit : self::modelFor($model, null, $messages ?: (array) ($options['messages'] ?? []));
    }

    /**
     * Одна ли модель ответила на оба запроса (raw.model): у шлюзов одна модель называется по-разному —
     * «deepseek/deepseek-v4.1-flash» у RouterAI, «deepseek-v4.1-flash» у Reg.cloud. Для сверки двумя моделями: когда
     * RouterAI лежит, резерв заданную модель не знает и на оба запроса отвечает своей (28.12.2026).
     */
    public static function sameModel(string $a, string $b): bool
    {
        $name = fn (string $model): string => mb_strtolower(basename(trim($model)));

        return $name($a) !== '' && $name($a) === $name($b);
    }

    /** @param  list<array<string, mixed>>  $messages */
    public static function hasImage(array $messages): bool
    {
        return self::imageCount($messages) > 0;
    }

    /** @param  list<array<string, mixed>>  $messages */
    private static function imageCount(array $messages): int
    {
        $count = 0;
        foreach ($messages as $m) {
            foreach ((array) ($m['content'] ?? []) as $part) {
                if (is_array($part) && (($part['type'] ?? null) === 'image_url' || isset($part['image_url']))) {
                    $count++;
                }
            }
        }

        return $count;
    }

    /** @return array<string, string> */
    private static function map(string $key): array
    {
        $map = config($key);

        return is_array($map) ? $map : (json_decode((string) $map, true) ?: []);
    }

    /**
     * @param  array<string, mixed>  $payload  тело chat/completions с НАШИМ названием модели
     *
     * @throws Throwable нет соединения / таймаут
     */
    public function post(array $payload, ?int $timeout = null): Response
    {
        $client = self::client();

        return ($timeout !== null ? $client->timeout($timeout) : $client)
            ->retry(2, fn (int $attempt, $e) => OpenAIRetry::backoffMs($attempt, $e, 1500, 6000), function ($e) {
                return $e instanceof \Illuminate\Http\Client\RequestException && in_array($e->response?->status(), [429, 500, 502, 503], true);
            }, throw: false)
            ->post(self::url('/chat/completions'), self::prepare($payload));
    }

    /**
     * Запрос с запасным провайдером. RouterAI принимает запрос сразу, а провайдер модели (тогда — Alibaba) иногда держит его в
     * очереди: тот же короткий вопрос — 3 с или 74 с, а с 14.12.2026 50–80 раз в день — больше 120 с. Ждём его меньше
     * (firstTimeout) и повторяем у другого провайдера той же модели. Туда же — ответ без JSON-объекта там, где его ждут
     * (LlmJson). Не вышло — резерв, как раньше. У модели без другого провайдера — прежний полный срок.
     *
     * @param  array<string, mixed>  $payload  тело chat/completions с НАШИМ названием модели
     * @return array{0: ?Response, 1: ?string}  ответ и причина, почему ответа нет
     */
    public function ask(array $payload): array
    {
        $caller = AiUsageMeter::caller();
        $total = max(10, (int) config('services.routerai.timeout', 120));
        $other = self::otherProvider(self::routedModel((string) ($payload['model'] ?? ''), $payload));
        $first = $other === null ? $total : self::firstTimeout($caller, (array) ($payload['messages'] ?? []));
        $started = microtime(true);

        $response = null;
        $why = null;
        try {
            $response = $this->post($payload, $first);
        } catch (Throwable $e) {
            $why = $e->getMessage();
        }

        $slow = $response === null && $first < $total && self::slowAnswer((string) $why);
        $noObject = ! self::shouldFallback($response) && self::withoutObject($response, $payload);
        if ((! $slow && ! $noObject) || $other === null) {
            return [$response, $why];
        }

        $seconds = round(microtime(true) - $started, 1);
        $second = null;
        $secondWhy = null;
        try {
            $second = $this->post(['provider' => $other] + $payload, max(self::SECOND_SECONDS, $total - $first));
        } catch (Throwable $e) {
            $secondWhy = mb_substr($e->getMessage(), 0, 200);
        }
        $good = ! self::shouldFallback($second) && ! self::withoutObject($second, $payload);
        Log::warning($slow ? 'RouterAI: provider is slow, asked another one' : 'RouterAI: answer is not a JSON object, asked another provider', [
            'caller' => $caller,
            'first_seconds' => $seconds,
            'first_provider' => $response?->json('provider'),
            'first_answer' => $response === null ? null : mb_substr((string) $response->json('choices.0.message.content'), 0, 120),
            'second_provider' => $second?->json('provider'),
            'second_status' => $second?->status(),
            'second_error' => $secondWhy,
            'total_seconds' => round(microtime(true) - $started, 1),
            'ok' => $good,
        ]);

        // Второй не помог: после зависания — резерв, после ответа без объекта — первый ответ (служба решит сама).
        return $good ? [$second, null] : [$response, $why];
    }

    /** Сколько ждать первого провайдера: короткие задачи — по настройке, остальные и письма с пачкой фото — timeout_first. */
    public static function firstTimeout(string $caller, array $messages = []): int
    {
        $total = max(10, (int) config('services.routerai.timeout', 120));
        $own = (int) (((array) config('services.routerai.timeouts', []))[$caller] ?? 0);
        if ($own <= 0 || self::imageCount($messages) > 3) {
            $own = (int) config('services.routerai.timeout_first', 75);
        }

        return min($total, max(10, $own));
    }

    /**
     * Другой провайдер той же модели (поле provider запроса RouterAI); не задан — null.
     *
     * @return array<string, mixed>|null
     */
    public static function otherProvider(string $routedModel): ?array
    {
        $other = ((array) config('services.routerai.other_provider', []))[$routedModel] ?? null;

        return is_array($other) && $other !== [] ? $other : null;
    }

    /** Ждали JSON-объект, а его в ответе нет. Обрезанный по лимиту ответ — не сюда: другой провайдер обрежет так же. */
    private static function withoutObject(?Response $response, array $payload): bool
    {
        return $response !== null && LlmJson::expected($payload)
            && $response->json('choices.0.finish_reason') !== 'length'
            && LlmJson::object((string) $response->json('choices.0.message.content')) === null;
    }

    /**
     * Ключ и таймауты RouterAI на запросе; $request — запрос из Http::pool (параллельные пачки).
     * Соединение — быстро: лежащий RouterAI не должен держать запрос; ответ модели — долго (фото — 15 с+).
     */
    public static function client(?PendingRequest $request = null): PendingRequest
    {
        return ($request ?? Http::createPendingRequest())
            ->withToken((string) config('services.routerai.api_key'))
            ->acceptJson()
            ->connectTimeout(max(1, (int) config('services.routerai.connect_timeout', 5)))
            ->timeout(max(10, (int) config('services.routerai.timeout', 120)));
    }

    public static function url(string $path): string
    {
        return rtrim((string) config('services.routerai.base_url'), '/').$path;
    }

    /**
     * Тело chat/completions для RouterAI: наша модель → модель RouterAI, рассуждения выключены, нижний предел max_tokens.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function prepare(array $payload): array
    {
        $payload['model'] = self::routedModel((string) ($payload['model'] ?? ''), $payload);
        unset($payload['routerai_model']);
        // Провайдер модели — наш выбор, а не RouterAI (main_provider); недоступен — RouterAI сам возьмёт другого.
        $main = trim((string) (((array) config('services.routerai.main_provider', []))[$payload['model']] ?? ''));
        if ($main !== '' && ! isset($payload['provider'])) {
            $payload['provider'] = ['order' => [$main], 'ignore' => ['chutes']];
        }
        // Рассуждения выключены (ROUTERAI_REASONING): Qwen с ними разбирал письмо 20–270 с вместо 2 с,
        // на разборе позиций они не нужны.
        // GPT (openai/…) параметр не принимает: RouterAI шлёт его как reasoning_effort, OpenAI отвечает 400,
        // а RouterAI — «200» с ошибкой в теле, и запрос уходил в откат на прямой OpenAI.
        if (! config('services.routerai.reasoning') && ! isset($payload['reasoning']) && ! str_starts_with($payload['model'], 'openai/')) {
            $payload['reasoning'] = ['enabled' => false];
        }
        // Рассуждающие модели (Qwen) при лимите в 20–200 токенов тратят его на рассуждение и отвечают пусто.
        $min = (int) config('services.routerai.min_max_tokens', 1500);
        if (isset($payload['max_tokens'])) {
            $payload['max_tokens'] = max((int) $payload['max_tokens'], $min);
        }
        if (isset($payload['max_completion_tokens'])) {
            $payload['max_completion_tokens'] = max((int) $payload['max_completion_tokens'], $min);
        }

        return $payload;
    }

    /**
     * Остаток на счёте RouterAI, ₽ (GET /credits). Null — не ответил.
     */
    public function credits(): ?float
    {
        try {
            $response = self::client()->timeout(20)->get(self::url('/credits'));
            $credits = $response->successful() ? $response->json('data.credits') : null;

            return is_numeric($credits) ? (float) $credits : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Переключаться ли на OpenAI: нет ответа, любая ошибка (400 у RouterAI бывает «модель не поддерживает
     * параметр» — OpenAI тот же запрос выполнит) или пустой ответ модели.
     */
    public static function shouldFallback(?Response $response): bool
    {
        return $response === null || ! $response->successful()
            || trim((string) ($response->json('choices.0.message.content') ?? '')) === '';
    }
}
