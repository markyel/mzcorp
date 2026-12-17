<?php

namespace App\Services\AI;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Резервный шлюз к моделям (Beget AI Gateway, OpenAI-совместимый): когда основной канал
 * OpenAI недоступен — кончились деньги (21.10.2026: insufficient_quota с полуночи, весь ИИ
 * встал), ключ отозван, сервис перегружен или не отвечает, — тот же запрос уходит через
 * шлюз. Ошибка в самом запросе (400) не переключает: шлюз ответил бы так же.
 *
 * Включается ключом OPENAI_FALLBACK_API_KEY; названия моделей у шлюза — через
 * OPENAI_FALLBACK_MODEL_PREFIX / OPENAI_FALLBACK_MODELS (JSON «наша → у шлюза»).
 *
 * С 04.12.2026 резервы по порядку CHAIN: polza.ai (POLZA_AI_*), ИИ-шлюз Beget (BEGET_AI_*), затем Reg.cloud (OPENAI_FALLBACK_*).
 * Шлюз не ответил или ответил ошибкой доступности — тот же запрос в следующий. Шлюз без ключа пропускается.
 */
class OpenAIFallbackGateway
{
    /** Статусы основного канала, при которых идём в резерв. */
    public const FALLBACK_STATUSES = [401, 402, 403, 404, 408, 409, 429, 500, 502, 503, 504];

    /** Шлюз Beget отклоняет запрос без max_tokens, если оценка стоимости больше баланса. */
    private const DEFAULT_MAX_TOKENS = 4096;

    private const MIN_MAX_TOKENS = 1000;

    /** Резервные шлюзы по порядку (ключи настроек): polza.ai, Beget, затем Reg.cloud. */
    public const CHAIN = ['services.openai.polza', 'services.openai.beget', 'services.openai.fallback'];

    /** Есть хоть один резерв; для эмбеддингов — с включёнными эмбеддингами той же модели. */
    public function enabled(?string $path = null): bool
    {
        return self::gateways($path) !== [];
    }

    /**
     * Включённые шлюзы по порядку: с ключом; для эмбеддингов — только с embeddings (векторы другой модели несовместимы).
     *
     * @return list<string>
     */
    public static function gateways(?string $path = null): array
    {
        return array_values(array_filter(self::CHAIN, fn (string $key) => trim((string) config($key.'.api_key')) !== ''
            && ($path !== '/v1/embeddings' || (bool) config($key.'.embeddings'))));
    }

    /** Идти ли в резерв: основной канал не ответил или ответил ошибкой доступности. */
    public static function shouldFallback(?Response $response, ?Throwable $error = null): bool
    {
        if ($response === null) {
            return $error !== null; // нет соединения, таймаут
        }

        return in_array($response->status(), self::FALLBACK_STATUSES, true);
    }

    /** Название модели у шлюза: явная замена, иначе префикс провайдера. */
    public static function modelFor(string $model, string $gateway = 'services.openai.fallback'): string
    {
        $map = config($gateway.'.models');
        $map = is_array($map) ? $map : (json_decode((string) $map, true) ?: []);
        if (isset($map[$model])) {
            return (string) $map[$model];
        }

        return self::byDefault($model, $gateway);
    }

    /** Без явной замены: префикс провайдера, иначе модель по умолчанию (шлюз не знает наших старых названий). */
    private static function byDefault(string $model, string $gateway): string
    {
        $prefix = (string) config($gateway.'.model_prefix', '');
        if ($prefix !== '') {
            return $prefix.$model;
        }

        return (string) (config($gateway.'.default_model') ?: $model);
    }

    /**
     * Запрос прямо в шлюз (не резерв): модели, которых нет у основного канала, — посты медиаплана
     * пишет gpt-6.1-sol (решение 2026-10-22: связнее gpt-4o, ~2 ₽ за пост). Ответ — как у
     * OpenAIChatService::chat; расход — в ai_usage_daily (канал «gateway»).
     *
     * @param  list<array<string, mixed>>  $messages
     * @param  array<string, mixed>  $options  response_format и т.п.; temperature моделям шлюза не передаём
     * @return array{content: string, usage: array<string, mixed>, raw: array<string, mixed>}
     */
    public function chat(array $messages, string $model, array $options = [], int $timeout = 180): array
    {
        unset($options['temperature']);
        $payload = ['model' => $model, 'messages' => $messages] + $options;
        // Рассуждающей модели нужен запас: при малом лимите ответ пустой; платим только за потраченное.
        if (! isset($payload['max_tokens']) && ! isset($payload['max_completion_tokens'])) {
            $payload['max_completion_tokens'] = 8000;
        }

        $gateway = self::gateways()[0] ?? 'services.openai.fallback';
        $response = Http::withHeaders([
            'Authorization' => 'Bearer '.config($gateway.'.api_key'),
            'Content-Type' => 'application/json',
        ])->timeout($timeout)->post(rtrim((string) config($gateway.'.base_url'), '/').'/v1/chat/completions', $payload);
        if ($response->failed()) {
            throw new \RuntimeException('AI gateway: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
        }
        $data = (array) $response->json();
        AiUsageMeter::record((string) ($data['model'] ?? $model), (array) ($data['usage'] ?? []), 'gateway');

        return ['content' => (string) data_get($data, 'choices.0.message.content', ''), 'usage' => (array) ($data['usage'] ?? []), 'raw' => $data];
    }

    /**
     * Тот же запрос через шлюз (path — «/v1/chat/completions», «/v1/embeddings»).
     *
     * @param  array<string, mixed>  $payload
     */
    public function post(string $path, array $payload, string $why, int $timeout = 120): Response
    {
        $response = null;
        $error = null;
        foreach ($gateways = self::gateways($path) as $i => $gateway) {
            try {
                $response = $this->postTo($gateway, $path, $payload, $why, $timeout);
                $error = null;
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                $response = null;
                $error = $e;
            }
            if (! self::shouldFallback($response, $error)) {
                return $response;
            }
            if (isset($gateways[$i + 1])) {
                Log::warning('OpenAI fallback: reserve gateway failed, trying the next', ['gateway' => $gateway, 'status' => $response?->status(), 'error' => mb_substr((string) ($error?->getMessage() ?? $response?->body()), 0, 200)]);
            }
        }
        if ($response === null) {
            throw $error ?? new \RuntimeException('OpenAI fallback: no reserve gateway');
        }

        return $response;
    }

    /** @param  array<string, mixed>  $payload */
    private function postTo(string $gateway, string $path, array $payload, string $why, int $timeout): Response
    {
        // Чатовые модели — по замене / модели по умолчанию; эмбеддинги — под своим названием
        // (у шлюза та же text-embedding-3-small; чатовая модель вместо неё — 400).
        $payload['model'] = $path === '/v1/chat/completions'
            ? self::modelFor((string) ($payload['model'] ?? ''), $gateway)
            : (string) ($payload['model'] ?? '');
        // Рассуждения выключены (настройка шлюза reasoning_off): Qwen 3.6 на polza.ai без этого думал 5,6 с и 1 124 токена на
        // простой ответ, с ним — 0,5 с (проба 04.12.2026). GPT (openai/…) параметр не принимает.
        if ($path === '/v1/chat/completions' && config($gateway.'.reasoning_off') && ! isset($payload['reasoning'])
            && ! str_starts_with((string) $payload['model'], 'openai/')) {
            $payload['reasoning'] = ['enabled' => false];
        }
        // Лимит ответа — не меньше MIN_MAX_TOKENS: дешёвые модели шлюза (gpt-6-luna) сначала рассуждают
        // и при лимите в 20 токенов возвращали пустой ответ; платим только за потраченное.
        if ($path === '/v1/chat/completions' && ! isset($payload['max_completion_tokens'])) {
            // Минимум — из настроек: рассуждающим моделям Reg.cloud (deepseek-v4.1-flash) нужно не меньше 1500.
            $min = max(self::MIN_MAX_TOKENS, (int) config($gateway.'.min_max_tokens', self::MIN_MAX_TOKENS));
            $payload['max_tokens'] = isset($payload['max_tokens']) ? max((int) $payload['max_tokens'], $min) : max(self::DEFAULT_MAX_TOKENS, $min);
        }

        // Раз в час — в лог как ошибка: основной канал лежит, работаем на резерве (за деньги Beget).
        if (Cache::add('openai:fallback:noticed', now()->toIso8601String(), now()->addHour())) {
            Log::error('OpenAI primary unavailable — requests go through the fallback gateway', ['gateway' => $gateway, 'why' => mb_substr($why, 0, 300)]);
        }

        // Резерв принимает не больше N картинок в запросе (Reg.cloud — одну: «Too many images: at most
        // 1 image(s) per request», скан PDF на 10 позиций не разбирался вовсе). Шлём пачками по N с тем же
        // текстом и складываем ответы (mergeJsonAnswers), возвращая фото их номера в исходном запросе.
        $maxImages = max(1, (int) config($gateway.'.max_images', 1));
        if ($path === '/v1/chat/completions' && self::imageCount($payload) > $maxImages) {
            return $this->postImagesInParts($gateway, $payload, $maxImages, $timeout);
        }

        return $this->send($gateway, $path, $payload, $timeout);
    }

    /** @param  array<string, mixed>  $payload */
    private function send(string $gateway, string $path, array $payload, int $timeout): Response
    {
        return Http::withHeaders([
            'Authorization' => 'Bearer '.config($gateway.'.api_key'),
            'Content-Type' => 'application/json',
        ])->timeout($timeout)
            ->retry(2, fn (int $attempt) => 2000 * $attempt, fn ($e) => $e instanceof \Illuminate\Http\Client\RequestException
                && in_array($e->response?->status(), [429, 500, 502, 503], true), throw: false)
            ->post(rtrim((string) config($gateway.'.base_url'), '/').$path, $payload);
    }

    /** Больше картинок за один разбор не шлём: лимит площадки — 20 запросов в минуту на аккаунт. */
    private const MAX_IMAGE_REQUESTS = 10;

    /** @param  array<string, mixed>  $payload */
    public static function imageCount(array $payload): int
    {
        $n = 0;
        foreach ((array) ($payload['messages'] ?? []) as $message) {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $part) {
                $n += (($part['type'] ?? null) === 'image_url') ? 1 : 0;
            }
        }

        return $n;
    }

    /**
     * Запрос с несколькими картинками — несколькими запросами по $size (текст тот же), ответы
     * складываются. Ответ — как от шлюза: первый успешный, с объединённым содержимым и расходом.
     *
     * @param  array<string, mixed>  $payload
     */
    private function postImagesInParts(string $gateway, array $payload, int $size, int $timeout): Response
    {
        $total = self::imageCount($payload);
        $answers = [];
        $first = null;
        $usage = [];
        for ($from = 0; $from < min($total, self::MAX_IMAGE_REQUESTS * $size); $from += $size) {
            $one = $payload;
            $seen = 0;
            foreach ($one['messages'] as $m => $message) {
                if (! is_array($message['content'] ?? null)) {
                    continue;
                }
                $one['messages'][$m]['content'] = array_values(array_filter($message['content'], function ($part) use (&$seen, $from, $size) {
                    if (($part['type'] ?? null) !== 'image_url') {
                        return true;
                    }

                    $n = $seen++;

                    return $n >= $from && $n < $from + $size;
                }));
            }
            $response = $this->send($gateway, '/v1/chat/completions', $one, $timeout);
            if (! $response->successful()) {
                Log::warning('OpenAI fallback: image request failed', ['image' => $from + 1, 'of' => $total, 'status' => $response->status()]);

                continue;
            }
            $data = (array) $response->json();
            $first ??= $data;
            $answers[] = self::shiftImageNumbers((string) data_get($data, 'choices.0.message.content', ''), $from, $size);
            foreach ((array) ($data['usage'] ?? []) as $k => $v) {
                $usage[$k] = is_numeric($v) ? ($usage[$k] ?? 0) + $v : $v;
            }
        }
        if ($total > self::MAX_IMAGE_REQUESTS * $size) {
            Log::warning('OpenAI fallback: too many images, the rest skipped', ['images' => $total, 'sent' => self::MAX_IMAGE_REQUESTS * $size]);
        }
        if ($first === null) {
            return $this->send($gateway, '/v1/chat/completions', $payload, $timeout); // ни одной удачной — вернём честную ошибку площадки
        }
        data_set($first, 'choices.0.message.content', self::mergeJsonAnswers($answers));
        $first['usage'] = $usage;

        return new Response(new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], json_encode($first, JSON_UNESCAPED_UNICODE)));
    }

    /**
     * Номера фото в ответе на часть картинок — в номера исходного запроса. В каждой части модель считает с нуля: с 14 по
     * 17.12.2026 в 52 письмах все позиции получили фото 0, то есть чужое (MZ2026-04411). Номер не из этой части — null.
     */
    public static function shiftImageNumbers(string $answer, int $from, int $size): string
    {
        $data = json_decode((string) LlmJson::object($answer), true);
        if (! is_array($data)) {
            return $answer;
        }
        $shift = fn ($n) => is_int($n) && $n >= 0 && $n < $size ? $n + $from : null;
        $walk = function (array $node, ?string $list = null) use (&$walk, $shift): array {
            foreach ($node as $key => $value) {
                $node[$key] = match (true) {
                    $key === 'image_index', $key === 'index' && $list === 'photo_descriptions' => $shift($value),
                    $key === 'image_indexes' && is_array($value) => array_values(array_filter(array_map($shift, $value), 'is_int')),
                    is_array($value) => $walk($value, is_int($key) ? $list : $key),
                    default => $value,
                };
            }

            return $node;
        };

        return (string) json_encode($walk($data), JSON_UNESCAPED_UNICODE);
    }

    /**
     * Ответы по отдельным картинкам — в один: если все JSON-объекты, списки под одинаковыми ключами
     * объединяются («items» с каждой картинки), прочие поля — из первого ответа, где они есть;
     * иначе тексты через пустую строку.
     *
     * @param  list<string>  $answers
     */
    public static function mergeJsonAnswers(array $answers): string
    {
        $decoded = array_map(fn ($a) => json_decode(trim(preg_replace('/^```(?:json)?|```$/m', '', $a)), true), $answers);
        if ($decoded === [] || in_array(null, array_map(fn ($d) => is_array($d) && ! array_is_list($d) ? $d : null, $decoded), true)) {
            return implode("\n\n", array_filter(array_map('trim', $answers)));
        }
        $merged = [];
        foreach ($decoded as $d) {
            foreach ($d as $key => $value) {
                if (! array_key_exists($key, $merged)) {
                    $merged[$key] = $value;
                } elseif (is_array($merged[$key]) && array_is_list($merged[$key]) && is_array($value) && array_is_list($value)) {
                    $merged[$key] = array_merge($merged[$key], $value);
                }
            }
        }

        return json_encode($merged, JSON_UNESCAPED_UNICODE);
    }
}
