<?php

namespace App\Support;

/** Отступы шаблона в готовой разметке: перенос строки с пробелами → один перенос. Внутри textarea и pre — как было. */
class HtmlIndent
{
    public static function strip(string $html): string
    {
        return preg_replace('~<(textarea|pre)\b.*?</\1>(*SKIP)(*FAIL)|[ \t\r]*\n[ \t\r\n]*~s', "\n", $html) ?? $html;
    }
}
