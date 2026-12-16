<?php

namespace Tests\Unit\Analytics;

use App\Services\Analytics\LossReviewService;
use PHPUnit\Framework\TestCase;

/** Правила разбора потерь без КП — на заявках ручного разбора 16.12.2026. */
class LossReviewDecideTest extends TestCase
{
    private function f(array $over): array
    {
        return $over + ['reason' => 'no_client_response_to_clarification', 'comment' => '', 'closed_by_user' => null, 'close_event' => 'system_close_lost',
            'remainder' => false, 'items' => 1, 'matched' => 0, 'with_article' => 0, 'asked' => true, 'our_texts' => [], 'our_last' => null];
    }

    public function test_system_errors(): void
    {
        $this->assertSame(['system_error', 'remainder'], $this->gk(['remainder' => true, 'reason' => 'manual_other', 'comment' => 'бред']));
        $this->assertSame(['system_error', 'duplicate'], $this->gk(['reason' => 'duplicate']));
        $this->assertSame(['system_error', 'post_sale'], $this->gk(['reason' => 'post_sale_correspondence']));
        $this->assertSame(['system_error', 'not_request'], $this->gk(['reason' => 'manual_other', 'comment' => 'Это не заявка']));
        $this->assertSame(['system_error', 'not_request'], $this->gk(['reason' => 'manual_other', 'items' => 0]));
        // «Не по теме», клиенту не писали (бот: «Да»).
        $this->assertSame(['system_error', 'off_topic'], $this->gk(['reason' => 'off_topic', 'our_texts' => []]));
    }

    public function test_honest_refusals(): void
    {
        $this->assertSame(['honest_refusal', 'we_cant_offer'], $this->gk(['reason' => 'we_cant_offer']));
        // ИИ закрыл «не по теме», а по сути — отказ по номенклатуре.
        $this->assertSame(['honest_refusal', 'not_our_range'], $this->gk(['reason' => 'off_topic', 'our_texts' => ['Добрый день, не поставим такую плату.']]));
        // MZ2026-05598: закрыта «не ответил на уточнение», а мы ответили «поставить не сможем».
        $this->assertSame(['honest_refusal', 'not_our_range'], $this->gk(['our_texts' => ['Поставить не сможем. Можем предложить только неликвид со склада 2 шт.']]));
    }

    public function test_underwork_and_silence(): void
    {
        // MZ2026-04543: клиенту не писали, кроме автоответа.
        $this->assertSame(['underwork', 'not_written'], $this->gk(['asked' => false, 'closed_by_user' => 6, 'close_event' => 'manual']));
        // MZ2026-04908: «такой? https://mylift.ru/?code=M26686&fn=view» — без КП.
        $this->assertSame(['underwork', 'link_without_quote'], $this->gk(['our_texts' => ['такой? https://mylift.ru/?code=M26686&fn=view']]));
        // MZ2026-04842: все позиции подобраны, а попросили фото и марку лифта.
        $this->assertSame(['possible_underwork', 'known_item'], $this->gk(['matched' => 3, 'our_texts' => ['прошу фото запчастей и уточнить марку лифта']]));
        // MZ2026-04834: «Фотобарьер DT-42H Centa» — артикул есть, в каталоге нет: просили фото — законно, только пометка.
        $this->assertSame(['client_silent', 'silent_with_article'], $this->gk(['with_article' => 1, 'our_texts' => ['прошу фото фотошторы с размерами']]));
        // «Нужна вилка к этому замку» — вопрос по делу.
        $this->assertSame(['client_silent', 'silent'], $this->gk(['our_texts' => ['Вышлите фото замка и вилки.']]));
        $this->assertSame(['client_declined', 'declined'], $this->gk(['reason' => 'client_declined_timing']));
    }

    private function gk(array $over): array
    {
        $d = LossReviewService::decide($this->f($over));

        return [$d['group'], $d['kind']];
    }
}
