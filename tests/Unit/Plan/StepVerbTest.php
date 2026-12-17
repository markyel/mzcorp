<?php

namespace Tests\Unit\Plan;

use App\Enums\StepLayer;
use App\Enums\StepVerb;
use App\Enums\StepWrongReason;
use App\Services\Plan\PlanBoard;
use App\Services\Plan\PlanMarkService;
use Tests\TestCase;

/** «Шаг неверный» с закрытым выбором (17.12.2026): верный шаг, причина, слой ошибки. */
class StepVerbTest extends TestCase
{
    /** В таблице шагов таких нет: отгрузка и сверка оплаты — после границы заявки, «ничего» — не шаг. */
    private const NOT_IN_TABLE = ['Подготовить отгрузку', 'Сверить оплату', 'Ничего не делать'];

    public function test_every_step_of_the_live_picture_maps_to_the_table(): void
    {
        $source = file_get_contents(app_path('Services/Request/Picture/RequestNextStepRules.php'));
        preg_match_all("/\\\$step\('([^']+)'|return '([^']+)';/u", $source, $m);
        $verbs = array_unique(array_filter(array_merge($m[1], $m[2], array_keys((new \ReflectionClassConstant(PlanBoard::class, 'ACTIONS'))->getValue()))));
        $this->assertGreaterThan(15, count($verbs));

        foreach ($verbs as $verb) {
            in_array($verb, self::NOT_IN_TABLE, true)
                ? $this->assertNull(StepVerb::fromLive($verb), $verb)
                : $this->assertNotNull(StepVerb::fromLive($verb), $verb);
        }
        $this->assertSame(StepVerb::CheckItems, StepVerb::fromLive('Решить: дубли позиций'));
        $this->assertNull(StepVerb::fromLive(null));
    }

    public function test_the_form_offers_every_step_but_not_visible_once(): void
    {
        $offered = array_merge(...array_values(StepVerb::groups()));

        $this->assertCount(count(StepVerb::cases()) - 1, array_unique(array_map(fn ($v) => $v->value, $offered)));
        $this->assertNotContains(StepVerb::NotVisible, $offered);
    }

    public function test_words_are_needed_only_when_the_choice_is_not_complete(): void
    {
        $this->assertTrue(PlanMarkService::enough(StepWrongReason::AlreadyAnswered, StepVerb::WaitClient, ''));
        $this->assertTrue(PlanMarkService::enough(null, null, 'клиент передал КП собственнику'));
        $this->assertFalse(PlanMarkService::enough(StepWrongReason::AlreadyAnswered, null, ''));
        $this->assertFalse(PlanMarkService::enough(StepWrongReason::Other, StepVerb::WaitClient, 'нет'));
    }

    public function test_the_note_for_the_head_of_sales_and_the_layer(): void
    {
        $this->assertSame('верно — «Ждать клиента»; вопрос уже отвечен; ответил 12.12',
            PlanMarkService::wrongText(StepWrongReason::AlreadyAnswered, StepVerb::WaitClient, ' ответил 12.12 '));
        $this->assertSame('не так', PlanMarkService::wrongText(StepWrongReason::Other, null, 'не так'));
        $this->assertSame(StepLayer::Reading, StepWrongReason::ClientAskedOther->layer());
        $this->assertNull(StepWrongReason::Other->layer());
    }
}
