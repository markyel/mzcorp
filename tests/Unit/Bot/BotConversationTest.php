<?php

namespace Tests\Unit\Bot;

use App\Enums\MessengerChannel;
use App\Mail\BotVerificationCodeMail;
use App\Models\MessengerChat;
use App\Models\Organization;
use App\Models\Request;
use App\Services\Bot\BotConversationService;
use App\Services\Bot\BotMessenger;
use App\Services\Bot\BotMessengers;
use App\Services\Bot\BotPriceService;
use App\Services\Bot\BotRequestService;
use App\Services\Bot\BotUpdate;
use App\Services\Clients\OrganizationLinkGuard;
use App\Services\Clients\OrganizationRegistryService;
use App\Services\Mail\SystemNotificationMailer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Сквозной диалог бота заявок: регистрация (e-mail с кодом, имя, телефон,
 * ИНН), цена по артикулу, черновик и отправка заявки. Мессенджер, реестр,
 * привязка, цена и создание заявки — подставные; БД — SQLite в памяти.
 */
class BotConversationTest extends TestCase
{
    private FakeBotMessenger $messenger;

    private ?string $sentCode = null;

    private int $updateNo = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.bot_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'bot_test',
        ]);
        Schema::create('organizations', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('inn')->nullable();
            $t->string('pricing_mode')->nullable();
            $t->decimal('discount_percent', 5, 2)->nullable();
            $t->timestamps();
        });
        Schema::create('messenger_chats', function (Blueprint $t) {
            $t->id();
            $t->string('channel', 16);
            $t->string('external_user_id', 64);
            $t->string('chat_id', 64);
            foreach (['username', 'first_name', 'last_name', 'email', 'contact_name', 'phone', 'company_name', 'inn'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamp('email_verified_at')->nullable();
            $t->unsignedBigInteger('organization_id')->nullable();
            $t->text('state')->nullable();
            $t->unsignedInteger('messages_count')->default(0);
            $t->unsignedInteger('requests_count')->default(0);
            $t->timestamp('last_message_at')->nullable();
            $t->timestamp('blocked_at')->nullable();
            $t->timestamps();
        });
        Schema::create('messenger_messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('messenger_chat_id');
            $t->unsignedBigInteger('request_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('direction', 8);
            $t->string('kind', 24);
            $t->text('text')->nullable();
            $t->text('meta')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('requests', function (Blueprint $t) {
            $t->id();
            $t->string('internal_code');
            $t->string('status')->default('assigned');
            $t->unsignedBigInteger('messenger_chat_id')->nullable();
            $t->unsignedBigInteger('assigned_user_id')->nullable();
            $t->string('client_name')->nullable();
            $t->string('client_email')->nullable();
            $t->unsignedBigInteger('merged_into_id')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('email_attachments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('email_message_id')->nullable();
            $t->string('filename');
            $t->string('mime_type')->nullable();
            $t->unsignedBigInteger('size_bytes')->default(0);
            $t->string('file_path');
            $t->string('disk')->nullable();
            $t->timestamps();
        });
        Schema::create('outbound_quotes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('request_id');
            $t->unsignedBigInteger('email_attachment_id')->nullable();
            $t->string('document_type');
            $t->string('document_number')->nullable();
            $t->date('document_date')->nullable();
            $t->string('status');
            $t->timestamps();
        });

        $this->messenger = new FakeBotMessenger();
        $messengers = Mockery::mock(BotMessengers::class);
        $messengers->shouldReceive('for')->andReturn($this->messenger);
        $this->app->instance(BotMessengers::class, $messengers);

        $mailer = Mockery::mock(SystemNotificationMailer::class);
        $mailer->shouldReceive('sendMailable')->andReturnUsing(function ($to, $mail) {
            if ($mail instanceof BotVerificationCodeMail) {
                $this->sentCode = $mail->code;
            }

            return true;
        });
        $this->app->instance(SystemNotificationMailer::class, $mailer);
    }

    private function send(string $text = '', ?string $callback = null, ?string $phone = null): string
    {
        $this->messenger->sent = [];
        $u = new BotUpdate(MessengerChannel::Telegram, (string) ++$this->updateNo, '77', '77', 'ivan', 'Иван', null,
            text: $text, callbackId: $callback !== null ? 'cb'.$this->updateNo : null, callbackData: $callback,
            isStart: $text === '/start', contactPhone: $phone);
        app(BotConversationService::class)->handle($u);

        return implode("\n---\n", array_column($this->messenger->sent, 'html'));
    }

    private function chat(): MessengerChat
    {
        return MessengerChat::query()->firstOrFail();
    }

    public function test_registration_price_draft_and_submit(): void
    {
        $org = Organization::create(['name' => 'ООО «Лифт-Сервис»', 'inn' => '7701234567']);
        $registry = Mockery::mock(OrganizationRegistryService::class);
        $registry->shouldReceive('resolveForIngest')->with('7701234567')->andReturn(['status' => 'ok', 'org' => $org, 'created' => false]);
        $this->app->instance(OrganizationRegistryService::class, $registry);
        $guard = Mockery::mock(OrganizationLinkGuard::class);
        $guard->shouldReceive('link')->once()->withArgs(fn ($o, $email, $ctx) => $o->id === $org->id && $email === 'ivan@lift.ru' && ($ctx['self_declared'] ?? false))
            ->andReturn(['status' => 'pending', 'requests_linked' => 0]);
        $this->app->instance(OrganizationLinkGuard::class, $guard);
        $prices = Mockery::mock(BotPriceService::class);
        $prices->shouldReceive('quote')->andReturn(['found' => true, 'sku' => 'M12345', 'name' => 'Ролик', 'price' => 1500.0, 'for_org' => null, 'stock' => 2.0, 'lead_days' => null, 'catalog_item_id' => 1]);
        $this->app->instance(BotPriceService::class, $prices);
        $requests = Mockery::mock(BotRequestService::class);
        $requests->shouldReceive('submit')->once()->andReturnUsing(function (MessengerChat $chat) {
            $this->assertSame(['M12345', null], array_column((array) $chat->stateGet('draft'), 'sku'));
            $r = new Request();
            $r->internal_code = 'M-2026-20001';

            return $r;
        });
        $this->app->instance(BotRequestService::class, $requests);

        $this->assertStringContainsString('рабочий e-mail', $this->send('/start'));
        // Артикул до подтверждения — запоминается, цена придёт сразу после кода.
        $this->assertStringContainsString('после подтверждения', $this->send('Есть в наличии? Артикул: M12345'));
        $this->assertStringContainsString('Не похоже на e-mail', $this->send('ivan'));
        $this->assertStringContainsString('Отправили код', $this->send('Ivan@Lift.ru'));
        $this->assertNotNull($this->sentCode);

        $wrong = $this->sentCode === '000000' ? '111111' : '000000';
        $this->assertStringContainsString('Код не подошёл', $this->send($wrong));
        // Больше ничего не спрашиваем: после кода — сразу цена.
        $afterCode = html_entity_decode($this->send($this->sentCode));
        $this->assertStringContainsString('E-mail подтверждён', $afterCode);
        $this->assertStringContainsString('1 500,00 ₽', $afterCode);
        $this->assertStringNotContainsString('обращаться', $afterCode);
        $this->assertTrue($this->chat()->isVerified());

        $this->assertStringContainsString('Добавили', $this->send(callback: 'add:M12345'));
        $this->assertStringContainsString('ролик Fermator', $this->send('ролик Fermator 2 шт'));

        // Первая заявка — анкета, каждый вопрос можно пропустить.
        $this->assertStringContainsString('Как к вам обращаться', $this->send(callback: 'send'));
        $this->assertStringContainsString('Телефон', $this->send('Иван Петров'));
        $this->assertTrue(collect($this->messenger->lastButtons())->flatten(1)->contains(fn ($b) => ! empty($b['contact'])));
        // В Telegram кнопка «Пропустить» рядом с «Отправить номер» приходит текстом.
        $this->assertStringContainsString('ИНН', $this->send('Пропустить'));
        $this->assertNull($this->chat()->phone);

        $this->assertStringContainsString('ООО «Лифт-Сервис»', html_entity_decode($this->send('7701234567')));
        $done = html_entity_decode($this->send(callback: 'org_yes'));
        $this->assertStringContainsString('подтвердит менеджер', $done);
        $this->assertStringContainsString('M-2026-20001', $done);
        $chat = $this->chat();
        $this->assertSame('Иван Петров', $chat->contact_name);
        $this->assertNull($chat->organization_id);
        $this->assertSame([], (array) $chat->stateGet('draft', []));
    }

    public function test_second_request_does_not_ask_again_and_skip_all_sends_at_once(): void
    {
        $requests = Mockery::mock(BotRequestService::class);
        $requests->shouldReceive('submit')->twice()->andReturnUsing(function () {
            $r = new Request();
            $r->internal_code = 'M-2026-30001';

            return $r;
        });
        $this->app->instance(BotRequestService::class, $requests);
        MessengerChat::create(['channel' => 'telegram', 'external_user_id' => '77', 'chat_id' => '77', 'email' => 'a@b.ru', 'email_verified_at' => now()]);

        $this->send(callback: 'req');
        $this->send('ролик');
        $this->assertStringContainsString('обращаться', $this->send(callback: 'send'));
        $this->assertStringContainsString('M-2026-30001', $this->send(callback: 'skip_all'));

        $this->send(callback: 'req');
        $this->send('ещё ролик');
        $this->assertStringContainsString('M-2026-30001', $this->send(callback: 'send'));
    }

    public function test_free_text_goes_to_manager_of_open_request(): void
    {
        $chat = MessengerChat::create(['channel' => 'telegram', 'external_user_id' => '77', 'chat_id' => '77', 'email' => 'a@b.ru', 'email_verified_at' => now()]);
        $mine = \Illuminate\Support\Facades\DB::table('requests')->insertGetId(['internal_code' => 'M-2026-40001', 'messenger_chat_id' => $chat->id, 'created_at' => now()]);
        $foreign = \Illuminate\Support\Facades\DB::table('requests')->insertGetId(['internal_code' => 'M-2026-40002', 'messenger_chat_id' => 999, 'created_at' => now()]);

        $thread = Mockery::mock(\App\Services\Bot\BotThreadService::class);
        $thread->shouldReceive('fromClient')->twice()->withArgs(fn ($c, $r, $text) => $r->id === $mine && in_array($text, ['Когда отгрузка?', 'Оплатили вчера'], true));
        $this->app->instance(\App\Services\Bot\BotThreadService::class, $thread);

        $this->assertStringContainsString('Куда отправить', $this->send('Когда отгрузка?'));
        $this->assertTrue(collect($this->messenger->lastButtons())->flatten(1)->contains(fn ($b) => ($b['data'] ?? '') === 'tomgr:'.$mine));
        $this->assertStringContainsString('Передали менеджеру', $this->send(callback: 'tomgr:'.$mine));

        // Кнопка «Ответить» под уведомлением — следующее сообщение уходит менеджеру.
        $this->assertStringContainsString('M-2026-40001', $this->send(callback: 'reply:'.$mine));
        $this->assertStringContainsString('Передали менеджеру', $this->send('Оплатили вчера'));

        // Чужая заявка — нельзя.
        $this->assertStringNotContainsString('Напишите сообщение', $this->send(callback: 'reply:'.$foreign));
    }

    /** MZ2026-06574: двигатель ушёл репликой в заявку со счётом — ни позиции, ни новой заявки. */
    public function test_a_named_part_after_the_quote_offers_a_new_request_first_and_becomes_an_item(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        Schema::create('catalog_items', function (Blueprint $t) {
            $t->id();
            $t->string('sku');
            $t->string('name');
            $t->boolean('is_active')->default(true);
        });
        foreach (range(1, 6) as $i) {
            \Illuminate\Support\Facades\DB::table('catalog_items')->insert(['sku' => 'M1000'.$i, 'name' => 'Двигатель привода '.$i]);
        }
        $chat = MessengerChat::create(['channel' => 'telegram', 'external_user_id' => '77', 'chat_id' => '77', 'email' => 'a@b.ru', 'email_verified_at' => now()]);
        $id = \Illuminate\Support\Facades\DB::table('requests')->insertGetId(['internal_code' => 'M-2026-40001', 'status' => 'invoiced', 'messenger_chat_id' => $chat->id, 'created_at' => now()]);
        $thread = Mockery::mock(\App\Services\Bot\BotThreadService::class);
        $thread->shouldReceive('fromClient')->andReturnUsing(fn ($c, $r, $text) => \App\Models\MessengerMessage::create(['messenger_chat_id' => $c->id, 'request_id' => $r->id, 'direction' => 'in', 'kind' => 'client', 'text' => $text]));
        $this->app->instance(\App\Services\Bot\BotThreadService::class, $thread);
        $first = fn () => $this->messenger->lastButtons()[0][0]['data'];

        $this->assertStringContainsString('Похоже на новую заявку', $this->send('Двигатель с энкодером PM10 для привода VF5 (шкив HTD) Fermator'));
        $this->assertSame('draft_text', $first());
        // Всё же к прежней — менеджер получит и сообщение, и позицию.
        $this->send(callback: 'tomgr:'.$id);
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\Bot\AddMessengerItemsJob::class, fn ($j) => $j->requestId === $id);

        // Вопрос по сделке — как раньше: сначала менеджеру, позицией не становится.
        $this->assertStringContainsString('Куда отправить', $this->send('Когда отгрузка?'));
        $this->assertSame('tomgr:'.$id, $first());
        $this->send(callback: 'tomgr:'.$id);
        \Illuminate\Support\Facades\Bus::assertDispatchedTimes(\App\Jobs\Bot\AddMessengerItemsJob::class, 1);
    }

    public function test_photos_and_files_go_to_the_draft(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $chat = MessengerChat::create(['channel' => 'telegram', 'external_user_id' => '77', 'chat_id' => '77', 'email' => 'a@b.ru', 'email_verified_at' => now()]);

        $send = function (array $files, string $caption = '', ?string $group = null) {
            $this->messenger->sent = [];
            app(BotConversationService::class)->handle(new BotUpdate(MessengerChannel::Telegram, (string) ++$this->updateNo, '77', '77',
                text: $caption, files: $files, mediaGroupId: $group));

            return implode("\n", array_column($this->messenger->sent, 'html'));
        };

        // Фото с подписью без «Новая заявка» — сразу черновик: подпись — строка, фото — файл.
        $out = $send([['kind' => 'photo', 'ref' => 'p1', 'name' => null, 'mime' => 'image/jpeg', 'size' => 1000]], 'Нужен такой ролик, 2 шт', 'alb');
        $this->assertStringContainsString('Файлов: 1', $out);
        $this->assertStringContainsString('Нужен такой ролик', $out);
        // Второе фото того же альбома — без отдельного ответа.
        $this->assertSame('', $send([['kind' => 'photo', 'ref' => 'p2', 'name' => null, 'mime' => 'image/jpeg', 'size' => 1000]], '', 'alb'));
        $out = $send([['kind' => 'file', 'ref' => 'x', 'name' => 'список.xlsx', 'mime' => 'application/vnd.ms-excel', 'size' => 2000]]);
        $this->assertStringContainsString('Файлов: 3', $out);

        $files = (array) $chat->fresh()->stateGet('draft_files');
        $this->assertCount(3, $files);
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($files[0]['path']);
        $this->assertSame('awaiting', array_key_exists('awaiting', (array) $chat->fresh()->state) ? 'awaiting' : null);

        // Слишком большой файл — не берём, объясняем.
        $this->assertStringContainsString('больше 20 МБ', $send([['kind' => 'file', 'ref' => 'big', 'name' => 'видео.mp4', 'mime' => 'video/mp4', 'size' => 50 * 1024 * 1024]]));

        // «Очистить» удаляет и файлы.
        $this->send(callback: 'clear');
        \Illuminate\Support\Facades\Storage::disk('local')->assertMissing($files[0]['path']);
        $this->assertSame([], (array) $chat->fresh()->stateGet('draft_files', []));
    }

    public function test_manager_writes_text_and_file_and_sees_blocked_bot(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $activity = Mockery::mock(\App\Services\Request\RequestActivityService::class);
        $activity->shouldReceive('touch');
        $this->app->instance(\App\Services\Request\RequestActivityService::class, $activity);

        $chat = MessengerChat::create(['channel' => 'telegram', 'external_user_id' => '77', 'chat_id' => '77', 'email' => 'a@b.ru', 'email_verified_at' => now()]);
        $rid = \Illuminate\Support\Facades\DB::table('requests')->insertGetId(['internal_code' => 'M-2026-50001', 'messenger_chat_id' => $chat->id, 'client_email' => 'a@b.ru', 'created_at' => now()]);
        $request = Request::find($rid);
        $manager = new \App\Models\User(['name' => 'Агрызков Сергей']);
        $manager->id = 16;
        $svc = app(\App\Services\Bot\BotThreadService::class);

        $res = $svc->fromManager($request, $manager, 'Уточните марку лифта', [['bytes' => 'PDF', 'name' => 'схема.pdf', 'mime' => 'application/pdf']]);
        $this->assertTrue($res['ok'], $res['message']);
        $this->assertStringContainsString('Агрызков Сергей', $this->messenger->sent[0]['html']);
        $this->assertSame('схема.pdf', $this->messenger->documents[0]['filename']);
        $msg = \App\Models\MessengerMessage::query()->where('kind', 'manager')->firstOrFail();
        $this->assertSame('схема.pdf', $msg->meta['attachments'][0]['name']);
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($msg->meta['attachments'][0]['path']);
        $this->assertSame($rid, (int) $chat->fresh()->stateGet('active_request_id'));

        // Клиент отключил бота — сообщение не дошло, статус это показывает.
        $this->messenger->blocked = true;
        $res = $svc->fromManager($request, $manager, 'Вы здесь?');
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('отключил бота', $res['message']);
        $this->assertTrue(\App\Services\Bot\BotThreadService::presence($chat->fresh())['blocked']);

        // Клиент написал снова — снова на связи.
        $this->travel(1)->minutes();
        \App\Models\MessengerMessage::create(['messenger_chat_id' => $chat->id, 'direction' => 'in', 'kind' => 'text', 'text' => 'да']);
        $p = \App\Services\Bot\BotThreadService::presence($chat->fresh());
        $this->assertFalse($p['blocked']);
        $this->assertTrue($p['active']);
    }

    public function test_reply_after_manager_message_goes_to_him_without_asking(): void
    {
        $chat = MessengerChat::create(['channel' => 'telegram', 'external_user_id' => '77', 'chat_id' => '77', 'email' => 'a@b.ru', 'email_verified_at' => now()]);
        $rid = \Illuminate\Support\Facades\DB::table('requests')->insertGetId(['internal_code' => 'M-2026-50002', 'messenger_chat_id' => $chat->id, 'created_at' => now()]);
        $chat->stateSet('active_request_id', $rid);
        $chat->save();
        \App\Models\MessengerMessage::create(['messenger_chat_id' => $chat->id, 'request_id' => $rid, 'direction' => 'out', 'kind' => 'manager', 'text' => 'Какая марка лифта?']);

        $thread = Mockery::mock(\App\Services\Bot\BotThreadService::class);
        $thread->shouldReceive('fromClient')->once()->withArgs(fn ($c, $r, $text) => $r->id === $rid && $text === 'OTIS GEN2');
        $this->app->instance(\App\Services\Bot\BotThreadService::class, $thread);

        $this->assertStringContainsString('Передали менеджеру', $this->send('OTIS GEN2'));
    }

    public function test_photo_after_a_live_question_and_a_clarification_notice_goes_to_the_request(): void
    {
        // Чат 545, MZ2026-05660 (15.12.2026): менеджер спросил в живом чате и завершил его, бот написал «нужно уточнение,
        // ответить можно здесь», клиент прислал фото — бот спросил «Куда отправить?», и фото до заявки не дошло.
        \Illuminate\Support\Facades\Storage::fake('local');
        $chat = MessengerChat::create(['channel' => 'telegram', 'external_user_id' => '77', 'chat_id' => '77', 'email' => 'a@b.ru', 'email_verified_at' => now()]);
        $rid = \Illuminate\Support\Facades\DB::table('requests')->insertGetId(['internal_code' => 'MZ2026-05660', 'messenger_chat_id' => $chat->id, 'created_at' => now()]);
        $chat->stateSet('active_request_id', $rid);
        $chat->save();
        \App\Models\MessengerMessage::create(['messenger_chat_id' => $chat->id, 'request_id' => $rid, 'direction' => 'out', 'kind' => 'live', 'text' => 'Сообщите модель лифта и ещё фото']);
        \App\Models\MessengerMessage::create(['messenger_chat_id' => $chat->id, 'request_id' => $rid, 'direction' => 'out', 'kind' => 'notify', 'text' => 'Нужно уточнение', 'meta' => ['status' => 'awaiting_client_clarification']]);

        $thread = Mockery::mock(\App\Services\Bot\BotThreadService::class);
        $thread->shouldReceive('fromClient')->once()->withArgs(fn ($c, $r, $text, $files) => $r->id === $rid && count($files) === 1);
        $this->app->instance(\App\Services\Bot\BotThreadService::class, $thread);

        $this->messenger->sent = [];
        app(BotConversationService::class)->handle(new BotUpdate(MessengerChannel::Telegram, (string) ++$this->updateNo, '77', '77',
            text: '', files: [['kind' => 'photo', 'ref' => 'p1', 'name' => null, 'mime' => 'image/jpeg', 'size' => 1000]]));
        $out = implode("\n", array_column($this->messenger->sent, 'html'));

        $this->assertStringContainsString('Передали менеджеру по заявке <b>MZ2026-05660</b>', $out);
        $this->assertStringNotContainsString('Куда отправить', $out);
    }

    public function test_only_a_clarification_notice_also_opens_the_conversation(): void
    {
        $chat = MessengerChat::create(['channel' => 'telegram', 'external_user_id' => '77', 'chat_id' => '77', 'email' => 'a@b.ru', 'email_verified_at' => now()]);
        $rid = \Illuminate\Support\Facades\DB::table('requests')->insertGetId(['internal_code' => 'M-2026-50009', 'messenger_chat_id' => $chat->id, 'created_at' => now()]);
        $chat->stateSet('active_request_id', $rid);
        $chat->save();
        \App\Models\MessengerMessage::create(['messenger_chat_id' => $chat->id, 'request_id' => $rid, 'direction' => 'out', 'kind' => 'notify', 'text' => 'КП готово', 'meta' => ['status' => 'quoted']]);
        // Уведомление о КП — не вопрос: текст не уходит менеджеру без спроса.
        $this->assertStringContainsString('Куда отправить', $this->send('спасибо, посмотрим'));

        \App\Models\MessengerMessage::create(['messenger_chat_id' => $chat->id, 'request_id' => $rid, 'direction' => 'out', 'kind' => 'notify', 'text' => 'Нужно уточнение', 'meta' => ['status' => 'awaiting_client_clarification']]);
        $thread = Mockery::mock(\App\Services\Bot\BotThreadService::class);
        $thread->shouldReceive('fromClient')->once()->withArgs(fn ($c, $r, $text) => $r->id === $rid && $text === 'Лифт OTIS, 4 троса');
        $this->app->instance(\App\Services\Bot\BotThreadService::class, $thread);
        $this->assertStringContainsString('Передали менеджеру', $this->send('Лифт OTIS, 4 троса'));
    }

    /** MZ2026-00881, 10.11.2026: артикулы после КП менеджера уходили ему в старую заявку вместо цены. */
    private function chatInConversation(): array
    {
        $chat = MessengerChat::create(['channel' => 'telegram', 'external_user_id' => '77', 'chat_id' => '77', 'email' => 'a@b.ru', 'email_verified_at' => now()]);
        $rid = \Illuminate\Support\Facades\DB::table('requests')->insertGetId(['internal_code' => 'M-2026-50003', 'messenger_chat_id' => $chat->id, 'created_at' => now()]);
        $chat->stateSet('active_request_id', $rid);
        $chat->save();
        \App\Models\MessengerMessage::create(['messenger_chat_id' => $chat->id, 'request_id' => $rid, 'direction' => 'out', 'kind' => 'manager', 'text' => 'Предложение МЗ-373130', 'created_at' => now()->subMinutes(5)]);

        return [$chat, $rid];
    }

    public function test_articles_during_a_conversation_ask_whether_for_the_request_or_the_price(): void
    {
        [, $rid] = $this->chatInConversation();
        $prices = Mockery::mock(BotPriceService::class);
        $prices->shouldReceive('quote')->andReturn(['found' => true, 'sku' => 'M06258', 'name' => 'Ролик', 'price' => 1500.0, 'for_org' => null, 'stock' => 2.0, 'lead_days' => null, 'catalog_item_id' => 1]);
        $this->app->instance(BotPriceService::class, $prices);
        $thread = Mockery::mock(\App\Services\Bot\BotThreadService::class);
        $thread->shouldNotReceive('fromClient');
        $this->app->instance(\App\Services\Bot\BotThreadService::class, $thread);

        $answer = $this->send('M06258');

        $this->assertStringContainsString('Это к заявке <b>M-2026-50003</b> или узнать цену?', $answer);
        $this->assertStringNotContainsString('Передали менеджеру', $answer);
        $this->assertStringContainsString('Ролик', $this->send('', 'skuprice'));
    }

    public function test_articles_for_the_request_go_to_the_manager_on_the_button(): void
    {
        [, $rid] = $this->chatInConversation();
        $thread = Mockery::mock(\App\Services\Bot\BotThreadService::class);
        $thread->shouldReceive('fromClient')->once()->withArgs(fn ($c, $r, $text) => $r->id === $rid && $text === 'M06258 2');
        $this->app->instance(\App\Services\Bot\BotThreadService::class, $thread);

        $this->send('M06258 2');

        $this->assertStringContainsString('Передали менеджеру', $this->send('', 'tomgr:'.$rid));
    }

    public function test_articles_for_the_request_become_its_items(): void
    {
        [, $rid] = $this->chatInConversation();
        $this->itemTables();
        $cid = \Illuminate\Support\Facades\DB::table('catalog_items')->insertGetId(['sku' => 'M06258', 'name' => 'Ролик', 'is_active' => true]);
        $thread = Mockery::mock(\App\Services\Bot\BotThreadService::class);
        $thread->shouldReceive('fromClient')->once();
        $this->app->instance(\App\Services\Bot\BotThreadService::class, $thread);

        $this->send('M06258 2');
        $answer = $this->send('', 'tomgr:'.$rid);

        $this->assertStringContainsString('Добавили в заявку <b>M-2026-50003</b>: M06258', $answer);
        $item = \Illuminate\Support\Facades\DB::table('request_items')->where('request_id', $rid)->first();
        $this->assertSame($cid, (int) $item->catalog_item_id);
        $this->assertEquals(2, $item->parsed_qty);
        $this->assertSame('bot', $item->data_source);
    }

    public function test_an_article_already_in_another_open_request_asks_where_to_write(): void
    {
        // MZ2026-04290 / MZ2026-04674 (07.12.2026): вкладыш M22754 вёл другой менеджер в другой заявке клиента — дописанный
        // сюда, после оплаты он стал заявкой-остаткой, дублем.
        [, $rid] = $this->chatInConversation();
        $this->itemTables();
        \Illuminate\Support\Facades\DB::table('requests')->where('id', $rid)->update(['client_email' => 'a@b.ru']);
        $cid = \Illuminate\Support\Facades\DB::table('catalog_items')->insertGetId(['sku' => 'M22754', 'name' => 'Вкладыш башмака', 'is_active' => true]);
        $other = \Illuminate\Support\Facades\DB::table('requests')->insertGetId(['internal_code' => 'MZ2026-04674', 'client_email' => 'a@b.ru', 'status' => 'assigned', 'created_at' => now()]);
        \Illuminate\Support\Facades\DB::table('request_items')->insert(['request_id' => $other, 'position' => 1, 'parsed_name' => 'Вкладыш башмака L=110мм', 'parsed_article' => 'M22754', 'catalog_item_id' => $cid, 'is_active' => true]);
        $thread = Mockery::mock(\App\Services\Bot\BotThreadService::class);
        $thread->shouldReceive('fromClient')->once()->withArgs(fn ($chat, $request) => $request->id === $rid);
        $this->app->instance(\App\Services\Bot\BotThreadService::class, $thread);

        $this->send('M22754');
        $asked = $this->send('', 'tomgr:'.$rid);
        $this->assertStringContainsString('<b>M22754</b> — уже в заявке <b>MZ2026-04674</b>', $asked);
        $buttons = collect($this->messenger->lastButtons())->flatten(1)->pluck('data')->all();
        $this->assertSame(['tomgr:'.$other, 'tomgrf:'.$rid], $buttons);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('request_items')->where('request_id', $rid)->count());

        // «Всё равно дописать» — дописывается, как раньше.
        $this->assertStringContainsString('Добавили в заявку <b>M-2026-50003</b>: M22754', $this->send('', 'tomgrf:'.$rid));
    }

    /** Чат 555, MZ2026-05887 (17.12.2026): после КП на шкив клиент прислал платы — ушли в ту же заявку без вопроса. */
    private function chatAfterQuote(string $managerText): array
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        [$chat, $rid] = $this->chatInConversation();
        \Illuminate\Support\Facades\DB::table('requests')->where('id', $rid)->update(['status' => 'quoted']);
        \App\Models\MessengerMessage::query()->where('request_id', $rid)->update(['text' => $managerText]);
        $passed = new \ArrayObject;
        $thread = Mockery::mock(\App\Services\Bot\BotThreadService::class);
        $thread->shouldReceive('fromClient')->andReturnUsing(function ($c, $r, $text, $files = []) use ($passed) {
            $passed[] = [$r->id, $text, count($files)];
        });
        $this->app->instance(\App\Services\Bot\BotThreadService::class, $thread);

        return [$chat, $rid, $passed];
    }

    private function sendPhoto(string $caption = ''): string
    {
        $this->messenger->sent = [];
        app(BotConversationService::class)->handle(new BotUpdate(MessengerChannel::Telegram, (string) ++$this->updateNo, '77', '77',
            text: $caption, files: [['kind' => 'photo', 'ref' => 'p'.$this->updateNo, 'name' => null, 'mime' => 'image/jpeg', 'size' => 1000]]));

        return implode("\n", array_column($this->messenger->sent, 'html'));
    }

    public function test_after_the_quote_a_new_need_asks_and_becomes_a_new_request(): void
    {
        [$chat, $rid, $passed] = $this->chatAfterQuote('Добрый день, прошу прощения, первоначально неверно была указана цена.');

        $this->assertStringContainsString('Передали менеджеру', $this->send('Спасибо отправил на согласование'));
        $this->assertStringContainsString('Это новая заявка или дополнение к ней?', $this->sendPhoto());
        // Следом текст к фото — в то же самое, вопрос повторяется.
        $this->assertStringContainsString('Это новая заявка', $this->send('Посмотри пожалуйста такую плату нужно 3 шт'));
        $this->assertSame(['neednew', 'needsame'], collect($this->messenger->lastButtons())->flatten(1)->pluck('data')->all());
        $this->assertCount(1, $passed);

        $draft = $this->send('', 'neednew');
        $this->assertStringContainsString('такую плату нужно 3 шт', $draft);
        $this->assertStringContainsString('Файлов: 1', $draft);

        $requests = Mockery::mock(BotRequestService::class);
        $requests->shouldReceive('submit')->once()->andReturnUsing(fn () => (new Request)->forceFill(['id' => 900, 'internal_code' => 'MZ2026-09000']));
        $this->app->instance(BotRequestService::class, $requests);
        $chat->refresh()->stateSet('profile_asked', true);
        $chat->save();
        $this->assertStringContainsString('MZ2026-09000', $this->send('', 'send'));
        $this->assertSame(900, (int) $chat->refresh()->stateGet('active_request_id'));
        $this->assertCount(1, $passed);
    }

    public function test_after_the_quote_the_client_keeps_writing_to_the_same_request(): void
    {
        [, $rid, $passed] = $this->chatAfterQuote('Отправили КП.');

        $this->assertStringContainsString('Это новая заявка', $this->sendPhoto('Нужна такая же'));
        $this->assertStringContainsString('Передали менеджеру', $this->send('', 'needsame'));
        $this->assertSame([[$rid, 'Нужна такая же', 1]], $passed->getArrayCopy());
        // Ответил один раз — дальше не переспрашиваем.
        $this->assertStringContainsString('Передали менеджеру', $this->sendPhoto());
        $this->assertCount(2, $passed);
    }

    public function test_after_the_quote_an_answer_to_the_manager_and_a_payment_are_not_questioned(): void
    {
        [, , $passed] = $this->chatAfterQuote('Прошу фото ее тыльной стороны и уточните какой лифт.');

        $this->assertStringContainsString('Передали менеджеру', $this->sendPhoto());
        $this->assertStringContainsString('Передали менеджеру', $this->send('Или такую'));
        $this->assertCount(2, $passed);

        $this->assertFalse(\App\Services\Bot\BotNewNeed::looksLike('выставляйте счет, нужно 2 шт'));
        $this->assertFalse(\App\Services\Bot\BotNewNeed::looksLike('', ['Карточка Акварель.doc']));
        $this->assertTrue(\App\Services\Bot\BotNewNeed::looksLike('Посмотри пожалуйста такую плату нужно 3 шт'));
        $this->assertFalse(\App\Services\Bot\BotNewNeed::isQuestion('Добрый день, прошу прощения, цена была неверной.'));
    }

    public function test_an_unanswered_question_goes_to_the_manager(): void
    {
        [$chat, $rid, $passed] = $this->chatAfterQuote('Отправили КП.');
        $this->sendPhoto('Нужна такая плата');

        $this->assertSame(0, app(BotConversationService::class)->forwardUnanswered());
        $this->travel(16)->minutes();
        $this->assertSame(1, app(BotConversationService::class)->forwardUnanswered());
        $this->assertSame(0, app(BotConversationService::class)->forwardUnanswered());

        $this->assertSame([$rid, 1], [$passed[0][0], $passed[0][2]]);
        $this->assertStringContainsString('клиент не ответил', $passed[0][1]);
        $this->assertNull($chat->refresh()->stateGet('need'));
    }

    public function test_articles_after_the_quote_offer_a_new_request_first(): void
    {
        $this->chatAfterQuote('Отправили КП.');

        $this->assertStringContainsString('Это новая заявка', $this->send('M06258'));
        $this->assertSame('draft_text', collect($this->messenger->lastButtons())->flatten(1)->first()['data']);
        $this->assertStringContainsString('M06258', $this->send('', 'draft_text'));
    }

    private function itemTables(): void
    {
        \App\Models\RequestItem::flushEventListeners();
        Schema::create('catalog_items', function (Blueprint $t) {
            $t->id();
            $t->string('sku');
            $t->string('name')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('request_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('request_id');
            $t->integer('position')->nullable();
            $t->string('parsed_name')->nullable();
            $t->string('parsed_article')->nullable();
            $t->decimal('parsed_qty', 12, 3)->nullable();
            $t->string('parsed_unit')->nullable();
            $t->unsignedBigInteger('catalog_item_id')->nullable();
            $t->string('data_source')->nullable();
            $t->string('status')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
    }

    private function chatInReplyMode(int $minutesAgo): int
    {
        $chat = MessengerChat::create(['channel' => 'telegram', 'external_user_id' => '77', 'chat_id' => '77', 'email' => 'a@b.ru', 'email_verified_at' => now()]);
        $rid = \Illuminate\Support\Facades\DB::table('requests')->insertGetId(['internal_code' => 'M-2026-50004', 'messenger_chat_id' => $chat->id, 'created_at' => now()]);
        $chat->stateSet('awaiting', 'reply');
        $chat->stateSet('reply_request_id', $rid);
        $chat->stateSet('reply_at', now()->subMinutes($minutesAgo)->getTimestamp());
        $chat->save();

        return $rid;
    }

    public function test_articles_in_the_reply_mode_ask_too(): void
    {
        $this->chatInReplyMode(5);
        $thread = Mockery::mock(\App\Services\Bot\BotThreadService::class);
        $thread->shouldNotReceive('fromClient');
        $this->app->instance(\App\Services\Bot\BotThreadService::class, $thread);

        $this->assertStringContainsString('Это к заявке <b>M-2026-50004</b>', $this->send('M06258'));
    }

    public function test_the_reply_mode_ends_after_half_an_hour_of_silence(): void
    {
        $rid = $this->chatInReplyMode(BotConversationService::REPLY_IDLE_MINUTES + 1);
        $thread = Mockery::mock(\App\Services\Bot\BotThreadService::class);
        $thread->shouldNotReceive('fromClient');
        $this->app->instance(\App\Services\Bot\BotThreadService::class, $thread);
        \Illuminate\Support\Facades\DB::table('requests')->where('id', $rid)->update(['status' => 'closed_won', 'closed_at' => now()]);

        $answer = $this->send('Нужен ещё ролик на Otis');

        $this->assertStringNotContainsString('Передали менеджеру', $answer);
        $this->assertSame('', (string) $this->chat()->stateGet('awaiting', ''));
    }

    /** «Мои заявки», 11.11.2026: открытые заявки чата и с подтверждённого e-mail, КП ещё раз, запрос счёта. */
    private function chatWithRequests(): array
    {
        $chat = MessengerChat::create(['channel' => 'telegram', 'external_user_id' => '77', 'chat_id' => '77', 'email' => 'a@b.ru', 'email_verified_at' => now()]);
        $db = \Illuminate\Support\Facades\DB::table('requests');
        $ids = [
            'bot' => $db->insertGetId(['internal_code' => 'MZ2026-00001', 'status' => 'assigned', 'messenger_chat_id' => $chat->id, 'created_at' => now()]),
            'mail' => $db->insertGetId(['internal_code' => 'M-2026-50010', 'status' => 'quoted', 'client_email' => 'A@B.ru', 'created_at' => now()]),
            'closed' => $db->insertGetId(['internal_code' => 'M-2026-50011', 'status' => 'closed_won', 'client_email' => 'a@b.ru', 'closed_at' => now(), 'created_at' => now()]),
            'merged' => $db->insertGetId(['internal_code' => 'M-2026-50012', 'status' => 'assigned', 'client_email' => 'a@b.ru', 'merged_into_id' => 1, 'created_at' => now()]),
            'foreign' => $db->insertGetId(['internal_code' => 'M-2026-50013', 'status' => 'quoted', 'client_email' => 'c@d.ru', 'created_at' => now()]),
        ];
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::disk('local')->put('att/kp.pdf', '%PDF');
        $att = \Illuminate\Support\Facades\DB::table('email_attachments')->insertGetId(['filename' => 'kp.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 4, 'file_path' => 'att/kp.pdf', 'disk' => 'local']);
        \Illuminate\Support\Facades\DB::table('outbound_quotes')->insert(['request_id' => $ids['mail'], 'email_attachment_id' => $att, 'document_type' => 'outbound_quotation_full', 'document_number' => '373130', 'status' => 'matched']);

        return [$chat, $ids];
    }

    public function test_my_requests_lists_open_ones_of_the_chat_and_of_the_email(): void
    {
        $this->chatWithRequests();

        $answer = $this->send('/requests');

        $this->assertStringContainsString('MZ2026-00001', $answer);
        $this->assertStringContainsString('M-2026-50010', $answer);
        $this->assertStringNotContainsString('M-2026-50011', $answer);
        $this->assertStringNotContainsString('M-2026-50012', $answer);
        $this->assertStringNotContainsString('M-2026-50013', $answer);
        $data = array_column(array_merge(...array_merge(...array_column($this->messenger->sent, 'buttons'))), 'data');
        $this->assertContains('kp:2', $data);
        $this->assertContains('askinv:2', $data);
        $this->assertNotContains('kp:1', $data);
        $this->assertNotContains('askinv:1', $data);
    }

    public function test_the_quote_is_sent_again_and_a_foreign_one_is_not(): void
    {
        [, $ids] = $this->chatWithRequests();

        $this->send('', 'kp:'.$ids['mail']);
        $this->assertSame('КП №373130.pdf', $this->messenger->documents[0]['filename'] ?? null);

        $this->messenger->documents = [];
        $this->assertStringContainsString('Заявка не найдена', $this->send('', 'kp:'.$ids['foreign']));
        $this->assertSame([], $this->messenger->documents);
    }

    public function test_asking_for_an_invoice_tells_the_manager_and_awaits_the_invoice(): void
    {
        [$chat, $ids] = $this->chatWithRequests();
        $thread = Mockery::mock(\App\Services\Bot\BotThreadService::class);
        $thread->shouldReceive('fromClient')->once()->withArgs(fn ($c, $r, $text) => $r->id === $ids['mail'] && $text === '🧾 Прошу выставить счёт по «КП №373130».');
        $this->app->instance(\App\Services\Bot\BotThreadService::class, $thread);
        $states = Mockery::mock(\App\Services\Request\RequestStateService::class);
        $states->shouldReceive('transitionTo')->once()->withArgs(fn ($r, $to) => $r->id === $ids['mail'] && $to === \App\Enums\RequestStatus::AwaitingInvoice);
        $this->app->instance(\App\Services\Request\RequestStateService::class, $states);

        $this->assertStringContainsString('счёт по заявке <b>M-2026-50010</b> пришлём', $this->send('', 'askinv:'.$ids['mail']));
    }

    /** MZ2026-00946: КП менеджер прислал файлом в чат бота, не письмом — его и шлём ещё раз. */
    public function test_the_quote_the_manager_sent_in_the_chat_is_sent_again(): void
    {
        [$chat, $ids] = $this->chatWithRequests();
        \Illuminate\Support\Facades\Storage::disk('local')->put('bot-thread/1/a_kp.pdf', '%PDF');
        \Illuminate\Support\Facades\Storage::disk('local')->put('bot-thread/1/b_draw.pdf', '%PDF');
        \App\Models\MessengerMessage::create(['messenger_chat_id' => $chat->id, 'request_id' => $ids['bot'], 'direction' => 'out', 'kind' => 'manager', 'text' => '',
            'meta' => ['attachments' => [['path' => 'bot-thread/1/a_kp.pdf', 'name' => 'Предложение МЗ-373191 от 2026-11-10.pdf', 'mime' => 'application/pdf', 'size' => 4]]]]);
        \App\Models\MessengerMessage::create(['messenger_chat_id' => $chat->id, 'request_id' => $ids['bot'], 'direction' => 'out', 'kind' => 'manager', 'text' => 'чертёж',
            'meta' => ['attachments' => [['path' => 'bot-thread/1/b_draw.pdf', 'name' => 'Чертёж ролика.pdf', 'mime' => 'application/pdf', 'size' => 4]]]]);

        $this->send('/requests');
        $data = array_column(array_merge(...array_merge(...array_column($this->messenger->sent, 'buttons'))), 'data');
        $this->assertContains('kp:'.$ids['bot'], $data);

        $this->send('', 'kp:'.$ids['bot']);
        $this->assertSame('Предложение МЗ-373191 от 2026-11-10.pdf', $this->messenger->documents[0]['filename'] ?? null);
    }

    public function test_writing_on_a_request_from_the_email_links_it_to_the_chat(): void
    {
        [$chat, $ids] = $this->chatWithRequests();
        \App\Services\Bot\BotThreadService::adopt($chat, Request::query()->findOrFail($ids['mail']));

        $this->assertSame($chat->id, (int) Request::query()->findOrFail($ids['mail'])->messenger_chat_id);
    }

    public function test_the_reply_mode_keeps_going_while_the_client_writes(): void
    {
        $rid = $this->chatInReplyMode(20);
        $thread = Mockery::mock(\App\Services\Bot\BotThreadService::class);
        $thread->shouldReceive('fromClient')->once()->withArgs(fn ($c, $r, $text) => $r->id === $rid);
        $this->app->instance(\App\Services\Bot\BotThreadService::class, $thread);

        $this->assertStringContainsString('Передали менеджеру', $this->send('Нужен ещё ролик на Otis'));
        $this->assertGreaterThan(now()->subMinute()->getTimestamp(), (int) $this->chat()->stateGet('reply_at', 0));
    }

    public function test_menu_ends_the_conversation_with_the_manager(): void
    {
        $this->chatInConversation();
        $thread = Mockery::mock(\App\Services\Bot\BotThreadService::class);
        $thread->shouldNotReceive('fromClient');
        $this->app->instance(\App\Services\Bot\BotThreadService::class, $thread);

        $this->send('', 'menu');

        $this->assertStringNotContainsString('Передали менеджеру', $this->send('Нужен ещё ролик на Otis'));
    }

    public function test_only_articles_tell_a_price_request_from_a_reply(): void
    {
        $this->assertTrue(BotPriceService::onlySkus('M06258'));
        $this->assertTrue(BotPriceService::onlySkus('м04027 5'));
        $this->assertTrue(BotPriceService::onlySkus("M1234, M5678 2 шт.\nM9999 x3"));
        $this->assertFalse(BotPriceService::onlySkus('Добавьте M06258 к заказу'));
        $this->assertFalse(BotPriceService::onlySkus('OTIS GEN2'));
    }

    public function test_status_notification_texts(): void
    {
        $r = new Request();
        $r->internal_code = 'M-2026-19164';
        $r->client_email = 'a@b.ru';
        $this->assertStringContainsString('коммерческое предложение', \App\Services\Bot\BotRequestNotifier::text($r, \App\Enums\RequestStatus::Quoted));
        $this->assertStringContainsString('счёт', \App\Services\Bot\BotRequestNotifier::text($r, \App\Enums\RequestStatus::Invoiced));
        $this->assertNull(\App\Services\Bot\BotRequestNotifier::text($r, \App\Enums\RequestStatus::InProgress));
    }

    public function test_buttons_before_verification_lead_back_to_email(): void
    {
        $this->send('/start');
        $this->assertStringContainsString('рабочий e-mail', $this->send(callback: 'req'));
    }

    public function test_quantity_correction_replaces_line(): void
    {
        $chat = MessengerChat::create(['channel' => 'telegram', 'external_user_id' => '77', 'chat_id' => '77',
            'email' => 'a@b.ru', 'email_verified_at' => now()]);
        $this->send(callback: 'req');
        $this->send("M12345 2\nM23456 1, M34567 4");
        $this->send('M12345 5');
        $draft = (array) $chat->fresh()->stateGet('draft');
        $this->assertSame([['M12345', 5.0], ['M23456', 1.0], ['M34567', 4.0]], array_map(fn ($l) => [$l['sku'], (float) $l['qty']], $draft));
    }

    private function calendarTable(): void
    {
        Schema::create('calendar_gift_recipients', function (Blueprint $t) {
            $t->id();
            $t->string('campaign', 20);
            $t->unsignedBigInteger('messenger_chat_id')->nullable();
            $t->string('channel', 20);
            $t->string('external_user_id', 64);
            $t->string('contact_name');
            $t->string('company_name')->nullable();
            $t->string('phone')->nullable();
            $t->text('address')->nullable();
            $t->unsignedBigInteger('organization_id')->nullable();
            $t->string('status', 20)->default('new');
            $t->timestamp('consent_at')->nullable();
            $t->boolean('subscribed')->default(false);
            $t->timestamp('subscription_checked_at')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->text('note')->nullable();
            $t->string('delivery', 16)->nullable();
            $t->timestamp('cancelled_at')->nullable();
            $t->string('cancel_reason', 20)->nullable();
            $t->timestamps();
        });
        // Настоящая миграция учёта выдачи — поверх прежней таблицы.
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email');
            $t->string('password')->nullable();
            $t->timestamps();
        });
        Schema::create('app_settings', function (Blueprint $t) {
            $t->id();
            $t->string('key')->unique();
            $t->text('value')->nullable();
            $t->string('type', 16);
            $t->text('description')->nullable();
            $t->unsignedBigInteger('updated_by_user_id')->nullable();
            $t->timestamps();
        });
        (require database_path('migrations/2026_12_25_160000_add_handout_to_calendar_gift_recipients_table.php'))->up();
        (require database_path('migrations/2026_12_25_180000_add_code_sent_at_to_calendar_gift_recipients_table.php'))->up();
        (require database_path('migrations/2026_12_25_190000_create_calendar_gift_stock_moves_table.php'))->up();
        config(['services.calendar_gift.campaign' => '2027', 'services.calendar_gift.until' => null, 'services.calendar_gift.pickup_address' => 'Москва, ул. Бибиревская, д. 2']);
    }

    /** Записавшийся с чатом 77 и проверкой подписки. */
    private function calendarRecipient(array $with = [], ?bool $subscribed = true): \App\Models\CalendarGiftRecipient
    {
        $this->calendarTable();
        $checker = Mockery::mock(\App\Services\CalendarGift\ChannelSubscriptionChecker::class);
        $checker->shouldReceive('channelUrl')->andReturn('https://t.me/myzipru');
        $checker->shouldReceive('isSubscribed')->andReturnUsing(function () use (&$subscribed) {
            return $subscribed;
        });
        $this->app->instance(\App\Services\CalendarGift\ChannelSubscriptionChecker::class, $checker);
        $chat = MessengerChat::query()->create(['channel' => 'telegram', 'external_user_id' => '77', 'chat_id' => '77']);

        return \App\Models\CalendarGiftRecipient::query()->create($with + ['campaign' => '2027', 'channel' => 'telegram', 'external_user_id' => '77',
            'messenger_chat_id' => $chat->id, 'contact_name' => 'Иван Петров', 'company_name' => 'ООО «Лифт-Сервис»', 'phone' => '+79001234567',
            'subscribed' => true, 'delivery' => 'pickup']);
    }

    private function calendarStaff(): \App\Models\User
    {
        return \App\Models\User::query()->forceCreate(['name' => 'Анна Секретарь', 'email' => 'anna@example.ru', 'password' => 'x']);
    }

    /** @return list<string> */
    private function buttonData(): array
    {
        return collect($this->messenger->lastButtons())->flatten(1)->pluck('data')->filter()->values()->all();
    }

    public function test_calendar_pickup_notice_day_arrival_and_code(): void
    {
        $this->travelTo('2026-12-25 10:00:00'); // пятница
        $r = $this->calendarRecipient();
        $handout = app(\App\Services\CalendarGift\CalendarHandout::class);
        \Illuminate\Support\Facades\Queue::fake();
        $staff = $this->calendarStaff();
        $this->assertSame(1, $handout->start('pickup', $staff));
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\CalendarGift\SendCalendarGiftNoticeJob::class, 1);
        (new \App\Jobs\CalendarGift\SendCalendarGiftNoticeJob($r->id))->handle($handout);
        $this->assertStringContainsString('готов к выдаче', $this->messenger->sent[0]['html']);
        // Сегодня, понедельник, вторник, среда; 31.12 — нерабочий.
        $this->assertSame(['cal_day:2026-12-25', 'cal_day:2026-12-28', 'cal_day:2026-12-29', 'cal_day:2026-12-30', 'cal_day_other', 'cal_here'], $this->buttonData());
        $this->assertNotNull($r->fresh()->notified_at);
        // Второй раз тому же не пишем.
        (new \App\Jobs\CalendarGift\SendCalendarGiftNoticeJob($r->id))->handle($handout);
        $this->assertCount(1, $this->messenger->sent);

        // День кнопкой — код; выходной — просим другой.
        $this->assertStringContainsString('понедельник, 28 декабря', $this->send(callback: 'cal_day:2026-12-28'));
        $code = $r->fresh()->pickup_code;
        $this->assertMatchesRegularExpression('/^\d{4}$/', $code);
        $this->assertSame('2026-12-28', $r->fresh()->pickup_date->toDateString());
        $this->assertStringContainsString('Напишите день', $this->send(callback: 'cal_day_other'));
        $this->assertStringContainsString('офис не работает', $this->send('27.12'));
        $this->assertStringContainsString('30 декабря', $this->send('приеду 30 декабря'));
        $this->assertSame('2026-12-30', $r->fresh()->pickup_date->toDateString());

        // В день забора — словами, вне вопроса.
        $this->travelTo('2026-12-30 11:00:00');
        $this->assertStringContainsString('сегодня, 30 декабря', $this->send('Заберу сегодня'));
        $here = $this->send('Я приехал');
        $this->assertStringContainsString($code, $here);
        $this->assertTrue($r->fresh()->isHere());
        // Записан и пишет про календарь — его код, а не «запишитесь».
        $this->assertStringContainsString($code, $this->send('где мой календарь?'));

        // Выдали: сообщение в бот, второй раз — нельзя, бот второй раз не записывает.
        $gifts = app(\App\Services\CalendarGift\CalendarGiftService::class);
        $this->messenger->sent = [];
        $this->assertTrue($gifts->issue($r->fresh(), $staff, 2));
        $this->assertStringContainsString('выдан', $this->messenger->sent[0]['html']);
        $this->assertSame(['sent', 2, $staff->id], [$r->fresh()->status, $r->fresh()->quantity, $r->fresh()->issued_by_user_id]);
        $this->assertNull($gifts->issue($r->fresh(), $staff));
        $this->assertStringContainsString('вы уже получили', $this->send(callback: 'cal_start'));
        $this->assertStringContainsString('вы уже получили', $this->send(callback: 'cal_edit'));
        $this->assertStringContainsString('вы уже получили', $this->send(callback: 'cal_here'));
        $this->assertSame('sent', $r->fresh()->status);
    }

    /** Кнопки в строке списка: сообщить одному и отправить код — до общей рассылки. */
    public function test_calendar_notice_and_code_are_sent_to_one_person(): void
    {
        $this->travelTo('2026-12-25 10:00:00');
        $r = $this->calendarRecipient();
        $handout = app(\App\Services\CalendarGift\CalendarHandout::class);
        // Раздача не началась — «приехал» бот ещё не разбирает; написали лично — разбирает.
        $this->assertFalse($handout->startedFor($r));
        $this->assertTrue($handout->notify($r));
        $this->assertStringContainsString('пришлём код', $this->messenger->sent[0]['html']);
        $this->assertTrue($handout->startedFor($r));
        $this->assertFalse($handout->started('pickup'));
        $this->assertSame(0, $handout->toNotify('pickup')->count());

        // Код без выбранного дня: код, адрес и вопрос о дне; день словом понимаем, код прежний.
        $this->messenger->sent = [];
        $this->assertTrue($handout->sendCode($r->fresh()));
        $code = $r->fresh()->pickup_code;
        $this->assertMatchesRegularExpression('/^\d{4}$/', $code);
        $this->assertStringContainsString('<b>'.$code.'</b>', $this->messenger->sent[0]['html']);
        $this->assertStringContainsString('Когда вас ждать', $this->messenger->sent[0]['html']);
        $this->assertContains('cal_here', $this->buttonData());
        $this->assertNotNull($r->fresh()->code_sent_at);
        $this->assertStringContainsString($code, $this->send('28.12'));

        // День есть — не спрашиваем снова ни в коде, ни в сообщении о готовности.
        foreach (['sendCode', 'notify'] as $method) {
            $this->messenger->sent = [];
            $this->assertTrue($handout->{$method}($r->fresh()));
            $this->assertStringContainsString('понедельник, 28 декабря', $this->messenger->sent[0]['html']);
            $this->assertStringContainsString($code, $this->messenger->sent[0]['html']);
            $this->assertStringNotContainsString('Когда вас ждать', $this->messenger->sent[0]['html']);
        }
        // Приехал — только код.
        $this->send('Я приехал');
        $this->messenger->sent = [];
        $handout->sendCode($r->fresh());
        $this->assertStringNotContainsString('Адрес', $this->messenger->sent[0]['html']);

        // Не дошло: код остаётся, видно, что надо звонить.
        $this->chat()->forceFill(['blocked_at' => now()])->save();
        $this->assertFalse($handout->sendCode($r->fresh()));
        $this->assertNotNull($r->fresh()->notice_failed_at);
        $this->assertSame($code, $r->fresh()->pickup_code);
    }

    public function test_calendar_switched_to_pickup_before_the_handout_still_gets_the_notice(): void
    {
        $this->travelTo('2026-12-25 10:00:00');
        $r = $this->calendarRecipient(['delivery' => 'with_order']);
        $handout = app(\App\Services\CalendarGift\CalendarHandout::class);
        $handout->notify($r);
        $this->assertStringContainsString('самовывоз', $this->send(callback: 'cal_dlv_pickup'));
        $this->assertSame('pickup', $r->fresh()->delivery);
        $this->assertSame(1, $handout->toNotify('pickup')->count());
    }

    public function test_calendar_notice_does_not_capture_other_messages(): void
    {
        $this->travelTo('2026-12-25 10:00:00');
        $r = $this->calendarRecipient();
        $handout = app(\App\Services\CalendarGift\CalendarHandout::class);
        $handout->notify($r);
        $this->assertSame('cal_day', $this->chat()->stateGet('awaiting'));
        // Вопрос о цене — обычным путём (подтверждение e-mail), а не «напишите день».
        $this->assertStringContainsString('e-mail', $this->send('Нужна цена на ролик 5 шт'));
        $this->assertSame('email', $this->chat()->stateGet('awaiting'));
        // Чат занят своим шагом — вопрос приходит, шаг не сбивается; «бот отключён» — отметка для звонка.
        $handout->notify($r->fresh());
        $this->assertSame('email', $this->chat()->stateGet('awaiting'));
        // Регистрация брошена давно — день, написанный текстом, понимаем.
        $this->travelTo('2026-12-25 13:00:00');
        $handout->notify($r->fresh());
        $this->assertStringContainsString('28 декабря', $this->send('28.12'));
        $this->messenger->blocked = true;
        $this->assertFalse($handout->notify($r->fresh()));
        $this->assertNotNull($r->fresh()->notice_failed_at);
    }

    public function test_calendar_with_order_asks_the_invoice_and_can_switch_to_pickup(): void
    {
        $this->travelTo('2026-12-25 10:00:00');
        $r = $this->calendarRecipient(['delivery' => 'with_order']);
        $handout = app(\App\Services\CalendarGift\CalendarHandout::class);
        \Illuminate\Support\Facades\Queue::fake();
        $staff = $this->calendarStaff();
        $handout->start('with_order', $staff);
        $handout->notify($r);
        $this->assertStringContainsString('номер счёта', $this->messenger->sent[0]['html']);
        $this->assertStringContainsString('счёт № 13825', $this->send('счёт 13825 от 24.12'));
        $this->assertSame('13825', $r->fresh()->invoice_number);
        $this->assertStringContainsString('Напишите номер', $this->send(callback: 'cal_inv_ask'));
        $this->assertStringContainsString('цифрами', $this->send('не знаю'));
        $this->assertStringContainsString('13826', $this->send('13826'));
        $this->assertStringContainsString('календарь за вами', $this->send(callback: 'cal_inv_none'));

        // Передумал — самовывоз: счёт снят; раздача самовывоза ещё не началась — без дня.
        $this->assertStringContainsString('самовывоз', $this->send(callback: 'cal_dlv_pickup'));
        $this->assertSame(['pickup', null], [$r->fresh()->delivery, $r->fresh()->invoice_number]);

        // На складе — способ и счёт уже не меняются, второй в офисе не выдаём.
        $r->fresh()->forceFill(['delivery' => 'with_order', 'invoice_number' => '13826', 'warehouse_told_at' => now()])->save();
        foreach (['cal_dlv_pickup', 'cal_inv:999', 'cal_here'] as $data) {
            $this->assertStringContainsString('уже передали на склад', $this->send(callback: $data));
        }
        $this->assertSame(['with_order', '13826', null], [$r->fresh()->delivery, $r->fresh()->invoice_number, $r->fresh()->pickup_code]);
    }

    public function test_calendar_registration_in_the_office_gives_the_code_at_once(): void
    {
        $this->travelTo('2026-12-25 10:00:00');
        $subscribed = false;
        $this->calendarTable();
        $checker = Mockery::mock(\App\Services\CalendarGift\ChannelSubscriptionChecker::class);
        $checker->shouldReceive('channelUrl')->andReturn('https://t.me/myzipru');
        $checker->shouldReceive('isSubscribed')->andReturnUsing(function () use (&$subscribed) {
            return $subscribed;
        });
        $this->app->instance(\App\Services\CalendarGift\ChannelSubscriptionChecker::class, $checker);
        $office = function () {
            $this->messenger->sent = [];
            app(BotConversationService::class)->handle(new BotUpdate(MessengerChannel::Telegram, (string) ++$this->updateNo, '77', '77', 'ivan', 'Иван', null,
                text: '/start calendar_office', isStart: true));

            return implode("\n", array_column($this->messenger->sent, 'html'));
        };
        $this->assertStringContainsString('календарь выдадут сразу', $office());
        $this->assertStringContainsString('не вижу вашей подписки', $this->send(callback: 'cal_check'));
        $subscribed = true;
        $this->send(callback: 'cal_check');
        $this->send(callback: 'cal_consent');
        $this->send('Иван Петров');
        $this->send('ООО «Лифт-Сервис»');
        // Способ получения не спрашиваем.
        $this->assertStringContainsString('Проверьте', $this->send(phone: '+79001234567'));
        $done = $this->send(callback: 'cal_ok');
        $r = \App\Models\CalendarGiftRecipient::query()->sole();
        $this->assertStringContainsString((string) $r->pickup_code, $done);
        $this->assertSame(['pickup', true], [$r->delivery, $r->isHere()]);

        // Записанный раньше «с заказом» приехал сам: тот же код с плаката; отписался — сначала подписка.
        $r->forceFill(['delivery' => 'with_order', 'invoice_number' => '13825', 'arrived_at' => null, 'pickup_date' => null])->save();
        $subscribed = false;
        $this->assertStringContainsString('подписчикам канала', $office());
        $subscribed = true;
        $this->assertStringContainsString((string) $r->pickup_code, $this->send(callback: 'cal_here'));
        $this->assertSame(['pickup', null], [$r->fresh()->delivery, $r->fresh()->invoice_number]);
    }

    public function test_calendar_gift_recipient_who_unsubscribed_is_cancelled_and_told_by_the_bot(): void
    {
        // Решение заказчика 03.12.2026: записался и отписался от канала — заявка отменена, бот пишет получателю.
        $this->calendarTable();
        $this->send('/start');
        $chat = $this->chat();
        $make = fn (string $user, string $status, ?int $chatId = null) => \App\Models\CalendarGiftRecipient::query()->create([
            'campaign' => '2027', 'channel' => 'telegram', 'external_user_id' => $user, 'messenger_chat_id' => $chatId,
            'contact_name' => 'Получатель '.$user, 'phone' => '+79001234567', 'status' => $status, 'subscribed' => true, 'delivery' => 'pickup',
        ]);
        $left = $make('77', 'new', $chat->id);
        $alreadySent = $make('88', 'sent');
        $glitch = $make('99', 'new');

        $subscribed = ['77' => [false, false], '88' => [false], '99' => [false, true]];
        $checker = Mockery::mock(\App\Services\CalendarGift\ChannelSubscriptionChecker::class);
        $checker->shouldReceive('channelUrl')->andReturn('https://t.me/myzipru');
        $checker->shouldReceive('isSubscribed')->andReturnUsing(function ($channel, $userId) use (&$subscribed) {
            return array_shift($subscribed[$userId]) ?? true;
        });
        $this->app->instance(\App\Services\CalendarGift\ChannelSubscriptionChecker::class, $checker);
        $this->messenger->sent = [];

        (new \App\Jobs\CalendarGift\RecheckCalendarGiftSubscriptionsJob('2027'))
            ->handle($checker, app(\App\Services\CalendarGift\CalendarGiftService::class));

        $left->refresh();
        $this->assertSame(['cancelled', 'unsubscribed', false], [$left->status, $left->cancel_reason, $left->subscribed]);
        $this->assertNotNull($left->cancelled_at);
        $this->assertCount(1, $this->messenger->sent);
        $this->assertStringContainsString('заявка на календарь MyZip 2027 отменена', $this->messenger->sent[0]['html']);
        $buttons = collect($this->messenger->sent[0]['buttons'])->flatten(1);
        $this->assertTrue($buttons->contains(fn ($b) => ($b['url'] ?? null) === 'https://t.me/myzipru'));
        $this->assertTrue($buttons->contains(fn ($b) => ($b['data'] ?? null) === 'cal_start'));
        $this->assertTrue(\App\Models\MessengerMessage::query()->where('messenger_chat_id', $chat->id)->where('text', 'like', '%отменена%')->exists());
        // Календарь уже передан — только отметка; разовое «нет» площадки заявку не снимает.
        $this->assertSame(['sent', false, null], [$alreadySent->fresh()->status, $alreadySent->fresh()->subscribed, $alreadySent->fresh()->cancel_reason]);
        $this->assertSame(['new', true], [$glitch->fresh()->status, $glitch->fresh()->subscribed]);

        // Подписался снова и записался — заявка снова в силе, отметка отмены снята.
        $subscribed['77'] = [true, true, true];
        $this->assertStringContainsString('Фирменный календарь', $this->send(callback: 'cal_start'));
        $this->send(callback: 'cal_check');
        $this->send(callback: 'cal_consent');
        $this->send('Иван Петров');
        $this->send('ООО «Лифт-Сервис»');
        $this->send(phone: '+79001234567');
        $this->send(callback: 'cal_dlv_pickup');
        $this->send(callback: 'cal_ok');
        $left->refresh();
        $this->assertSame(['new', null, null], [$left->status, $left->cancel_reason, $left->cancelled_at]);
    }

    public function test_calendar_written_as_text_is_offered_the_calendar_not_a_parts_request(): void
    {
        // MZ2026-04238 (04.12.2026): «хотелось бы оставить заявку на календари» по обычной ссылке стало заявкой на запчасти.
        $this->calendarTable();
        $checker = Mockery::mock(\App\Services\CalendarGift\ChannelSubscriptionChecker::class);
        $checker->shouldReceive('channelUrl')->andReturn('https://t.me/myzipru');
        $this->app->instance(\App\Services\CalendarGift\ChannelSubscriptionChecker::class, $checker);

        // Приветствие по обычной ссылке — с кнопкой календаря.
        $this->send('/start');
        $this->assertTrue(collect($this->messenger->sent[0]['buttons'])->flatten(1)->contains(fn ($b) => ($b['data'] ?? null) === 'cal_start'));

        // До подтверждения e-mail текст про календарь — не «не похоже на e-mail», а вопрос.
        $asked = $this->send('Добрый день. Хотелось бы оставить заявку на календари 2027год');
        $this->assertStringContainsString('фирменный календарь MyZip 2027', $asked);
        $this->assertStringNotContainsString('Не похоже на e-mail', $asked);
        $buttons = collect($this->messenger->lastButtons())->flatten(1);
        $this->assertTrue($buttons->contains(fn ($b) => ($b['data'] ?? null) === 'cal_start'));
        $this->assertTrue($buttons->contains(fn ($b) => ($b['data'] ?? null) === 'notcal'));
        $this->assertStringContainsString('Фирменный календарь', $this->send(callback: 'cal_start'));

        // «Нет, это заявка» — обычным путём (до подтверждения — e-mail), сутки не переспрашиваем.
        $this->send('календарь');
        $this->assertStringContainsString('e-mail', $this->send(callback: 'notcal'));
        $this->assertStringNotContainsString('фирменный календарь', $this->send('ещё про календарь'));
        $this->assertSame(0, \App\Models\Request::query()->count());
    }

    public function test_calendar_in_the_request_draft_and_delivery_written_as_text(): void
    {
        // MZ2026-04470 (07.12.2026): «Заявка» → «Календарь 2027» → «Отправить» — заявка на запчасти, в список не попал.
        // MZ2026-04390 (04.12.2026): на «Как вам удобнее получить» написал «По почте» — бот не понял, запись пропала.
        $this->calendarTable();
        $checker = Mockery::mock(\App\Services\CalendarGift\ChannelSubscriptionChecker::class);
        $checker->shouldReceive('channelUrl')->andReturn('https://t.me/myzipru');
        $checker->shouldReceive('isSubscribed')->andReturn(true);
        $this->app->instance(\App\Services\CalendarGift\ChannelSubscriptionChecker::class, $checker);
        $requests = Mockery::mock(BotRequestService::class);
        $requests->shouldReceive('submit')->never();
        $this->app->instance(BotRequestService::class, $requests);
        MessengerChat::create(['channel' => 'telegram', 'external_user_id' => '77', 'chat_id' => '77', 'email' => 'a@b.ru', 'email_verified_at' => now()]);

        $this->send(callback: 'req');
        $this->assertStringContainsString('фирменный календарь MyZip 2027', $this->send('Календарь 2027'));
        $this->assertSame([], (array) $this->chat()->stateGet('draft', []));
        $this->send(callback: 'cal_start');
        $this->send(callback: 'cal_check');
        $this->send(callback: 'cal_consent');
        $this->send('Олег Иванов');
        $this->send('ООО «Эрфольг Плюс»');
        $this->assertStringContainsString('Как вам удобнее', $this->send('89283641166'));
        // Почтой не отправляем — снова два способа кнопками, ответ ждём дальше.
        $this->assertStringContainsString('Отдельно календарь не отправляем', $this->send('По почте'));
        $this->assertTrue(collect($this->messenger->lastButtons())->flatten(1)->contains(fn ($b) => ($b['data'] ?? null) === 'cal_dlv_order'));
        $this->assertStringContainsString('с очередным заказом', $this->send('Положите в заказ'));
        $this->assertStringContainsString('Готово', $this->send(callback: 'cal_ok'));
        $this->assertSame(['Олег Иванов', 'with_order'], [\App\Models\CalendarGiftRecipient::query()->sole()->contact_name, \App\Models\CalendarGiftRecipient::query()->sole()->delivery]);

        // «Нет, это заявка на запчасти» из черновика — текст в черновик.
        $this->send(callback: 'req');
        $this->send('Ролик для календаря работ');
        $this->send(callback: 'notcal');
        $this->assertSame(['Ролик для календаря работ'], array_column((array) $this->chat()->stateGet('draft', []), 'text'));

        $this->assertSame('pickup', \App\Services\CalendarGift\CalendarGiftFlow::deliveryFromText('Заберу из офиса'));
        $this->assertNull(\App\Services\CalendarGift\CalendarGiftFlow::deliveryFromText('Курьером'));
    }

    public function test_calendar_gift_checks_the_subscription_and_takes_the_name_company_and_contact(): void
    {
        // Календарь в подарок подписчикам канала (18.11.2026): ?start=calendar, проверка подписки, анкета, список.
        // Бот спрашивает ФИО, организацию, контакт и способ получения: самовывоз или с очередным заказом (30.11.2026).
        $this->calendarTable();
        $subscribed = false;
        $checker = Mockery::mock(\App\Services\CalendarGift\ChannelSubscriptionChecker::class);
        $checker->shouldReceive('channelUrl')->andReturn('https://t.me/myzipru');
        $checker->shouldReceive('isSubscribed')->andReturnUsing(function ($channel, $userId) use (&$subscribed) {
            $this->assertSame('77', $userId);

            return $subscribed;
        });
        $this->app->instance(\App\Services\CalendarGift\ChannelSubscriptionChecker::class, $checker);
        $start = function () {
            $this->messenger->sent = [];
            app(BotConversationService::class)->handle(new BotUpdate(MessengerChannel::Telegram, (string) ++$this->updateNo, '77', '77', 'ivan', 'Иван', null,
                text: '/start calendar', isStart: true));

            return implode("\n---\n", array_column($this->messenger->sent, 'html'));
        };

        $intro = $start();
        $this->assertStringContainsString('Фирменный календарь MyZip 2027', $intro);
        $this->assertStringNotContainsString('e-mail', $intro);
        $this->assertTrue(collect($this->messenger->lastButtons())->flatten(1)->contains(fn ($b) => ($b['url'] ?? null) === 'https://t.me/myzipru'));

        $this->assertStringContainsString('не вижу вашей подписки', $this->send(callback: 'cal_check'));
        $subscribed = true;
        $this->assertStringContainsString('Согласен', $this->send(callback: 'cal_check'));
        $this->assertStringContainsString('ФИО', $this->send(callback: 'cal_consent'));
        // Артикул или e-mail в ответе — это ответ анкеты, а не цена и не подтверждение почты.
        $this->assertStringContainsString('Организация', $this->send('Иван Петров'));
        $this->assertStringContainsString('Телефон или e-mail', $this->send('ООО «Лифт-Сервис»'));
        $this->assertStringContainsString('Напишите телефон', $this->send('123'));
        $this->assertStringContainsString('Как вам удобнее получить календарь', $this->send(phone: '+79001234567'));
        $this->assertTrue(collect($this->messenger->lastButtons())->flatten(1)->contains(fn ($b) => ($b['data'] ?? null) === 'cal_dlv_pickup'));
        // Без выбора способа запись не сохраняется.
        $this->assertStringContainsString('Как вам удобнее', $this->send(callback: 'cal_ok'));
        $summary = html_entity_decode($this->send(callback: 'cal_dlv_pickup'));
        $this->assertStringContainsString('ООО «Лифт-Сервис»', $summary);
        $this->assertStringContainsString('самовывоз', $summary);
        $this->assertStringNotContainsString('📍', $summary);
        $done = html_entity_decode($this->send(callback: 'cal_ok'));
        $this->assertStringContainsString('Готово', $done);
        $this->assertStringContainsString('Бибиревская', $done);

        $r = \App\Models\CalendarGiftRecipient::query()->sole();
        $this->assertSame(['Иван Петров', 'ООО «Лифт-Сервис»', '+79001234567', null, 'new', true, 'pickup'],
            [$r->contact_name, $r->company_name, $r->phone, $r->address, $r->status, $r->subscribed, $r->delivery]);
        $this->assertNotNull($r->consent_at);
        $this->assertFalse($this->chat()->isVerified());

        // Повторный вход — «вы уже в списке», вторую запись не заводим; способ можно сменить.
        $again = html_entity_decode($start());
        $this->assertStringContainsString('уже в списке', $again);
        $this->assertStringContainsString('самовывоз', $again);
        $this->assertSame(1, \App\Models\CalendarGiftRecipient::query()->count());
        $this->send(callback: 'cal_dlv');
        $this->assertStringContainsString('очередной заказ', $this->send(callback: 'cal_dlv_order'));
        $this->assertSame('with_order', $r->fresh()->delivery);

        // Записавшийся до выбора способа — при заходе бот спрашивает способ.
        $r->forceFill(['delivery' => null])->save();
        $this->assertStringContainsString('Как вам удобнее получить календарь', $start());
    }
}

class FakeBotMessenger implements BotMessenger
{
    /** @var list<array{chat: string, html: string, buttons: array}> */
    public array $sent = [];

    public function sendText(string $chatId, string $html, array $buttons = []): bool
    {
        $this->sent[] = ['chat' => $chatId, 'html' => $html, 'buttons' => $buttons];

        return ! $this->blocked;
    }

    public function lastButtons(): array
    {
        return end($this->sent)['buttons'] ?? [];
    }

    /** @var list<array{chat: string, filename: string, caption: ?string}> */
    public array $documents = [];

    public function sendDocument(string $chatId, string $bytes, string $filename, ?string $captionHtml = null): bool
    {
        $this->documents[] = ['chat' => $chatId, 'filename' => $filename, 'caption' => $captionHtml];

        return true;
    }

    public function downloadFile(array $file): ?array
    {
        return ['bytes' => 'BYTES-'.$file['ref'], 'name' => $file['name'] ?? 'photo.jpg', 'mime' => $file['mime'] ?? 'image/jpeg'];
    }

    public function answerCallback(string $callbackId, ?string $notice = null): void {}

    public bool $blocked = false;

    public function lastSendBlocked(): bool
    {
        return $this->blocked;
    }

    public function me(): array
    {
        return ['ok' => true, 'username' => 'test_bot', 'message' => 'ok'];
    }

    public function connect(string $url, string $secret): array
    {
        return ['ok' => true, 'message' => 'ok'];
    }

    public function disconnect(string $url): array
    {
        return ['ok' => true, 'message' => 'ok'];
    }
}
