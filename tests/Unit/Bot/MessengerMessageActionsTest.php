<?php

namespace Tests\Unit\Bot;

use App\Enums\RequestStatus;
use App\Enums\Role;
use App\Jobs\Bot\AddMessengerItemsJob;
use App\Livewire\Requests\SplitDialog;
use App\Models\EmailMessage;
use App\Models\MessengerMessage;
use App\Models\Request;
use App\Models\RequestAssignment;
use App\Models\RequestItem;
use App\Models\RequestStateChange;
use App\Models\User;
use App\Services\Bot\BotIntakeStore;
use App\Services\Bot\BotRequestService;
use App\Services\Bot\MessengerItemService;
use App\Services\Request\AssignmentService;
use App\Services\Request\AttentionService;
use App\Services\Request\InternalCodeGenerator;
use App\Services\Request\ManualQuoteMark;
use App\Services\Request\ReassignService;
use App\Services\Request\RequestActivityService;
use App\Services\Request\RequestSplitService;
use App\Services\RequestItemParsingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/**
 * Реплика клиента из мессенджера: в позиции заявки, в новую заявку (MZ2026-06574) — и снятие ошибочного
 * «КП отправлено» (MZ2026-06726). 24.12.2026. База — SQLite в памяти.
 */
class MessengerMessageActionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.mm_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'mm_test',
            'cache.default' => 'array', 'queue.default' => 'null', 'session.driver' => 'array']);
        $cols = [
            'users' => ['name', 'email', 'password', 'archived_at'],
            'roles' => ['name', 'guard_name'], 'permissions' => ['name', 'guard_name'], 'app_settings' => ['key', 'value', 'type'],
            'organizations' => ['name', 'inn'],
            'requests' => array_diff((new Request)->getFillable(), ['id']),
            'request_items' => (new RequestItem)->getFillable(),
            'catalog_items' => ['sku', 'name', 'is_active'],
            'messenger_chats' => ['channel', 'external_user_id', 'chat_id', 'email', 'contact_name', 'state', 'organization_id'],
            'messenger_messages' => (new MessengerMessage)->getFillable(),
            'email_messages' => (new EmailMessage)->getFillable(), 'email_attachments' => ['email_message_id', 'filename', 'mime_type'],
            'quotations' => ['request_id', 'sent_email_message_id', 'sent_at'], 'clarification_batches' => ['request_id', 'sent_message_id'],
            'outbound_quotes' => ['request_id'], 'invoices' => ['request_id'],
            'request_state_changes' => ['request_id', 'from_status', 'to_status', 'by_user_id', 'event', 'comment', 'payload'],
            'request_delegations' => ['request_id', 'acting_user_id', 'started_at', 'ends_at', 'ended_at', 'returned_at', 'is_active'],
        ];
        foreach ($cols as $table => $list) {
            Schema::create($table, function (Blueprint $t) use ($list) {
                $t->id();
                foreach (array_unique([...$list, ...(in_array('messenger_chat_id', $list, true) ? ['source', 'last_activity_at'] : [])]) as $c) {
                    str_ends_with($c, '_id') && ! in_array($c, ['external_user_id', 'chat_id', 'message_id'], true) || in_array($c, ['position', 'is_active'], true) ? $t->integer($c)->nullable() : $t->text($c)->nullable();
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
        DB::table('users')->insert(['id' => 1, 'name' => 'Менеджер']);
        foreach (Role::cases() as $i => $role) {
            DB::table('roles')->insert(['id' => $role === Role::Manager ? 1 : 100 + $i, 'name' => $role->value, 'guard_name' => 'web']);
        }
        DB::table('model_has_roles')->insert(['role_id' => 1, 'model_type' => User::class, 'model_id' => 1]);
        DB::table('messenger_chats')->insert(['id' => 3, 'channel' => 'max', 'external_user_id' => '77', 'chat_id' => '77', 'email' => 'client@example.test']);
        DB::table('requests')->insert(['id' => 5, 'internal_code' => 'MZ2026-00005', 'status' => 'invoiced', 'peak_status' => 'invoiced', 'assigned_user_id' => 1,
            'client_email' => 'client@example.test', 'client_company' => 'ООО «Лифт»', 'client_phone' => '+70000000000', 'subject' => 'Фотозавеса', 'messenger_chat_id' => 3, 'email_message_id' => 100]);
        DB::table('email_messages')->insert(['id' => 100, 'related_request_id' => 5, 'subject' => 'Фотозавеса', 'direction' => 'inbound', 'from_email' => 'client@example.test']);
        DB::table('request_items')->insert(['id' => 10, 'request_id' => 5, 'position' => 1, 'parsed_name' => 'Фотозавеса', 'is_active' => 1]);
        foreach (range(1, 6) as $i) {
            DB::table('catalog_items')->insert(['sku' => 'M1000'.$i, 'name' => 'Двигатель привода дверей '.$i, 'is_active' => 1]);
            DB::table('catalog_items')->insert(['sku' => 'M2000'.$i, 'name' => 'Фотозавеса '.$i, 'is_active' => 1]);
        }
        $this->message(20, 'Двигатель с энкодером PM10 для привода VF5 (шкив HTD) Fermator');

        $this->mock(AttentionService::class)->shouldReceive('recompute');
        $this->mock(RequestActivityService::class)->shouldReceive('touch');
        $this->mock(InternalCodeGenerator::class)->shouldReceive('next')->andReturn('MZ2026-00006');
        $this->mock(AssignmentService::class);
        $this->mock(ReassignService::class)->shouldReceive('reassign')->andReturnUsing(function ($request, $newAssignee) {
            $request->forceFill(['assigned_user_id' => $newAssignee->id])->save();

            return new RequestAssignment;
        });
        $this->actingAs(User::query()->find(1));
    }

    private function message(int $id, string $text, string $kind = 'client', ?array $meta = null): MessengerMessage
    {
        DB::table('messenger_messages')->insert(['id' => $id, 'messenger_chat_id' => 3, 'request_id' => 5, 'direction' => $kind === 'manager' ? 'out' : 'in', 'kind' => $kind,
            'text' => $text, 'meta' => $meta !== null ? json_encode($meta) : null, 'created_at' => now()]);

        return MessengerMessage::query()->findOrFail($id);
    }

    private function items(array $parsed): MessengerItemService
    {
        $parser = Mockery::mock(RequestItemParsingService::class);
        $parser->shouldReceive('parseItemsWithGPT')->andReturn($parsed);

        return new MessengerItemService($parser, Mockery::mock(BotRequestService::class), Mockery::mock(BotIntakeStore::class));
    }

    public function test_only_a_named_part_becomes_a_position_by_itself(): void
    {
        $this->assertTrue(MessengerItemService::looksLikePart('Двигатель с энкодером PM10 для привода VF5 (шкив HTD) Fermator'));
        foreach (['Я реквизиты выслал', 'Здравствуйте', 'Доставка CDEK в пункт выдачи ?', 'Ширина пластины роликов 3,5', 'client@example.test', '5258065241', 'Двигатель когда?', '', 'Фото паспорта будет позже', 'Двигатель PM10 на 48 В есть в комплекте с энкодером?',
            'мы по этому коммерческому можем платить или вы счет выставите?'] as $text) {
            $this->assertFalse(MessengerItemService::looksLikePart($text), $text);
        }
    }

    public function test_a_message_becomes_items_once(): void
    {
        $service = $this->items([['name' => 'Двигатель с энкодером PM10', 'qty' => 1], ['name' => 'Фотозавеса']]);
        $request = Request::findOrFail(5);
        $message = MessengerMessage::findOrFail(20);

        $ids = $service->add($request, collect([$message]));
        $this->assertCount(1, $ids, 'фотозавеса в заявке уже есть');
        $this->assertSame(2, RequestItem::findOrFail($ids[0])->position);
        $this->assertSame($ids, MessengerItemService::itemIds($message->fresh()));
        $this->assertSame([], $service->add($request, collect([$message])), 'повтор не задваивает');

        // Разборщик молчит: сам бот позицию не выдумывает, а менеджеру кнопкой — текст клиента.
        $other = $this->message(21, 'То, о чём говорили по телефону');
        $this->assertSame([], $this->items([])->add($request, collect([$other])));
        $ids = $this->items([])->add($request, collect([$other]), keepText: true);
        $this->assertSame('То, о чём говорили по телефону', RequestItem::findOrFail($ids[0])->parsed_name);
    }

    public function test_messages_alone_are_split_into_a_new_request(): void
    {
        Bus::fake();
        $res = app(RequestSplitService::class)->split(Request::findOrFail(5), [], [], 'same', null, User::findOrFail(1), [20]);

        $new = Request::findOrFail($res['new_request_id']);
        $this->assertTrue($res['parsing']);
        $this->assertSame(['max', 3, 1, '+70000000000', 'Заявка из MAX — ООО «Лифт»'], [(string) ($new->source instanceof \BackedEnum ? $new->source->value : $new->source), $new->messenger_chat_id, $new->assigned_user_id, $new->client_phone, $new->subject]);
        $this->assertSame($new->id, (int) MessengerMessage::findOrFail(20)->request_id);
        $this->assertSame($new->id, (int) $new->messengerChat->stateGet('active_request_id'));
        $this->assertSame(RequestStatus::Invoiced, Request::findOrFail(5)->status);
        $this->assertSame(['split_into', 'split_from'], RequestStateChange::orderBy('id')->pluck('event')->all());
        Bus::assertDispatched(AddMessengerItemsJob::class, fn ($j) => $j->requestId === $new->id && $j->messageIds === [20] && $j->keepText);
    }

    public function test_items_made_from_the_message_move_with_it(): void
    {
        Bus::fake();
        DB::table('request_items')->insert(['id' => 11, 'request_id' => 5, 'position' => 2, 'parsed_name' => 'Двигатель', 'is_active' => 1]);
        MessengerMessage::findOrFail(20)->forceFill(['meta' => ['item_ids' => [11]]])->save();
        $this->message(22, 'Уточните шкив', 'manager');

        $res = Livewire::test(SplitDialog::class, ['request' => Request::findOrFail(5)])->call('show', 20)
            ->assertSet('selectedMessageIds', [20])->assertSet('selectedItemIds', [11])
            ->assertSee('Двигатель с энкодером PM10')->assertSee('Уточните шкив')->assertSee('Сообщения в мессенджере')
            ->set('selectedMessageIds', [20, 22])->call('save')->assertHasNoErrors()->assertSet('open', false);

        $new = Request::query()->where('internal_code', 'MZ2026-00006')->firstOrFail();
        $this->assertSame([$new->id, 1], [(int) RequestItem::findOrFail(11)->request_id, RequestItem::findOrFail(11)->position]);
        $this->assertSame([11], MessengerItemService::itemIds(MessengerMessage::findOrFail(20)));
        $this->assertSame(0, MessengerMessage::where('request_id', 5)->count());
        Bus::assertNotDispatched(AddMessengerItemsJob::class);
    }

    public function test_what_cannot_be_split_off(): void
    {
        $service = app(RequestSplitService::class);
        $this->message(23, 'Заявка', 'request');
        $this->message(24, 'Ответ менеджера', 'manager');
        foreach ([[[], []], [[], [23]], [[], [24]], [[], [999]], [[100], []]] as [$emails, $messages]) {
            try {
                $service->validate(Request::findOrFail(5), $emails, [], User::findOrFail(1), $messages);
                $this->fail(json_encode([$emails, $messages]));
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_buttons_under_a_client_message(): void
    {
        $html = fn (MessengerMessage $m, bool $can = true) => view('livewire.requests.partials.messenger-message-actions', ['m' => $m, 'canSplitMessages' => $can])->render();
        $this->assertStringContainsString('В новую заявку', $html(MessengerMessage::findOrFail(20)));
        $this->assertStringContainsString('В позиции', $html(MessengerMessage::findOrFail(20)));
        $this->assertStringNotContainsString('В позиции', $html($this->message(25, 'x', 'client', ['item_ids' => [1]])));
        $this->assertSame('', trim($html($this->message(26, 'x', 'manager'))));
        $this->assertSame('', trim($html(MessengerMessage::findOrFail(20), false)));
    }

    private function changes(array ...$rows): void
    {
        foreach ($rows as [$from, $to, $event]) {
            DB::table('request_state_changes')->insert(['request_id' => 5, 'from_status' => $from, 'to_status' => $to, 'event' => $event, 'created_at' => now()]);
        }
    }

    public function test_a_mistaken_quote_mark_is_undone(): void
    {
        $marks = app(ManualQuoteMark::class);
        // Как в MZ2026-06726: нажали, вернули, «мяч у клиента» — а чип так и «КП отправлено».
        DB::table('requests')->where('id', 5)->update(['status' => 'awaiting_client_clarification', 'peak_status' => 'quoted']);
        $this->changes(['in_progress', 'awaiting_client_clarification', 'manual_ball_client'], ['awaiting_client_clarification', 'quoted', 'manual'], ['quoted', 'in_progress', 'manual'], ['in_progress', 'awaiting_client_clarification', 'manual_ball_client']);
        $this->assertSame(RequestStatus::Quoted, Request::findOrFail(5)->displayedStatus);
        $this->assertTrue($marks->isFresh(Request::findOrFail(5)));

        $this->assertTrue($marks->undo(Request::findOrFail(5), User::findOrFail(1)));
        $request = Request::findOrFail(5);
        $this->assertSame([RequestStatus::AwaitingClientClarification, null, RequestStatus::AwaitingClientClarification], [$request->status, $request->peak_status, $request->displayedStatus]);
        $this->assertSame(ManualQuoteMark::EVENT, RequestStateChange::query()->latest('id')->value('event'));
        $this->assertFalse($marks->undo($request, User::findOrFail(1)), 'второй раз снимать нечего');
    }

    public function test_undo_right_after_the_mark_returns_the_previous_status(): void
    {
        DB::table('requests')->where('id', 5)->update(['status' => 'quoted', 'peak_status' => 'quoted']);
        $this->changes(['in_progress', 'awaiting_client_clarification', 'manual_ball_client'], ['awaiting_client_clarification', 'quoted', 'manual']);
        app(ManualQuoteMark::class)->undo(Request::findOrFail(5), User::findOrFail(1));
        $this->assertSame(RequestStatus::AwaitingClientClarification, Request::findOrFail(5)->status);
    }

    public function test_a_real_quote_keeps_its_milestone(): void
    {
        $marks = app(ManualQuoteMark::class);
        DB::table('requests')->where('id', 5)->update(['status' => 'in_progress', 'peak_status' => 'quoted']);
        $this->changes(['in_progress', 'quoted', 'manual'], ['quoted', 'in_progress', 'manual']);
        DB::table('request_state_changes')->update(['created_at' => now()->subHours(3)]);
        $this->assertNotNull($marks->find(Request::findOrFail(5)));
        $this->assertFalse($marks->isFresh(Request::findOrFail(5)), 'через час возврат в работу отметку сам не снимает');

        DB::table('outbound_quotes')->insert(['request_id' => 5]);
        $this->assertNull($marks->find(Request::findOrFail(5)));

        DB::table('outbound_quotes')->delete();
        $this->changes(['in_progress', 'quoted', 'ai_auto_apply']);
        $this->assertNull($marks->find(Request::findOrFail(5)), 'поставила система по письму');
    }
}
