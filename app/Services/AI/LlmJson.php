<?php

namespace App\Services\AI;

/**
 * Ответ модели на запрос с response_format=json_object. Режим гарантирует JSON, но не объект: с 14.12.2026 Qwen у
 * Alibaba (RouterAI) вместо {"best_index": null, …} отвечает голым null, а в соседнем проекте объект приходил строкой
 * ("{\"items\": …}"). Службы ждут объект: json_decode давал null или строку, и ответ терялся.
 */
class LlmJson
{
    /** @param  array<string, mixed>  $options */
    public static function expected(array $options): bool
    {
        return in_array($options['response_format']['type'] ?? null, ['json_object', 'json_schema'], true);
    }

    /**
     * Текст JSON-объекта (или списка) из ответа: как есть, из строки со вложенным JSON, из блока ```json или из текста
     * вокруг. Null — объекта в ответе нет (null, число, обычный текст, обрезанный JSON).
     */
    public static function object(string $content): ?string
    {
        $text = trim($content);
        // Строка в строке — не больше двух слоёв.
        for ($i = 0; $i < 3; $i++) {
            $value = json_decode($text, true);
            if (is_array($value)) {
                return $text;
            }
            if (! is_string($value)) {
                break;
            }
            $text = trim($value);
        }
        if (preg_match('/```(?:json)?\s*(.+?)\s*```/su', $text, $m) && is_array(json_decode($m[1], true))) {
            return $m[1];
        }
        $from = strpos($text, '{');
        $to = strrpos($text, '}');
        if ($from !== false && $to !== false && $to > $from) {
            $part = substr($text, $from, $to - $from + 1);
            if (is_array(json_decode($part, true))) {
                return $part;
            }
        }

        return null;
    }
}
