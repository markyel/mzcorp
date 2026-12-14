<?php

namespace Tests\Unit\Mail;

use App\Models\RequestItem;
use App\Prompts\Mail\DecideClarificationsPrompt;
use App\Services\AI\OpenAIChatService;
use App\Services\Request\RequestItemPersister;
use App\Services\RequestItemParsingService;
use Tests\TestCase;

/** Разбор ответа клиента с картиной заявки: «у нас нет пульта, поэтому и заказываем» — не позиция (MZ2026-03621). */
class ReplyItemsContextTest extends TestCase
{
    private function existing(): \Illuminate\Support\Collection
    {
        return collect([
            (new RequestItem)->forceFill(['position' => 1, 'parsed_name' => 'Пульт ревизии эскалатора SJEC разъем 10pin', 'parsed_qty' => 1, 'parsed_unit' => 'шт.', 'is_active' => true]),
            (new RequestItem)->forceFill(['position' => 2, 'parsed_name' => 'Шкив зубчатый электродвигателя АИР-71В8У2', 'parsed_qty' => 1, 'parsed_unit' => 'шт.', 'is_active' => true]),
        ]);
    }

    public function test_not_item_is_dropped_and_an_unsure_new_item_in_an_answer_to_our_question_is_only_suggested(): void
    {
        $this->mock(OpenAIChatService::class, fn ($m) => $m->shouldReceive('chat')->once()->andReturn(['content' => json_encode(['decisions' => [
            ['new_item_index' => 0, 'verdict' => 'not_item', 'confidence' => 'high', 'reasoning' => 'объяснение, пульт уже в заявке'],
            ['new_item_index' => 1, 'verdict' => 'new'],
            ['new_item_index' => 2, 'verdict' => 'new', 'confidence' => 'high'],
            ['new_item_index' => 3, 'verdict' => 'not_item', 'confidence' => 'low'],
        ]])]));

        $split = app(RequestItemParsingService::class)->decideClarifications(
            [['name' => 'Пульт управления лифтом'], ['name' => 'Ремень'], ['name' => 'Ролик', 'article' => 'M01937', 'qty' => 2], ['name' => 'Клинья КВШ']],
            $this->existing(), 1, 'да у нас нет пульта, поэтому мы его и заказываем',
            ['reply_type' => 'clarification_response', 'states' => []],
        );

        // «Не позиция» не выбрасывается — уходит менеджеру предложением вместе с неуверенными новыми.
        $this->assertSame([0, 1, 2, 3], $split['new_indexes']);
        $this->assertSame([0, 1, 3], $split['new_low_indexes']);
        $this->assertSame('Пульт управления лифтом', $split['not_items'][0]['name']);
        $this->assertSame('объяснение, пульт уже в заявке', $split['not_items'][0]['reasoning']);
    }

    public function test_another_kind_of_product_or_a_list_of_variants_is_not_glued_to_a_position(): void
    {
        $existing = collect([
            (new RequestItem)->forceFill(['position' => 1, 'parsed_name' => 'Катушка тормозная Alzola XFRAREVO4900M', 'parsed_qty' => 1, 'parsed_unit' => 'шт.', 'is_active' => true]),
            (new RequestItem)->forceFill(['position' => 2, 'parsed_name' => 'Башмаки кабины роликовые на направляющую 16 мм', 'parsed_qty' => 1, 'parsed_unit' => 'шт.', 'is_active' => true]),
            (new RequestItem)->forceFill(['position' => 3, 'parsed_name' => 'Ролик двери', 'parsed_qty' => 24, 'parsed_unit' => 'шт.', 'is_active' => true]),
        ]);
        $this->mock(OpenAIChatService::class, fn ($m) => $m->shouldReceive('chat')->once()->andReturn(['content' => json_encode(['decisions' => [
            ['new_item_index' => 0, 'verdict' => 'clarification', 'target_position' => 1, 'confidence' => 'high'],
            ['new_item_index' => 1, 'verdict' => 'clarification', 'target_position' => 2, 'confidence' => 'high'],
            ['new_item_index' => 2, 'verdict' => 'clarification', 'target_position' => 2, 'confidence' => 'high'],
            ['new_item_index' => 3, 'verdict' => 'clarification', 'target_position' => 2, 'confidence' => 'high'],
            ['new_item_index' => 4, 'verdict' => 'clarification', 'target_position' => 3, 'confidence' => 'high'],
        ]])]));

        $split = app(RequestItemParsingService::class)->decideClarifications([
            ['name' => 'Плата управления EL.CO MICRO EM PANEL 10'],
            ['name' => 'Башмак роликовый AR0', 'article' => '142043.04'],
            ['name' => 'Башмак роликовый AR1', 'article' => '141896.04'],
            ['name' => 'Башмак роликовый AR3', 'article' => '142836.04'],
            ['name' => 'Запасная часть M21595', 'article' => 'M21595', 'qty' => 24],
        ], $existing, 1, 'ответ', ['reply_type' => 'clarification_response']);

        // Плата к катушке и три башмака с разными артикулами — новые (предложением); код к ролику — уточнение.
        $this->assertSame([0, 1, 2, 3], $split['new_indexes']);
        $this->assertSame([0, 1, 2, 3], $split['new_low_indexes']);
        $this->assertSame(3, $split['clarifications'][0]['target_position']);
        $this->assertSame([0 => 1], $split['related_to']);
    }

    public function test_another_kind_outside_an_answer_to_us_is_suggested_and_variants_stay_new(): void
    {
        // Другой вид не в ответе на наш вопрос — предложением (приёмник CEDES к фотозавесе, MZ2026-03337); башмаки списком — новые.
        $existing = collect([
            (new RequestItem)->forceFill(['position' => 1, 'parsed_name' => 'Катушка тормозная Alzola XFRAREVO4900M', 'parsed_qty' => 1, 'parsed_unit' => 'шт.', 'is_active' => true]),
            (new RequestItem)->forceFill(['position' => 2, 'parsed_name' => 'Башмаки кабины роликовые на направляющую 16 мм', 'parsed_qty' => 1, 'parsed_unit' => 'шт.', 'is_active' => true]),
        ]);
        $this->mock(OpenAIChatService::class, fn ($m) => $m->shouldReceive('chat')->once()->andReturn(['content' => json_encode(['decisions' => [
            ['new_item_index' => 0, 'verdict' => 'clarification', 'target_position' => 1, 'confidence' => 'high'],
            ['new_item_index' => 1, 'verdict' => 'clarification', 'target_position' => 2, 'confidence' => 'high'],
            ['new_item_index' => 2, 'verdict' => 'clarification', 'target_position' => 2, 'confidence' => 'high'],
            ['new_item_index' => 3, 'verdict' => 'clarification', 'target_position' => 2, 'confidence' => 'high'],
        ]])]));

        $split = app(RequestItemParsingService::class)->decideClarifications([
            ['name' => 'Плата управления EL.CO MICRO EM PANEL 10'],
            ['name' => 'Башмак роликовый AR0', 'article' => '142043.04'],
            ['name' => 'Башмак роликовый AR1', 'article' => '141896.04'],
            ['name' => 'Башмак роликовый AR3', 'article' => '142836.04'],
        ], $existing, 1, 'фото для сверки', ['reply_type' => 'other']);

        $this->assertSame([0, 1, 2, 3], $split['new_indexes']);
        $this->assertSame([0], $split['new_low_indexes']);
        $this->assertSame([0 => 1], $split['related_to']);
    }

    public function test_without_an_answer_to_our_question_a_new_item_without_confidence_stays_new(): void
    {
        $this->mock(OpenAIChatService::class, fn ($m) => $m->shouldReceive('chat')->once()->andReturn(['content' => json_encode(['decisions' => [
            ['new_item_index' => 0, 'verdict' => 'new'],
        ]])]));

        $split = app(RequestItemParsingService::class)->decideClarifications([['name' => 'Ремень']], $this->existing(), 1, 'добавьте ремень', ['reply_type' => 'additional_items']);

        $this->assertSame([0], $split['new_indexes']);
        $this->assertSame([], $split['new_low_indexes']);
    }

    public function test_prompt_gets_the_request_context_and_position_states(): void
    {
        $msg = DecideClarificationsPrompt::userMessage(
            [['position' => 1, 'parsed_name' => 'Пульт', 'parsed_brand' => null, 'parsed_article' => null, 'parsed_qty' => '1', 'parsed_unit' => 'шт.']],
            [['name' => 'Пульт управления', 'brand' => null, 'article' => null, 'qty' => 1.0, 'unit' => 'шт.']],
            'нет пульта',
            ['reply_type' => 'clarification_response', 'answering' => ['at' => '2026-11-30 16:27', 'text' => 'Прошу фото пульта и шкива.'],
                'open_questions' => [], 'recent_letters' => [], 'states' => [1 => 'подобрана в каталоге, КП нет']],
        );

        $this->assertStringContainsString('"state": "подобрана в каталоге, КП нет"', $msg);
        $this->assertStringContainsString('"answering"', $msg);
        $this->assertStringContainsString('Прошу фото пульта и шкива.', $msg);
        $this->assertStringNotContainsString('open_questions', $msg);
        $this->assertStringNotContainsString('"states"', $msg);
    }

    public function test_same_kind_without_article_is_recognised_by_the_first_word(): void
    {
        $this->assertTrue(RequestItemPersister::sameKindExists('Пульт управления лифтом', $this->existing()));
        $this->assertTrue(RequestItemPersister::sameKindExists('шкивы КВШ', $this->existing()));
        $this->assertFalse(RequestItemPersister::sameKindExists('Ролик двери', $this->existing()));
        $this->assertFalse(RequestItemPersister::sameKindExists('Шуп', $this->existing()));
    }

    public function test_our_request_for_a_photo_is_recognised(): void
    {
        $this->assertTrue(RequestItemPersister::asksForPhoto('прошу его фото'));
        $this->assertTrue(RequestItemPersister::asksForPhoto('Пришлите, пожалуйста, фотографию шильдика.'));
        $this->assertTrue(RequestItemPersister::asksForPhoto('Сфотографируйте плату с двух сторон'));
        $this->assertTrue(RequestItemPersister::asksForPhoto('Нужен снимок маркировки'));
        $this->assertFalse(RequestItemPersister::asksForPhoto('Фотоэлемент в наличии, КП во вложении'));
        $this->assertFalse(RequestItemPersister::asksForPhoto('Уточните количество'));
    }

    public function test_photo_ids_of_a_parsed_item(): void
    {
        $this->assertSame([118997], RequestItemPersister::photoIdsOf(['email_attachment_id' => 118997, 'email_attachment_ids' => [118997]]));
        $this->assertSame([5, 7], RequestItemPersister::photoIdsOf(['email_attachment_id' => null, 'email_attachment_ids' => [5, 7]]));
        $this->assertSame([], RequestItemPersister::photoIdsOf(['name' => 'Пост вызова']));
    }

    public function test_our_logo_and_promo_from_a_quoted_signature_are_not_client_photos(): void
    {
        $this->assertTrue(RequestItemParsingService::isOwnEmbeddedImage((object) ['content_id' => '<mylift-logo>', 'filename' => 'mylift-logo']));
        $this->assertTrue(RequestItemParsingService::isOwnEmbeddedImage((object) ['content_id' => null, 'filename' => 'mylift-promo.jpg']));
        $this->assertFalse(RequestItemParsingService::isOwnEmbeddedImage((object) ['content_id' => 'ii_m3abc', 'filename' => 'IMG_2031.jpg']));
    }
}
