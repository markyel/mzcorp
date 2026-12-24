<?php

namespace App\Services\Request;

use App\Models\RequestItem;

/**
 * Текст вопроса клиенту по шаблону и правка черновика вопросов по позиции. Один и тот же текст нужен черновику письма
 * (ClarificationPanel) и кнопкам вопросов (PositionPanel): по нему кнопка узнаёт, что вопрос уже в черновике.
 */
class ClarificationQuestionText
{
    public static function resolve(?RequestItem $item, ?string $template, ?string $label = null, ?string $itemName = null): string
    {
        $tpl = trim((string) $template);
        if ($tpl === '') {
            // Fallback по label: «Уточните <label>».
            $tpl = $label
                ? sprintf('Уточните, пожалуйста: %s.', mb_strtolower($label))
                : 'Уточните, пожалуйста, эту позицию.';
        }
        // Подстановка плейсхолдеров KB-шаблона. Источник истины ключей —
        // QuestionGenerationService::generate(): position_number, item_name,
        // brand, category_name.
        $name = $itemName !== null && $itemName !== '' ? $itemName : (string) ($item->parsed_name ?? '');
        $tpl = strtr($tpl, [
            '{position_number}' => (string) ($item->position ?? ''),
            '{item_name}' => $name,
            '{name}' => $name,
            '{item}' => $name,
            '{brand}' => (string) ($item->parsed_brand ?? ''),
            '{category_name}' => (string) ($item?->kbCategory?->name ?? $item?->category ?? ''),
        ]);

        // Safety net: неизвестный плейсхолдер (новый ключ, не описанный выше) — удалить, чтобы литерал вида «{xxx}»
        // НИКОГДА не уехал в письмо клиенту. Заодно сжимаем двойные пробелы, которые могут остаться.
        $tpl = (string) preg_replace('/\{[a-zA-Z_][a-zA-Z0-9_]*\}/u', '', $tpl);

        return trim((string) preg_replace('/[ \t]{2,}/u', ' ', $tpl));
    }

    /** Убрать вопрос из черновика; остальное — другие вопросы и дописанное менеджером — остаётся. */
    public static function without(string $draft, string $question): string
    {
        $at = $question === '' ? false : mb_strpos($draft, $question);
        if ($at === false) {
            return trim($draft);
        }
        $rest = mb_substr($draft, 0, $at).mb_substr($draft, $at + mb_strlen($question));

        return implode("\n", array_filter(array_map('trim', explode("\n", $rest)), fn ($line) => $line !== ''));
    }
}
