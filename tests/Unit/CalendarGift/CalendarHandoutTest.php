<?php

namespace Tests\Unit\CalendarGift;

use App\Livewire\CalendarGift\Issue;
use App\Livewire\CalendarGift\Orders;
use App\Livewire\CalendarGift\Pickup;
use App\Livewire\CalendarGift\Recipients;
use App\Livewire\CalendarGift\Stock;
use App\Livewire\CalendarGift\Tabs;
use App\Models\CalendarGiftRecipient;
use App\Models\User;
use App\Services\Bot\BotMessengers;
use App\Services\CalendarGift\CalendarAnswerParser;
use App\Services\CalendarGift\CalendarGiftService;
use App\Services\CalendarGift\CalendarInvoiceMatcher;
use App\Services\CalendarGift\CalendarStock;
use App\Services\CalendarGift\CalendarWarehouse;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/** Учёт выдачи календарей (25.12.2026): разбор ответов, счета и список склада, выдача по коду и без списка. БД — SQLite. */
class CalendarHandoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.cal_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'cal_test',
            'services.calendar_gift.campaign' => '2027',
        ]);
        $this->travelTo('2026-12-25 10:00:00');
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->nullable();
            $t->timestamps();
        });
        Schema::create('organizations', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('inn')->nullable();
            $t->string('pricing_mode')->nullable();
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
        Schema::create('messenger_chats', function (Blueprint $t) {
            $t->id();
            $t->string('channel', 16);
            $t->string('external_user_id', 64);
            $t->string('chat_id', 64);
            $t->string('email')->nullable();
            $t->timestamp('email_verified_at')->nullable();
            $t->text('state')->nullable();
            $t->timestamp('blocked_at')->nullable();
            $t->timestamps();
        });
        Schema::create('requests', function (Blueprint $t) {
            $t->id();
            $t->string('internal_code')->nullable();
            foreach (['client_name', 'client_company', 'client_email', 'client_phone'] as $c) {
                $t->string($c)->nullable();
            }
            $t->unsignedBigInteger('organization_id')->nullable();
            $t->timestamps();
        });
        Schema::create('invoices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('request_id')->nullable();
            $t->string('invoice_number');
            $t->string('status');
            $t->timestamp('issued_at');
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('calendar_gift_recipients', function (Blueprint $t) {
            $t->id();
            $t->string('campaign', 20);
            $t->unsignedBigInteger('messenger_chat_id')->nullable();
            $t->string('channel', 20);
            $t->string('external_user_id', 64);
            $t->string('contact_name');
            foreach (['company_name', 'phone', 'address', 'note'] as $c) {
                $t->string($c)->nullable();
            }
            $t->unsignedBigInteger('organization_id')->nullable();
            $t->string('status', 20)->default('new');
            $t->boolean('subscribed')->default(false);
            foreach (['consent_at', 'subscription_checked_at', 'sent_at', 'cancelled_at'] as $c) {
                $t->timestamp($c)->nullable();
            }
            $t->string('delivery', 16)->nullable();
            $t->string('cancel_reason', 20)->nullable();
            $t->timestamps();
        });
        (require database_path('migrations/2026_12_25_160000_add_handout_to_calendar_gift_recipients_table.php'))->up();
        (require database_path('migrations/2026_12_25_180000_add_code_sent_at_to_calendar_gift_recipients_table.php'))->up();
        (require database_path('migrations/2026_12_25_190000_create_calendar_gift_stock_moves_table.php'))->up();
        $messengers = Mockery::mock(BotMessengers::class);
        $messengers->shouldReceive('for')->andReturn(null);
        $this->app->instance(BotMessengers::class, $messengers);
    }

    private function staff(array $roles = ['manager']): User
    {
        $u = new class extends User
        {
            public array $testRoles = [];

            protected $table = 'users';

            public function hasAnyRole(...$roles): bool
            {
                return array_intersect($this->testRoles, collect($roles)->flatten()->all()) !== [];
            }
        };
        $u->forceFill(['name' => 'Анна', 'email' => 'anna@example.ru'])->save();
        $u->testRoles = $roles;

        return $u;
    }

    private function recipient(array $with = []): CalendarGiftRecipient
    {
        static $n = 100;

        return CalendarGiftRecipient::query()->create($with + ['campaign' => '2027', 'channel' => 'max', 'external_user_id' => (string) ++$n,
            'contact_name' => 'Получатель '.$n, 'company_name' => 'ООО Компания '.$n, 'phone' => '+7900000'.$n, 'delivery' => 'with_order', 'subscribed' => true]);
    }

    private function invoice(string $number, array $request = [], string $status = 'paid', string $at = '2026-12-24'): void
    {
        $id = DB::table('requests')->insertGetId($request);
        DB::table('invoices')->insert(['request_id' => $id, 'invoice_number' => $number, 'status' => $status, 'issued_at' => $at.' 10:00:00', 'expires_at' => '2027-01-15 00:00:00']);
    }

    public function test_answers_day_arrival_and_invoice_number(): void
    {
        $today = CarbonImmutable::parse('2026-12-25'); // пятница
        foreach (['сегодня' => '2026-12-25', 'Завтра заеду' => '2026-12-26', 'послезавтра' => '2026-12-27', '28.12' => '2026-12-28', 'приеду 30 декабря' => '2026-12-30',
            '12 января' => '2027-01-12', '11.01.27' => '2027-01-11', 'в понедельник' => '2026-12-28', 'в пятницу' => '2027-01-01'] as $text => $day) {
            $this->assertSame($day, CalendarAnswerParser::day($text, $today)?->toDateString(), $text);
        }
        foreach (['Нужна цена на ролик 5 шт', '24.12.2026', '32.12', '20.06', 'через 2-3 дня', '+7 900 123-45-67'] as $text) {
            $this->assertNull(CalendarAnswerParser::day($text, $today), $text);
        }
        foreach (['Я приехал' => true, 'уже на месте' => true, 'Я здесь' => true, 'мы подъехали' => true, 'ещё не приехал' => false, 'когда можно приехать?' => false, 'на местер' => false] as $text => $yes) {
            $this->assertSame($yes, CalendarAnswerParser::arrived($text), $text);
        }
        foreach (['13825' => '13825', 'счёт 13825 от 24.12.2026' => '13825', 'Счет №13825' => '13825', '№ 9955' => '9955', '13825 от 24.12' => '13825'] as $text => $number) {
            $this->assertSame((string) $number, CalendarAnswerParser::invoiceNumber((string) $text), (string) $text);
        }
        foreach (['M12345', 'счёт на M27099', '89001234567', 'пришлите счёт', 'нужно 5000 шт', 'счёт на 5 шт'] as $text) {
            $this->assertNull(CalendarAnswerParser::invoiceNumber($text), $text);
        }
    }

    public function test_warehouse_list_is_read_as_it_is_written(): void
    {
        $this->assertSame([13825 => 2, 13826 => 1, 13827 => 3, 13828 => 1, 13829 => 1, 9955 => 5],
            CalendarWarehouse::parse("13825 — 2 шт\nсчёт №13826 от 24.12.2026\n1) 13827 ООО Лифт-24 3\n13828, 13829; 09955\t4\n9955\nитого 5"));
        $this->assertSame([], CalendarWarehouse::parse('М12345, сегодня ничего'));
    }

    public function test_invoices_are_suggested_by_contact_first_then_by_company_name(): void
    {
        $byMail = $this->recipient(['phone' => 'Ivan@Example.ru', 'company_name' => 'Лифт сервис']);
        $byPhone = $this->recipient(['phone' => '8 (900) 111-22-33']);
        $byName = $this->recipient(['company_name' => 'общество с ограниченной ответственностью «ЛИФТ-СЕРВИС»']);
        $none = $this->recipient();
        $org = DB::table('organizations')->insertGetId(['name' => 'ООО "Лифт Сервис"']);
        $this->invoice('13820', ['organization_id' => $org, 'client_email' => 'other@example.ru']);
        $this->invoice('13821', ['client_email' => 'ivan@example.ru'], at: '2026-12-20');
        $this->invoice('13822', ['client_phone' => '+7 900 111 22 33'], 'pending');
        $this->invoice('13823', ['client_email' => 'ivan@example.ru'], 'cancelled');
        $this->invoice('13824', ['client_email' => 'ivan@example.ru'], at: '2026-09-01');

        $found = collect(app(CalendarInvoiceMatcher::class)->suggest(CalendarGiftRecipient::query()->with('chat')->get()))
            ->map(fn ($l) => array_map(fn ($s) => $s['invoice']->invoice_number.($s['sure'] ? '!' : '?'), $l))->all();
        $this->assertSame([$byMail->id => ['13821!', '13820?'], $byPhone->id => ['13822!'], $byName->id => ['13820?']], $found);
        $this->assertArrayNotHasKey($none->id, $found);
    }

    public function test_warehouse_list_closes_the_records_and_writes_down_the_rest(): void
    {
        $staff = $this->staff();
        $a = $this->recipient(['invoice_number' => '13825']);
        $b = $this->recipient(['invoice_number' => '13825']);
        $big = $this->recipient(['invoice_number' => '13826', 'quantity' => 3]);
        $bigToo = $this->recipient(['invoice_number' => '13826']);
        $short1 = $this->recipient(['invoice_number' => '13827']);
        $short2 = $this->recipient(['invoice_number' => '13827']);
        $guess = $this->recipient(['phone' => 'petr@example.ru']);
        $this->invoice('13828', ['client_email' => 'petr@example.ru']);
        $this->invoice('13829', ['client_email' => 'new@example.ru', 'client_name' => 'Новый', 'client_company' => 'ООО Новый лифт']);

        $w = app(CalendarWarehouse::class);
        $this->assertStringContainsString('Счёт № 13826 — 4 шт.', CalendarWarehouse::text($w->toTell()));
        $this->assertSame(1, $w->markTold([$a->id, $guess->id], $staff));
        $this->assertNotNull($a->fresh()->warehouse_told_at);
        $this->assertFalse(app(CalendarGiftService::class)->setInvoice($a->fresh(), '1'));

        $list = "13825 2\n13826 4\n13827\n13828\n13829 2\n77777";
        $r = $w->apply($list, [], $staff);
        $this->assertSame(['issued' => 8, 'outside' => 2, 'skipped' => ['77777']], $r);
        $this->assertSame([1, 1, 3, 1], [$a->fresh()->quantity, $b->fresh()->quantity, $big->fresh()->quantity, $bigToo->fresh()->quantity]);
        $this->assertSame(['sent', 'new'], [$short1->fresh()->status, $short2->fresh()->status]);
        $this->assertSame(['sent', '13828'], [$guess->fresh()->status, $guess->fresh()->invoice_number]);
        $outside = CalendarGiftRecipient::query()->where('source', 'warehouse')->sole();
        $this->assertSame(['ООО Новый лифт', '13829', 2, 'sent', null], [$outside->company_name, $outside->invoice_number, $outside->quantity, $outside->status, $outside->channel]);

        // Тот же список второй раз — ничего не добавляет, кроме ждавшего по 13827.
        $this->assertSame(['issued' => 1, 'outside' => 0, 'skipped' => ['13825', '13826', '13828', '13829', '77777']], $w->apply($list, [], $staff));
    }

    public function test_issue_screen_finds_by_code_and_gives_without_a_list(): void
    {
        $r = $this->recipient(['delivery' => 'pickup', 'pickup_code' => '4821', 'contact_name' => 'Иван Петров', 'company_name' => 'ООО Метеор Лифт', 'phone' => '+7 (900) 123-45-67']);
        $mate = $this->recipient(['delivery' => 'pickup', 'contact_name' => 'Коллега Сидоров', 'company_name' => 'МЕТЕОР-ЛИФТ']);
        $this->recipient(['contact_name' => 'Чужой']);
        $this->actingAs($staff = $this->staff());

        Livewire::test(Issue::class)
            ->set('search', '4821')->assertSee('Иван Петров')->assertSee('Коллега Сидоров')->assertDontSee('Чужой')
            ->call('issue', $r->id)->assertSee('выдано 1 шт.')
            ->call('issue', $r->id)->assertSee('уже выдан 25.12.2026')
            ->set('search', '9001234567')->assertSee('Иван Петров')
            ->set('quantity.r'.$mate->id, 2)->call('issue', $mate->id);
        $this->assertSame(['sent', $staff->id], [$r->fresh()->status, $r->fresh()->issued_by_user_id]);
        $this->assertSame(2, $mate->fresh()->quantity);

        $org = DB::table('organizations')->insertGetId(['name' => 'ООО Подъём']);
        $c = Livewire::test(Issue::class)->set('giving', true)->call('give')->assertHasErrors(['company', 'contactName'])
            ->set('company', 'Метеор лифт')->assertSee('Уже в списке от этого клиента')
            ->call('pickOrganization', $org)->set('contactName', 'Пётр, главный инженер')->set('giveQuantity', 3)->set('comment', 'давний клиент')
            ->call('give')->assertHasNoErrors()->assertSee('записали выдачу, 3 шт.')->assertSet('giving', false);
        $given = CalendarGiftRecipient::query()->where('source', 'manager')->sole();
        $this->assertSame([$org, 'ООО Подъём', 3, 'sent', 'давний клиент', $staff->id, null],
            [$given->organization_id, $given->company_name, $given->quantity, $given->status, $given->note, $given->issued_by_user_id, $given->channel]);

        $c->set('giving', true)->set('company', 'Лифтёр')->set('contactName', 'Олег')->set('how', 'order')->call('give')->assertHasErrors('invoice')
            ->set('invoice', '13830')->call('give')->assertHasNoErrors();
        $this->assertSame(['new', 'with_order'], CalendarGiftRecipient::query()->where('invoice_number', '13830')->get(['status', 'delivery'])->map->only(['status', 'delivery'])->map(fn ($x) => array_values($x))->first());
    }

    public function test_other_tabs_open_and_only_the_secretary_and_heads_run_the_handout(): void
    {
        $this->recipient(['delivery' => 'pickup', 'messenger_chat_id' => null]);
        $late = $this->recipient(['delivery' => 'pickup', 'pickup_date' => '2026-12-24', 'pickup_code' => '1111']);
        $order = $this->recipient(['phone' => 'petr@example.ru']);
        $chat = DB::table('messenger_chats')->insertGetId(['channel' => 'max', 'external_user_id' => 'z', 'chat_id' => 'z']);
        $this->recipient(['delivery' => 'pickup', 'messenger_chat_id' => $chat]);
        $this->recipient(['messenger_chat_id' => $chat]);
        $this->invoice('13828', ['client_email' => 'petr@example.ru', 'client_company' => 'ООО Другой']);
        CalendarGiftRecipient::query()->create(['campaign' => '2027', 'source' => 'manager', 'contact_name' => 'Без бота', 'company_name' => 'X', 'status' => 'sent', 'sent_at' => now()]);

        $this->actingAs($this->staff());
        Livewire::test(Pickup::class)->assertSee('не приехал')->assertDontSee('Сообщить о готовности ·')->call('notify')->assertForbidden();
        Livewire::test(Pickup::class)->call('setDay', $late->id, '2026-12-28')->assertSee('код 1111');
        Livewire::test(Orders::class)->assertDontSee('Спросить номер счёта')->assertSee('13828')
            ->call('setInvoice', $order->id, 'счёт №13828')->assertSee('счёт выставлен: ООО Другой')->assertSee('оплачен')
            ->set('sentList', '13828 1')->call('check')->assertSee('Закроем')->call('applySent')->assertSee('по списку 1 шт.');
        $this->assertSame('sent', $order->fresh()->status);
        Livewire::test(Recipients::class)->call('setStatus', $late->id, 'sent')->assertForbidden();

        \Illuminate\Support\Facades\Queue::fake();
        $this->actingAs($this->staff(['secretary']));
        Livewire::test(Pickup::class)->assertSee('Сообщить о готовности · 1')->call('notify')->assertSee('Сообщаем о готовности: 1');
        Livewire::test(Orders::class)->assertSee('Спросить номер счёта · 1');

        $this->actingAs($this->staff(['procurement']));
        Livewire::test(Issue::class)->assertForbidden();
    }

    public function test_staff_write_to_one_person_from_the_pickup_list(): void
    {
        $chat = DB::table('messenger_chats')->insertGetId(['channel' => 'max', 'external_user_id' => 'z', 'chat_id' => 'z']);
        $r = $this->recipient(['delivery' => 'pickup', 'messenger_chat_id' => $chat]);
        $order = $this->recipient(['delivery' => 'with_order', 'messenger_chat_id' => $chat]);
        $sent = [];
        $gifts = Mockery::mock(CalendarGiftService::class);
        $gifts->shouldReceive('tell')->andReturnUsing(function ($r, $text) use (&$sent) {
            $sent[] = $text;

            return true;
        });
        $this->app->instance(CalendarGiftService::class, $gifts);

        $this->actingAs($this->staff()); // менеджер
        $page = Livewire::test(Pickup::class)->assertSee('Сообщить о готовности')->assertSee('Отправить код')
            ->call('notifyOne', $r->id)->assertSee('отправили сообщение о готовности')->assertSee('Сообщить ещё раз')
            ->call('sendCode', $r->id)->assertSee('отправили код')->assertSee('отправлен в 10:00')->assertSee('Отправить код ещё раз');
        $this->assertCount(2, $sent);
        // Второе нажатие подряд не уходит, через две минуты — можно.
        $page->call('sendCode', $r->id)->assertSee('код уже отправили в 10:00');
        $this->assertCount(2, $sent);
        $this->travelTo('2026-12-25 10:05:00');
        $page->call('sendCode', $r->id);
        $this->assertCount(3, $sent);
        // Выдан — не пишем.
        $r->fresh()->forceFill(['status' => 'sent'])->save();
        $page->call('notifyOne', $r->id)->assertSee('уже выдан или отменён');
        $this->assertCount(3, $sent);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $page->call('sendCode', $order->id);
    }

    public function test_stock_counts_office_and_warehouse_and_compares_with_the_plan(): void
    {
        $stock = app(CalendarStock::class);
        $gifts = app(CalendarGiftService::class);
        $this->assertFalse($stock->balance()['kept']);
        $secretary = $this->staff(['secretary']);
        $this->actingAs($secretary);
        // Тираж на складе; в офис больше, чем есть, не привезти.
        Livewire::test(Stock::class)->assertSee('Остатки ещё не ведутся')
            ->set('kind', 'received')->set('quantity', 1000)->call('record')->assertHasNoErrors()->assertSee('записали')
            ->set('quantity', 1001)->call('record')->assertHasErrors('quantity')->assertSee('На складе только 1000 шт.')
            ->set('quantity', 5)->call('record')->assertHasNoErrors();
        $pick = fn () => array_intersect_key($stock->balance(), array_flip(['office', 'warehouse', 'total']));
        $this->assertSame(['office' => 5, 'warehouse' => 995, 'total' => 1000], $pick());

        // В офисе выдали двое по 1 и 2 шт., с заказом поехало 3 — со склада; записанный «с заказом», но забравший сам, — из офиса.
        $a = $this->recipient(['delivery' => 'pickup']);
        $b = $this->recipient(['delivery' => 'with_order']);
        $this->recipient(['delivery' => 'with_order', 'invoice_number' => '777']);
        $gifts->issue($a, $secretary);
        $gifts->issue($b, $secretary, 2);
        app(CalendarWarehouse::class)->apply('777 3', [], $secretary);
        $this->assertSame(['office' => 2, 'warehouse' => 992, 'total' => 994], $pick());
        // Вернули в «записан» — календарь снова в офисе.
        $gifts->setStatus($a->fresh(), 'new', $secretary);
        $this->assertSame(3, $stock->balance()['office']);

        // План: сегодня 2, в понедельник 3 — с понедельника не хватает двух; без дня — отдельно.
        $a->fresh()->forceFill(['pickup_date' => '2026-12-25', 'quantity' => 2])->save();
        $this->recipient(['delivery' => 'pickup', 'pickup_date' => '2026-12-28', 'quantity' => 3]);
        $this->recipient(['delivery' => 'pickup', 'pickup_date' => '2026-12-24']);
        $this->recipient(['delivery' => 'pickup', 'notified_at' => now()]);
        $this->recipient(['delivery' => 'pickup']);
        $plan = $stock->plan(3);
        $this->assertSame(['2026-12-25', '2026-12-28', '2026-12-29', '2026-12-30', '2027-01-11'], array_map(fn ($d) => $d['day']->toDateString(), $plan['days']));
        $this->assertSame([1, -2, -2, -2, -2], array_column($plan['days'], 'left'));
        $this->assertSame([2, '2026-12-28'], [$plan['short'], $plan['shortFrom']->toDateString()]);
        $this->assertSame([1, 1, 1, 8, 0, 0], [$plan['late'], $plan['noDay'], $plan['notTold'], $plan['pickup'], $plan['officeOrders'], $plan['orders']]);
        $page = Livewire::test(Stock::class)->assertSee('Привезите 2 шт. к 28.12');
        Livewire::test(Tabs::class)->assertSee('привезти в офис 2 шт. к 28.12')->assertSee('всего осталось 995');

        // Привезли — хватает; отменили запись — снова нет.
        $page->set('quantity', 10)->call('record')->assertDontSee('Привезите');
        $this->assertSame(13, $stock->balance()['office']);
        $page->call('cancelMove', \App\Models\CalendarGiftStockMove::query()->latest('id')->value('id'))->assertSee('отменено')->assertSee('Привезите 2 шт.');

        // Менеджер видит, но не правит.
        $this->actingAs($this->staff());
        Livewire::test(Stock::class)->assertSee('В офисе')->assertDontSee('Записать')->call('record')->assertForbidden();
    }

    /** Заказ уезжает из офиса — тратится офисный запас, со склада — складской (заказчик, 25.12.2026). */
    public function test_order_sent_from_the_office_takes_the_office_stock(): void
    {
        $stock = app(CalendarStock::class);
        $user = $this->staff();
        $this->actingAs($user);
        $stock->record('received', 100, now(), null, null);
        $stock->record('to_office', 10, now(), null, null);
        $both = fn () => [$stock->balance()['office'], $stock->balance()['warehouse']];
        $a = $this->recipient(['contact_name' => 'Офисный Олег', 'delivery' => 'with_order', 'invoice_number' => '1001', 'quantity' => 2]);
        $b = $this->recipient(['contact_name' => 'Складской Семён', 'delivery' => 'with_order', 'invoice_number' => '1002']);
        $warehouse = app(CalendarWarehouse::class);

        // Отметили «уедет из офиса» — складу не передаём, в плане — офисный.
        $page = Livewire::test(Orders::class)->assertDontSee('Отправим из офиса')
            ->call('shipFrom', $a->id, true)->assertSee('Отправим из офиса')->assertSee('заказ уедет из офиса');
        $this->assertSame([$b->id], $warehouse->toTell()->pluck('id')->all());
        $this->assertSame([2, 1], [$stock->plan(10)['officeOrders'], $stock->plan(10)['orders']]);
        Livewire::test(Stock::class)->assertSee('с заказами из офиса 2');

        // Отправили: из офиса — минус два офисных; по списку склада — минус складской.
        $page->call('sentFromOffice', $b->id)->assertSee('едет со склада');
        $page->call('sentFromOffice', $a->id)->assertSee('отправлен с заказом из офиса');
        $this->assertSame([8, 90], $both());
        $page->set('sentList', '1002')->call('check')->call('applySent')->assertSee('отправленное со склада');
        $this->assertSame([8, 89], $both());
        Livewire::test(Issue::class)->assertSee('с заказом из офиса, счёт № 1001')->assertSee('с заказом со склада, счёт № 1002');

        // Списком из офиса, в том числе без записи; после — снова «со склада».
        $c = $this->recipient(['delivery' => 'with_order', 'invoice_number' => '1003']);
        $page->set('sentFrom', 'office_order')->set('sentList', "1003\n1004 3")->call('check')->set('choices.n1004', 'outside')->call('applySent')
            ->assertSee('отправленное из офиса')->assertSet('sentFrom', 'warehouse');
        $this->assertSame([4, 89], $both());
        $this->assertSame('office_order', $c->fresh()->issued_from);

        // Сменили счёт — откуда уедет, решают заново; передали на склад — уже не офис.
        $d = $this->recipient(['delivery' => 'with_order', 'invoice_number' => '1005']);
        $gifts = app(CalendarGiftService::class);
        $this->assertTrue($gifts->setShipFrom($d, true));
        $gifts->setInvoice($d, '1006');
        $this->assertNull($d->fresh()->ship_from);
        $warehouse->markTold([$d->id], $user);
        $this->assertFalse($gifts->setShipFrom($d->fresh(), true));

        // Менеджер отдаёт без списка с заказом, который отправит офис.
        Livewire::test(Issue::class)->set('giving', true)->set('company', 'ООО Лояльный')->set('contactName', 'Иван')->set('how', 'order')
            ->set('invoice', '1007')->set('fromOffice', true)->call('give')->assertHasNoErrors();
        $this->assertTrue(CalendarGiftRecipient::query()->where('invoice_number', '1007')->first()->shipsFromOffice());
    }

    public function test_migration_rolls_back_when_no_records_without_a_messenger(): void
    {
        $this->recipient();
        $m = require database_path('migrations/2026_12_25_160000_add_handout_to_calendar_gift_recipients_table.php');
        $m->up(); // повторно — без ошибок
        $m->down();
        $this->assertFalse(Schema::hasColumn('calendar_gift_recipients', 'pickup_code'));
        $m->up();
        $this->assertTrue(Schema::hasColumn('calendar_gift_recipients', 'pickup_code'));
    }
}
