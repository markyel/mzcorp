<?php

namespace Tests\Unit\Support;

use App\Support\HtmlIndent;
use PHPUnit\Framework\TestCase;

class HtmlIndentTest extends TestCase
{
    public function test_template_indent_is_cut_but_words_and_user_text_stay(): void
    {
        $this->assertSame("<div>\n<b>Плата РА</b>\nещё  два</div>", HtmlIndent::strip("<div>\r\n        <b>Плата РА</b>   \n\n\n    ещё  два</div>"));

        $text = "<textarea rows=\"2\">строка\n    вторая</textarea>";
        $pre = "<pre>a\n   b</pre>";
        $this->assertSame("<p>\n{$text}\n{$pre}", HtmlIndent::strip("<p>\n    {$text}\n    {$pre}"));
    }
}
