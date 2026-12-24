<?php

namespace Tests\Unit\Catalog;

use App\Models\CatalogItem;
use App\Models\RequestItem;
use App\Prompts\Catalog\RerankCatalogMatchPrompt;
use App\Services\AI\OpenAIChatService;
use App\Services\AI\OpenAIEmbeddingService;
use App\Services\Catalog\CatalogClientPhraseService;
use App\Services\Catalog\CatalogEmbeddingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Второй взгляд (24.12.2026): среди карточек с тем же брендом и артикулом ничего не подошло — модель смотрит те, у
 * которых бренд или артикул не сошёлся, и знает, чем именно. Её ответ — подсказка менеджеру, не привязка.
 */
class SecondLookTest extends TestCase
{
    /** @var list<list<array{role: string, content: string}>> */
    private array $asked = [];

    private function look(array $doubtful, ?int $answer, array $safe = []): CatalogEmbeddingService
    {
        config(['database.connections.look_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'look_test']);
        Schema::dropIfExists('app_settings');
        Schema::create('app_settings', function (Blueprint $t) {
            $t->id();
            $t->string('key');
            $t->text('value')->nullable();
            $t->string('type')->nullable();
            $t->timestamps();
        });
        $chat = $this->mock(OpenAIChatService::class);
        $chat->shouldReceive('chat')->andReturnUsing(function (array $messages) use ($answer) {
            $this->asked[] = $messages;

            return ['content' => json_encode(['best_index' => $answer, 'reason' => 'x'])];
        });
        $this->mock(CatalogClientPhraseService::class)->shouldReceive('examples')->andReturn([]);
        $svc = new CatalogEmbeddingService($this->mock(OpenAIEmbeddingService::class), $chat);
        (new \ReflectionProperty($svc, 'lastDoubtful'))->setValue($svc, $doubtful);
        (new \ReflectionProperty($svc, 'lastSafe'))->setValue($svc, $safe);
        (new \ReflectionMethod($svc, 'lookAgain'))->invoke($svc, (new RequestItem)->forceFill(['id' => 1, 'parsed_name' => 'Контактор AF38', 'parsed_article' => 'AF38-30', 'parsed_brand' => 'OTIS']));

        return $svc;
    }

    /** @return array<string, mixed> */
    private static function candidate(int $id, array $warnings): array
    {
        return ['catalog' => (new CatalogItem)->forceFill(['id' => $id, 'sku' => 'M0000'.$id, 'name' => 'Контактор AF38 100-250В', 'brand' => 'ABB']), 'similarity' => .8, 'method' => 'vector', 'warnings' => $warnings];
    }

    public function test_the_model_is_told_what_does_not_match_and_its_card_goes_first(): void
    {
        $svc = $this->look([self::candidate(1, ['brand']), self::candidate(2, ['brand', 'article'])], 1, [self::candidate(3, []), self::candidate(4, []), self::candidate(5, [])]);
        $this->assertSame(['brand', 'article'], $svc->lastPick['warnings']);
        $this->assertSame([2, 3, 4], array_map(fn ($c) => $c->id, $svc->lastClosest()));

        [$system, $user] = $this->asked[0];
        $this->assertStringContainsString('ЭТИ КАНДИДАТЫ — С ОТЛИЧИЕМ', $system['content']);
        $this->assertStringContainsString('ВНИМАНИЕ:        бренд не тот, что назвал клиент; артикул не совпадает', $user['content']);
    }

    public function test_a_refusal_suggests_nothing_and_nothing_doubtful_asks_nothing(): void
    {
        $svc = $this->look([self::candidate(1, ['brand']), self::candidate(2, ['brand'])], null, [self::candidate(3, [])]);
        $this->assertNull($svc->lastPick);
        $this->assertSame([3, 1], array_map(fn ($c) => $c->id, $svc->lastClosest()));
        $this->assertCount(1, $this->asked);
        $this->assertNull($this->look([], 0)->lastPick);
        $this->assertCount(1, $this->asked);

        config(['services.catalog_name_match.second_look_enabled' => false]);
        $this->assertNull($this->look([self::candidate(1, ['brand'])], 0)->lastPick);
        $this->assertCount(1, $this->asked);
    }

    public function test_the_usual_choice_is_asked_as_before(): void
    {
        $this->assertStringNotContainsString('С ОТЛИЧИЕМ', RerankCatalogMatchPrompt::systemMessage());
        $this->assertStringNotContainsString('ВНИМАНИЕ', RerankCatalogMatchPrompt::userMessage('ABB', 'Контактор', null, [['brand' => 'ABB', 'name' => 'Контактор', 'brand_article' => null, 'sku' => 'M00001', 'similarity' => .8, 'method' => 'vector']]));
    }
}
