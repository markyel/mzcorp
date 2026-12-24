<?php

namespace Tests\Unit\Requests;

use App\Http\Controllers\RequestSimilarCardsController;
use App\Livewire\Requests\Items\ClarificationPanel;
use App\Livewire\Requests\Items\PositionPanel;
use App\Livewire\Requests\SupplierDispatchPanel;
use App\Models\CatalogItem;
use App\Models\RequestItem;
use App\Models\User;
use App\Services\Catalog\CardChoiceService;
use App\Services\Catalog\CatalogEmbeddingService;
use App\Services\Catalog\CatalogHintService;
use App\Services\Catalog\RequestItemEditor;
use App\Services\Request\ClarificationQuestionText;
use App\Services\Request\PositionRowState;
use App\Services\Supplier\RequestItemEnglishName;
use App\Services\Supplier\SupplierDispatchService;
use App\Services\Supplier\SupplierItemTranslator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Вкладка «Позиции» (24.12.2026): раскрытая позиция правится на месте; у позиции без карточки новое русское название
 * сразу готовит английское — для запроса поставщику, — и его можно поправить. База — SQLite в памяти.
 */
class PositionPanelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.pos_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'pos_test',
            'cache.default' => 'array', 'queue.default' => 'null', 'session.driver' => 'array']);
        $cols = [
            'users' => ['name', 'email', 'password', 'archived_at'],
            'roles' => ['name', 'guard_name'], 'permissions' => ['name', 'guard_name'],
            'requests' => ['status', 'internal_code', 'client_name', 'client_email', 'subject', 'assigned_user_id', 'closed_at', 'merged_into_id', 'last_activity_at', 'complexity_score', 'complexity_level'],
            'request_items' => (new RequestItem)->getFillable(),
            'catalog_items' => ['sku', 'name', 'brand', 'brand_article', 'articles', 'brands', 'name_en', 'brand_article_normalized', 'articles_search', 'brands_search', 'photo_url', 'unit_name', 'part_type',
                'form_factor', 'size_a', 'size_b', 'size_c', 'size_d', 'size_e', 'size_f', 'price', 'stock_available', 'stock_in_transit', 'lead_time_days', 'is_price_actual', 'is_active', 'description', 'comment', 'last_imported_at'],
            'manufacturer_brands' => ['name'], 'identification_categories' => ['name', 'slug'], 'app_settings' => ['key', 'value', 'type'],
            'request_item_photos' => ['request_item_id', 'email_attachment_id', 'is_main', 'sort_order', 'source'], 'email_attachments' => ['email_message_id', 'filename', 'mime_type'],
            'request_delegations' => ['request_id', 'user_id', 'from_user_id', 'to_user_id', 'delegate_user_id', 'acting_user_id', 'starts_at', 'ends_at', 'revoked_at', 'returned_at', 'ended_at', 'is_active'],
        ];
        foreach ($cols as $table => $list) {
            Schema::create($table, function (Blueprint $t) use ($list) {
                $t->id();
                foreach (array_unique($list) as $c) {
                    str_ends_with($c, '_id') || in_array($c, ['position', 'is_active', 'name_en_manual'], true) ? $t->integer($c)->nullable() : $t->text($c)->nullable();
                }
                $t->timestamps();
            });
        }
        foreach (['model_has_roles' => 'role_id', 'model_has_permissions' => 'permission_id'] as $table => $key) {
            Schema::create($table, function (Blueprint $t) use ($key) {
                $t->integer($key);
                $t->string('model_type');
                $t->integer('model_id');
            });
        }
        DB::table('users')->insert([['id' => 1, 'name' => 'Менеджер'], ['id' => 2, 'name' => 'Чужой']]);
        DB::table('requests')->insert(['id' => 5, 'internal_code' => 'MZ2026-00005', 'status' => 'assigned', 'assigned_user_id' => 1]);
        DB::table('catalog_items')->insert(['id' => 7, 'sku' => 'M10007', 'name' => 'Кнопка вызова', 'name_en' => 'Call button', 'is_active' => 1]);
        DB::table('request_items')->insert(['id' => 10, 'request_id' => 5, 'position' => 1, 'parsed_name' => 'Кнопка', 'parsed_qty' => 1, 'parsed_unit' => 'шт', 'is_active' => 1]);
        $near = $this->mock(CatalogEmbeddingService::class);
        $near->shouldReceive('buildQueryText')->andReturn('x');
        $near->shouldReceive('nearestByMeaning')->andReturn([]);
        $this->translate(fn (array $names) => array_map(fn ($n) => 'Translated '.mb_strlen($n), $names));
        $this->actingAs(User::query()->find(1));
    }

    private function translate(callable $how): void
    {
        $this->mock(SupplierItemTranslator::class)->shouldReceive('translate')->andReturnUsing($how);
    }

    private function item(): RequestItem
    {
        return RequestItem::query()->findOrFail(10);
    }

    private function panel()
    {
        return Livewire::test(PositionPanel::class, ['requestId' => 5, 'itemId' => 10]);
    }

    public function test_a_new_russian_name_prepares_the_english_one_and_it_can_be_corrected(): void
    {
        $p = $this->panel()->assertSee('Название на английском')->assertDontSeeHtml('x-init="$wire.translateName()"')
            ->set('name', 'Кнопка вызова 24В')->call('saveField', 'name')->assertDispatched('item-edited')->assertSet('translating', true)
            ->assertSeeHtml('x-init="$wire.translateName()"')
            ->call('translateName')->assertSet('nameEn', 'Translated 17')->assertSee('Перевод автоматический');
        $this->assertSame('Translated 17', $this->item()->englishName());

        $p->set('nameEn', 'Call button 24V')->call('saveEnglish')->assertSee('Вписано вручную');
        $this->assertSame('Call button 24V', app(SupplierDispatchService::class)->itemName($this->item(), [], 'en'));
        $p->set('nameEn', 'кнопка')->call('saveEnglish')->assertHasErrors('nameEn');
        $this->assertSame('Call button 24V', $this->item()->englishName());

        // Название снова сменили: вписанное относилось к прежнему.
        $p->set('name', 'Кнопка приказа')->call('saveField', 'name')->assertSet('translating', true);
        $this->assertNull($this->item()->englishName());
        $p->call('translateName')->assertSet('nameEn', 'Translated 14');
    }

    public function test_retranslating_replaces_the_typed_name_only_when_it_worked(): void
    {
        app(RequestItemEditor::class)->setEnglishName($this->item(), 'Push button', User::query()->find(1));
        app(RequestItemEnglishName::class)->remember([10 => ['source' => 'Кнопка', 'en' => 'Button']]);
        $this->assertSame('Push button', $this->item()->englishName(), 'фоновый перевод вписанное не трогает');

        $this->translate(fn () => []);
        $this->panel()->call('translateName', true)->assertHasErrors('nameEn')->assertSet('nameEn', 'Push button');
        $this->translate(fn () => [10 => 'Button']);
        $this->panel()->call('translateName', true)->assertSet('nameEn', 'Button');
    }

    public function test_a_late_translation_does_not_stick_to_another_name(): void
    {
        app(RequestItemEnglishName::class)->remember([10 => ['source' => 'Старое название', 'en' => 'Old name']]);
        $this->assertNull($this->item()->englishName());
        DB::table('request_items')->where('id', 10)->update(['catalog_item_id' => 7]);
        app(RequestItemEnglishName::class)->remember([10 => ['source' => 'Кнопка', 'en' => 'Button']]);
        $this->assertNull($this->item()->name_en, 'у позиции с карточкой название берётся из каталога');
    }

    public function test_a_linked_position_shows_the_card_name_instead(): void
    {
        DB::table('request_items')->where('id', 10)->update(['catalog_item_id' => 7]);
        $this->panel()->assertSee('Call button')->assertDontSee('Название на английском')
            ->set('name', 'Кнопка приказа')->call('saveField', 'name')->assertSet('translating', false);
    }

    public function test_bad_values_are_not_saved_and_others_cannot_edit(): void
    {
        $this->panel()->set('qty', 'abc')->call('saveField', 'qty')->assertHasErrors('qty')
            ->set('qty', '2,5')->call('saveField', 'qty')->assertHasNoErrors('qty')
            ->set('name', ' ')->call('saveField', 'name')->assertHasErrors('name');
        $this->assertSame(2.5, (float) $this->item()->parsed_qty);
        $this->assertSame('Кнопка', $this->item()->parsed_name);

        $this->actingAs(User::query()->find(2));
        $this->panel()->assertForbidden();
    }

    public function test_an_english_name_changed_after_the_draft_wins_over_the_draft(): void
    {
        $draft = ['baseNamesEn' => [10 => 'Button', 11 => 'Chain'], 'editedNamesEn' => [10 => 'Button', 11 => 'Step chain']];
        $this->assertSame([10], SupplierDispatchPanel::englishChangedSinceDraft($draft, [10 => 'Push button', 11 => 'Chain']));
        $this->assertSame([], SupplierDispatchPanel::englishChangedSinceDraft(['editedNamesEn' => [10 => 'X']], [10 => 'Push button']));
    }

    public function test_the_row_says_what_is_going_on(): void
    {
        $of = fn (...$a) => app(PositionRowState::class)->of($this->item()->setRelation('clarificationQuestions', collect()), ...$a);
        $this->assertSame(['no'], $of()['flags']);
        $this->assertSame('Карточка не подобрана', $of()['title']);
        $this->assertSame('Ждём предложение поставщика', $of(true)['title']);
        $this->assertSame([true, false], [$of()['similar'], $of(true)['similar']], 'похожие — только там, где карточку ещё ищут');
        $this->assertSame(['no', 'supplier', 'open'], $of(true, null, 'open')['flags']);
        $this->assertSame(['no' => 2, 'supplier' => 1], PositionRowState::counts(collect([$of(), $of(true)])));

        $stopped = $this->item()->setRelation('clarificationQuestions', collect());
        $stopped->quality_assessment_payload = ['catalog_missing' => ['items' => [['name' => 'Цвет подсветки'], ['name' => 'QR-код'], ['name' => 'Размер'], ['name' => 'Марка']]]];
        $state = app(PositionRowState::class)->of($stopped);
        $this->assertSame('Не хватает: цвет подсветки, QR-код, размер и ещё 1', $state['why']);
        $this->assertContains('ask', $state['flags']);
    }

    /** MZ2026-07008: строка говорила «Карточка не подобрана», а форма запроса поставщикам показывала три похожие. */
    public function test_rows_get_similar_cards_with_the_same_numbers_first(): void
    {
        config(['cache.default' => 'array']);
        DB::table('request_items')->where('id', 10)->update(['parsed_name' => 'Цепочка RC 0,1 мкФ 100 Ом']);
        DB::table('request_items')->insert(['id' => 11, 'request_id' => 5, 'position' => 2, 'parsed_name' => 'Кнопка', 'catalog_item_id' => 7, 'is_active' => 1]);
        foreach ([21 => ['M05031', 'RC-цепочка 0,33мкФ 100 Ом'], 22 => ['M03175', 'RC - цепочка 0,1 мкф 100 ом'], 23 => ['M03127', 'Заглушка 0,33 мкФ/75 Ом']] as $id => [$sku, $name]) {
            DB::table('catalog_items')->insert(['id' => $id, 'sku' => $sku, 'name' => $name, 'is_active' => 1]);
        }
        $near = $this->mock(CatalogEmbeddingService::class);
        $near->shouldReceive('buildQueryText')->andReturn('x');
        $near->shouldReceive('nearestByMeaning')->once()->andReturn([10 => array_map(fn ($id) => ['catalog_id' => $id, 'similarity' => .8], [21, 22, 23])]);

        $ask = fn () => app(RequestSimilarCardsController::class)(\App\Models\Request::query()->find(5), app(CatalogHintService::class));
        $rows = $ask()->getData(true);
        $this->assertSame([10], array_keys($rows));
        $this->assertSame(['M03175', 'M05031', 'M03127'], array_column($rows[10], 'sku'));

        $this->actingAs(User::query()->find(2));
        $this->expectException(HttpException::class);
        $ask();
    }

    /** @param  list<string>  $names  карточки 21, 22, … */
    private function cards(array $names): void
    {
        foreach (array_values($names) as $i => $name) {
            DB::table('catalog_items')->insert(['id' => 21 + $i, 'sku' => 'M000'.(21 + $i), 'name' => $name, 'is_active' => 1]);
        }
    }

    public function test_cards_the_match_stopped_at_are_shown_with_what_to_ask(): void
    {
        DB::table('request_items')->where('id', 10)->update(['parsed_name' => 'Кнопка вызова Otis']);
        $this->cards(['Кнопка вызова Otis 24В белая', 'Кнопка вызова Otis 110В красная', 'Плата Otis 48В']);
        $cards = CatalogItem::query()->whereIn('id', [21, 22, 23])->get()->all();

        $choice = CardChoiceService::payload($this->item(), [], [...$cards, $cards[0]], ['brand']);
        $this->assertSame(['close', [21, 22, 23]], [$choice['kind'], $choice['cards']]);
        DB::table('request_items')->where('id', 10)->update(['quality_assessment_payload' => json_encode(['catalog_choice' => $choice])]);
        $state = app(PositionRowState::class)->of($this->item()->setRelation('clarificationQuestions', collect()));
        $this->assertSame(['Карточка не подобрана', 'Может подойти, но бренд другой'], [$state['title'], $state['near']], 'назвал второй взгляд — решает менеджер');
        $this->assertSame([21, 22, 23], array_map(fn ($c) => $c->id, app(CatalogHintService::class)->near(collect([$this->item()]))[10]));

        $this->assertSame([
            ['name' => 'Напряжение', 'question' => 'Какое напряжение?', 'options' => ['24 В', '110 В']],
            ['name' => 'Цвет', 'question' => 'Какой цвет?', 'options' => ['белый', 'красный']],
        ], CardChoiceService::differences($this->item(), collect($cards)), 'плата — другая деталь, её напряжение не вариант');
        $ask = collect($this->panel()->instance()->questions()['ask'])->keyBy('label');
        $this->assertStringContainsString('(в каталоге есть: 24 В, 110 В)', $ask['Напряжение']['question']);
        $this->assertFalse($ask->has('Цвет подсветки'), 'о цвете уже спрашиваем с вариантами из каталога');

        // Клиент назвал напряжение — о нём не спрашиваем; название поправили — прежний выбор не показываем.
        DB::table('request_items')->where('id', 10)->update(['parsed_name' => 'Кнопка вызова Otis 24В']);
        $this->assertSame(['Цвет'], array_column(CardChoiceService::differences($this->item(), collect($cards)), 'name'));
        $this->assertSame([], CardChoiceService::cardIds($this->item()));
        $this->assertSame('Похожие в каталоге', app(PositionRowState::class)->of($this->item()->setRelation('clarificationQuestions', collect()))['near']);
        $this->assertNull(CardChoiceService::payload($this->item(), [], []));
    }

    public function test_a_doubtful_card_waits_for_confirmation(): void
    {
        DB::table('request_items')->where('id', 10)->update(['parsed_name' => 'Преобразователь 7,5кВт']);
        $this->cards(['Преобразователь 7,5кВт', 'Преобразователь 7,5кВт с фильтром']);
        $cards = CatalogItem::query()->whereIn('id', [21, 22])->get();
        $put = fn (string $by) => DB::table('request_items')->where('id', 10)->update(['quality_assessment_payload' => json_encode([
            'catalog_choice' => CardChoiceService::likelyPayload($this->item(), $cards[1], [$cards[0]], $by)])]);
        $state = fn (?array $hint = null) => app(PositionRowState::class)->of($this->item()->setRelation('clarificationQuestions', collect()), false, $hint);

        $put(CardChoiceService::BY_NAME);
        $s = $state();
        $this->assertSame(['Вероятно, M00022 — подтвердите', 'Преобразователь 7,5кВт с фильтром', 'M00022', 'Похожа и', true], [$s['title'], $s['why'], $s['link'], $s['near'], $s['similar']]);
        $this->assertSame(['no', 'confirm'], $s['flags']);
        $this->assertSame([22, 21], array_map(fn ($c) => $c->id, app(CatalogHintService::class)->near(collect([$this->item()]))[10]), 'вероятная — первой');

        // Артикул общий: сама подсказка «артикул есть в каталоге» вероятную не перебивает, названный M-артикул — перебивает.
        $put(CardChoiceService::BY_ARTICLE);
        $this->assertSame(['M00022', 'С этим же артикулом'], [($s = $state(['card' => $cards[0], 'by' => 'article', 'code' => 'HD5L']))['link'], $s['near']]);
        $this->assertSame('M00021', $state(['card' => $cards[0], 'by' => 'sku', 'code' => 'M00021'])['link']);

        $panel = $this->panel()->assertSee('Вероятно, M00022, но этот артикул есть и у других карточек');
        $this->assertSame([22, 21], array_map(fn ($c) => $c->id, $panel->instance()->candidates()));
        $panel->call('link', 22);
        $this->assertSame(22, (int) $this->item()->catalog_item_id);
        $this->assertNull(CardChoiceService::likely($this->item()));
        $this->assertSame(22, \App\Services\Catalog\CatalogResolutionService::confirmedCard($this->item()));
    }

    public function test_variants_of_one_part_are_named_as_a_choice(): void
    {
        DB::table('request_items')->where('id', 10)->update(['parsed_name' => 'Отводка дверей']);
        $this->cards(['Отводка дверей правая', 'Отводка дверей левая']);
        $choice = CardChoiceService::payload($this->item(), CatalogItem::query()->whereIn('id', [21, 22])->get()->all(), []);
        DB::table('request_items')->where('id', 10)->update(['quality_assessment_payload' => json_encode(['catalog_choice' => $choice,
            'catalog_missing' => ['items' => [['name' => 'сторона', 'question' => 'Левое или правое исполнение?', 'options' => ['правая', 'левая']]]]])]);

        $state = app(PositionRowState::class)->of($this->item()->setRelation('clarificationQuestions', collect()));
        $this->assertSame(['Подходит несколько карточек', 'Отличаются: сторона — правая, левая', true, 'Например'], [$state['title'], $state['why'], $state['similar'], $state['near']]);
        $this->mock(CatalogEmbeddingService::class)->shouldNotReceive('nearestByMeaning');
        $this->assertCount(2, app(CatalogHintService::class)->near(collect([$this->item()]))[10], 'подходит каждая — похожие не нужны');
    }

    public function test_other_cards_with_the_same_article_are_offered_for_a_linked_position(): void
    {
        $this->cards(['Кнопка вызова белая', 'Кнопка вызова красная']);
        $match = fn (array $m) => DB::table('request_items')->where('id', 10)->update(['catalog_item_id' => 7, 'quality_assessment_payload' => json_encode(['catalog_match' => $m])]);
        $match(['catalog_item_id' => 7, 'same_article_ids' => [21, 22]]);

        $state = app(PositionRowState::class)->of($this->item()->setRelation('clarificationQuestions', collect()));
        $this->assertSame(2, $state['sameArticle']);
        $this->panel()->assertSee('С этим же артикулом в каталоге ещё 2')->assertSee('M00021')->call('link', 22);
        $this->assertSame(22, (int) $this->item()->catalog_item_id);

        // Карточку сменили вручную — подсказки прежнего подбора к ней не относятся.
        $match(['catalog_item_id' => 21, 'same_article_ids' => [21, 22]]);
        $state = app(PositionRowState::class)->of($this->item()->setRelation('clarificationQuestions', collect()));
        $this->assertSame(0, $state['sameArticle']);
    }

    /** M03175: изготовитель «Олимп» первым, OTIS дальше — модель видела только первого и отклоняла карточку. */
    public function test_the_match_check_sees_every_brand_of_a_card(): void
    {
        $card = (new \App\Models\CatalogItem)->forceFill(['brand' => 'Олимп', 'brands' => ['Олимп', ' олимп', null, 'OTIS']]);
        $this->assertSame(['Олимп', 'OTIS'], CatalogEmbeddingService::brandNames($card));
        $this->assertSame([], CatalogEmbeddingService::brandNames(new \App\Models\CatalogItem));
    }

    public function test_the_question_typed_at_the_position_goes_to_the_letter(): void
    {
        Livewire::test(ClarificationPanel::class, ['requestId' => 5])
            ->call('setItemQuestion', 10, ' Какой цвет? ')->assertSet('perItem', [10 => 'Какой цвет?'])->assertDispatched('clarification-drafts')
            ->call('setItemQuestion', 10, '')->assertSet('perItem', []);
    }

    public function test_a_pressed_question_can_be_taken_back(): void
    {
        $ask = collect($this->panel()->instance()->questions()['ask'])->keyBy('label');
        [$plate, $count] = [$ask['Фото шильдика'], $ask['Количество']];
        $press = fn ($c, $a, $key) => $c->call('addSlotQuestion', 10, $key, $a['label'], $a['question']);
        $c = Livewire::test(ClarificationPanel::class, ['requestId' => 5]);
        $press($c, $plate, 'kb:plate');
        $c->assertSet('perItem', [10 => $plate['question']], 'в черновике ровно текст кнопки');
        $press($c, $count, 'quick:3');
        $c->call('setItemQuestion', 10, $plate['question']." И дату выпуска.\n".$count['question'])
            ->call('removeSlotQuestion', 10, 'kb:plate', $plate['question'])
            ->assertSet('perItem', [10 => "И дату выпуска.\n".$count['question']])->assertSet('perItemSlotKey', [])
            ->call('removeSlotQuestion', 10, 'kb:plate', $plate['question'])
            ->assertSet('perItem', [10 => "И дату выпуска.\n".$count['question']])
            ->call('setItemQuestion', 10, $count['question'])->call('removeSlotQuestion', 10, 'quick:3', $count['question'])->assertSet('perItem', []);
    }

    public function test_pressing_the_same_question_again_never_doubles_it(): void
    {
        Livewire::test(ClarificationPanel::class, ['requestId' => 5])
            ->call('addSlotQuestion', 10, 'kb:color', 'Цвет', 'Какой цвет?')->call('addSlotQuestion', 10, 'kb:color', 'Цвет', 'Какой цвет?')
            ->assertSet('perItem', [10 => 'Какой цвет?'])
            ->call('setItemQuestion', 10, 'И фото.', 'kb:color')->assertSet('perItem', [10 => 'И фото.'])->assertSet('perItemSlotKey', []);
        $this->assertSame('И фото.', ClarificationQuestionText::without("Какой цвет?\nКакой цвет?\nИ фото.", 'Какой цвет?'), 'накопившиеся повторы уходят разом');
    }

    public function test_the_question_text_never_shows_a_placeholder(): void
    {
        $this->assertSame('Поз. 1 «Кнопка»: какой цвет?', ClarificationQuestionText::resolve($this->item(), 'Поз. {position_number} «{item_name}»:  {unknown} какой цвет?'));
        $this->assertSame('Уточните, пожалуйста: цвет.', ClarificationQuestionText::resolve($this->item(), '', 'Цвет'));
    }
}
