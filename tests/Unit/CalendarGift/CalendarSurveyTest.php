<?php

namespace Tests\Unit\CalendarGift;

use App\Http\Controllers\CalendarSurveyScanController;
use App\Jobs\CalendarGift\ReadSurveyScanJob;
use App\Livewire\CalendarGift\Issue;
use App\Livewire\CalendarGift\Pickup;
use App\Livewire\CalendarGift\Recipients;
use App\Livewire\CalendarGift\ScanCheck;
use App\Livewire\CalendarGift\Surveys;
use App\Livewire\CalendarGift\Tabs;
use App\Models\CalendarGiftRecipient;
use App\Models\CalendarGiftSurvey;
use App\Models\CalendarGiftSurveyScan;
use App\Models\User;
use App\Services\AI\OpenAIChatService;
use App\Services\AI\RouterAiGateway;
use App\Services\Bot\BotMessengers;
use App\Services\CalendarGift\SurveyScanImage;
use App\Services\CalendarGift\SurveyScanReader;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/** Календарь за анкету (28.12.2026): страница /anketa без входа, запись получателя, вкладка «Анкеты». БД — SQLite. */
class CalendarSurveyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.cal_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'cal_test',
            'services.calendar_gift.campaign' => '2027',
            'services.calendar_gift.until' => null,
            'session.driver' => 'array',
            'cache.default' => 'array',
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
        (require database_path('migrations/2026_12_28_120000_create_calendar_gift_surveys_table.php'))->up();
        (require database_path('migrations/2026_12_28_160000_create_calendar_gift_survey_scans_table.php'))->up();
        (require database_path('migrations/2026_12_28_190000_add_reading_to_calendar_gift_survey_scans_table.php'))->up();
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

    private function answers(array $with = []): array
    {
        return $with + ['price' => '6', 'supply' => '7', 'speed' => '3', 'overall' => '6', 'speed_comment' => 'Счёт ждали два дня',
            'strengths' => 'Есть всё', 'contact_name' => 'Иван Петров', 'company_name' => 'ООО Метеор Лифт', 'phone' => '+7 (900) 123-45-67',
            'delivery' => 'pickup', 'consent' => '1'];
    }

    public function test_survey_registers_for_pickup_and_shows_the_code(): void
    {
        $this->get('/anketa')->assertOk()->assertSee('Анкета клиента')->assertSee('быстроту предоставления')->assertDontSee('Скорость реагирования')->assertSee('Неприемлемо');
        $this->post('/anketa', $this->answers())->assertRedirect(route('calendar-survey.show'));

        $r = CalendarGiftRecipient::query()->sole();
        $this->assertSame(['survey', 'new', 'pickup', null, 'Иван Петров'], [$r->source, $r->status, $r->delivery, $r->channel, $r->contact_name]);
        $this->assertNotNull($r->consent_at);
        $s = CalendarGiftSurvey::query()->sole();
        $this->assertSame([$r->id, 3, 'Счёт ждали два дня', 'Есть всё', null], [$s->recipient_id, $s->speed->value, $s->speed_comment, $s->strengths, $s->improve]);
        $this->get('/anketa')->assertSee('Код получения')->assertSee('<div class="code">'.$r->pickup_code, false)->assertSee('Спасибо за ваши ответы');
        $this->get('/anketa?new=1')->assertDontSee('Код получения')->assertSee('Отправить анкету');
    }

    public function test_the_same_person_is_not_registered_twice_and_gets_no_code_of_the_old_record(): void
    {
        $old = CalendarGiftRecipient::query()->create(['campaign' => '2027', 'channel' => 'max', 'external_user_id' => '1', 'contact_name' => 'Петров Иван',
            'company_name' => 'Метеор', 'phone' => '89001234567', 'delivery' => 'pickup', 'pickup_code' => '4821', 'subscribed' => true]);
        $this->post('/anketa', $this->answers());
        $this->assertSame($old->id, CalendarGiftSurvey::query()->sole()->recipient_id);
        $this->get('/anketa')->assertSee('Вы уже в списке')->assertDontSee('4821');
        $this->post('/anketa', $this->answers());
        $this->assertSame([1, 1], [CalendarGiftRecipient::query()->count(), CalendarGiftSurvey::query()->count()]);

        // Коллега с того же телефона — отдельный календарь; с заказом — номер счёта без слова «счёт».
        $this->post('/anketa', $this->answers(['contact_name' => 'Олег Сидоров', 'delivery' => 'with_order', 'invoice_number' => 'счёт № 13825']));
        $r = CalendarGiftRecipient::query()->latest('id')->first();
        $this->assertSame(['Олег Сидоров', 'with_order', '13825', null], [$r->contact_name, $r->delivery, $r->invoice_number, $r->pickup_code]);
        $this->get('/anketa')->assertSee('по счёту № 13825');
    }

    public function test_required_answers_robots_and_the_end_of_registration(): void
    {
        $this->post('/anketa', ['speed_comment' => 'Останется в поле', 'phone' => '123'])->assertRedirect(route('calendar-survey.show'))
            ->assertSessionHasErrors(['price', 'supply', 'speed', 'overall', 'contact_name', 'company_name', 'phone', 'delivery', 'consent'])
            ->assertSessionDoesntHaveErrors(['improve', 'price_comment']);
        $this->get('/anketa')->assertSee('Анкета ещё не отправлена')->assertSee('Останется в поле')->assertSee('Выберите оценку.');
        $this->post('/anketa', $this->answers(['price' => '9']))->assertSessionHasErrors('price');
        $this->post('/anketa', $this->answers(['website' => 'http://spam']));
        config(['services.calendar_gift.until' => '2026-12-20']);
        $this->post('/anketa', $this->answers());
        $this->get('/anketa')->assertSee('Запись на календарь закончилась');
        $this->assertSame(0, CalendarGiftRecipient::query()->count());
    }

    public function test_staff_see_answers_and_call_those_without_a_messenger(): void
    {
        $this->post('/anketa', $this->answers());
        $this->post('/anketa', $this->answers(['contact_name' => 'Олег Сидоров', 'company_name' => 'ООО Доволен', 'speed' => '7', 'phone' => 'oleg@example.ru']));
        $r = CalendarGiftRecipient::query()->oldest('id')->first();

        $this->actingAs($this->staff(['secretary']));
        Livewire::test(Tabs::class, ['tab' => 'surveys'])->assertSee('Анкеты');
        Livewire::test(Surveys::class)->assertSee('Счёт ждали два дня')->assertSee('ООО Доволен')->assertSee('5,0')
            ->set('onlyLow', true)->assertSee('ООО Метеор Лифт')->assertDontSee('ООО Доволен');
        Livewire::test(Recipients::class)->assertSee('записались 2')->assertSee('по анкете')->assertDontSee('отписались');

        $this->actingAs($this->staff()); // менеджер: отзывы не видит, выдаёт
        Livewire::test(Tabs::class)->assertDontSee('Анкеты');
        Livewire::test(Pickup::class)->assertSee('нет мессенджера — позвоните')->assertSee('напишите на почту')->assertDontSee('Отправить код')
            ->call('toldPersonally', $r->id)->assertSee('Код '.$r->pickup_code)->assertSee('сообщили 25.12');
        Livewire::test(Issue::class)->set('search', $r->pickup_code)->assertSee('Иван Петров')->call('issue', $r->id)->assertSee('выдано 1 шт.');
        $this->assertSame('sent', $r->fresh()->status);
        Livewire::test(Surveys::class)->assertForbidden();
    }

    public function test_scans_of_paper_questionnaires_are_uploaded_viewed_and_removed(): void
    {
        Storage::fake(CalendarGiftSurveyScan::DISK);
        Queue::fake();
        $pdf = fn (string $name, string $text) => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n".$text);
        $this->actingAs($secretary = $this->staff(['secretary']));
        $page = Livewire::test(Surveys::class)->assertSee('Непроверенных сканов нет')
            ->set('scan', $pdf('Анкета Метеор.pdf', 'один'))->assertHasNoErrors()->assertSee('Анкета Метеор.pdf')->assertSee('Анна')->assertSee('читаем…');
        $scan = CalendarGiftSurveyScan::query()->sole();
        $this->assertSame(['application/pdf', $secretary->id, '2027'], [$scan->mime, $scan->uploaded_by_user_id, $scan->campaign]);
        Storage::disk(CalendarGiftSurveyScan::DISK)->assertExists($scan->path);

        $page->set('scan', $pdf('ещё раз.pdf', 'один'))->assertHasErrors('scan')->assertSee('уже загружен');
        $page->set('scan', UploadedFile::fake()->createWithContent('page.html', '<html><script>1</script></html>'))->assertHasErrors('scan');
        $page->set('scan', UploadedFile::fake()->image('снимок.jpg'))->assertHasNoErrors()->assertSee('снимок.jpg');
        $this->assertSame(2, CalendarGiftSurveyScan::query()->count());

        Queue::assertPushed(ReadSurveyScanJob::class, 2);

        $response = app(CalendarSurveyScanController::class)(Request::create('/'), $scan);
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', $response->headers->get('Content-Disposition'));
        $this->assertContains('role:'.implode(',', CalendarGiftRecipient::MANAGE_ROLES), app('router')->getRoutes()->getByName('calendar-gift.scan')->gatherMiddleware());

        // Убранный по ошибке файл остаётся на диске, и его можно загрузить снова.
        $page->call('removeScan', $scan->id)->assertDontSee('Анкета Метеор.pdf');
        Storage::disk(CalendarGiftSurveyScan::DISK)->assertExists($scan->path);
        $page->set('scan', $pdf('Анкета Метеор.pdf', 'один'))->assertHasNoErrors()->assertSee('Анкета Метеор.pdf');

        $this->actingAs($this->staff());
        Livewire::test(Surveys::class)->assertForbidden();
    }

    /** Ответ модели на скан: заполнено всё, кроме переданного. */
    private function readByModel(array $with = []): array
    {
        $grade = fn (string $mark, ?string $comment = null) => ['marks' => [$mark], 'comment' => $comment];

        return $with + ['is_form' => true, 'price' => $grade('Хорошо'), 'supply' => $grade('Отлично'), 'speed' => $grade('Плохо', 'Счёт ждали два дня'),
            'overall' => $grade('Хорошо'), 'improve' => null, 'strengths' => 'Есть всё', 'other' => null, 'contact_name' => 'Иван Петров',
            'company_name' => 'ООО Метеор Лифт', 'phone' => '8 900 123-45-67', 'email' => null, 'pickup' => true, 'with_order' => false,
            'invoice_number' => null, 'consent' => true, 'signed' => true];
    }

    private function scan(array $answers, string $sha = 'a'): CalendarGiftSurveyScan
    {
        return CalendarGiftSurveyScan::query()->create(['campaign' => '2027', 'path' => 'calendar-gift/2027/scans/'.$sha.'.jpg', 'name' => $sha.'.jpg',
            'mime' => 'image/jpeg', 'size' => 1, 'sha1' => $sha, 'status' => 'read', 'answers' => SurveyScanReader::normalize($answers, $answers)]);
    }

    public function test_what_the_models_read_becomes_a_draft_with_doubts(): void
    {
        $same = SurveyScanReader::normalize($this->readByModel(), $this->readByModel(['phone' => '+7 (900) 123-45-67']));
        $this->assertSame([6, 7, 3, 'Счёт ждали два дня', 'pickup', true, []], [$same['price'], $same['supply'], $same['speed'], $same['speed_comment'], $same['delivery'], $same['checked'], $same['doubts']]);

        $draft = SurveyScanReader::normalize(
            $this->readByModel(['price' => ['marks' => ['Хорошо', 'скорее плохо']], 'supply' => ['marks' => []], 'improve' => 'Сроки […]', 'with_order' => true]),
            $this->readByModel(['speed' => ['marks' => ['Очень плохо'], 'comment' => null], 'phone' => '8 900 123-45-87', 'strengths' => null]));
        $this->assertSame([null, null, 3, null], [$draft['price'], $draft['supply'], $draft['speed'], $draft['delivery']]);
        $this->assertEqualsCanonicalizing(['price', 'supply', 'speed', 'speed_comment', 'improve', 'strengths', 'phone', 'delivery'], $draft['doubts']);
        $this->assertFalse(SurveyScanReader::normalize($this->readByModel(), null)['checked']);
        $this->assertNull(SurveyScanReader::normalize(['is_form' => false], null));
    }

    public function test_the_job_reads_the_scan_and_one_model_in_reserve_is_not_a_second_check(): void
    {
        Storage::fake(CalendarGiftSurveyScan::DISK);
        config(['services.routerai.vision_cross_check' => 'a/one,b/two', 'services.openai.vision_model' => 'gpt-4o']);
        $this->mock(RouterAiGateway::class)->shouldReceive('enabled')->andReturn(true);
        $this->mock(SurveyScanImage::class)->shouldReceive('page')->andReturn('jpeg');
        $model = 'a/one';
        $answer = $this->readByModel();
        $this->mock(OpenAIChatService::class)->shouldReceive('chat')->andReturnUsing(function ($m, $our, $o) use (&$model, &$answer) {
            return ['content' => json_encode($answer), 'usage' => [], 'raw' => ['model' => $model === 'own' ? $o['routerai_model'] : $model]];
        });
        $scan = $this->scan($answer);
        $read = function () use ($scan) {
            $scan->forceFill(['status' => 'queued', 'answers' => null])->save();
            (new ReadSurveyScanJob($scan->id))->handle(app(SurveyScanReader::class));

            return $scan->refresh();
        };
        $this->assertSame(['read', false], [$read()->status, $scan->answers['checked']]); // обе проверки ответила a/one
        $model = 'own';
        $this->assertTrue($read()->answers['checked']);
        Storage::disk(CalendarGiftSurveyScan::DISK)->assertExists($scan->pagePath());
        $answer = ['is_form' => false];
        $this->assertSame(['not_form', null], [$read()->status, $scan->answers]);
        $scan->forceFill(['status' => 'queued'])->save();
        (new ReadSurveyScanJob($scan->id))->failed(new \RuntimeException('нет связи'));
        $this->assertSame('failed', $scan->refresh()->status);
    }

    public function test_a_sheet_scanned_upside_down_is_turned(): void
    {
        $form = imagecreatefrompng(resource_path('calendar-gift/survey-form.png'));
        $sheet = imagecreatetruecolor(400, 560);
        imagecopyresampled($sheet, $form, 0, 0, 0, 0, 400, 560, 40, 56);
        $desk = imagecreatetruecolor(560, 760); // снимок с телефона: вокруг листа тёмный стол
        imagefill($desk, 0, 0, 0x5A4A3A);
        imagecopy($desk, $sheet, 80, 100, 0, 0, 400, 560);
        $brightness = fn ($im, int $x, int $y) => imagecolorat($im, $x, $y) & 255;
        foreach ([$sheet, $desk] as $image) {
            foreach ([0, 90, 180, 270] as $angle) {
                $out = imagecreatefromstring(SurveyScanImage::upright($angle === 0 ? $image : imagerotate($image, $angle, 0xFFFFFF)));
                $this->assertSame([imagesx($image), imagesy($image)], [imagesx($out), imagesy($out)]);
                $off = 0;
                for ($i = 0; $i < 300; $i++) {
                    [$x, $y] = [($i * 37) % imagesx($image), ($i * 53) % imagesy($image)];
                    $off += abs($brightness($out, $x, $y) - $brightness($image, $x, $y));
                }
                $this->assertLessThan(12, $off / 300, 'поворот '.$angle);
            }
        }
    }

    public function test_the_secretary_checks_and_saves_the_scan(): void
    {
        $scan = $this->scan($this->readByModel());
        $this->actingAs($this->staff(['secretary']));
        Livewire::test(Surveys::class)->assertSee('Иван Петров')->call('check', $scan->id)->assertSet('checking', $scan->id)->assertSee('Всё верно, сохранить');

        // На бланке «заберу сам», но отдан ли календарь — отмечает секретарь.
        $check = Livewire::test(ScanCheck::class, ['scanId' => $scan->id])->assertSet('form.speed', '3')->assertSet('how', '')->assertSee('подпись есть')
            ->call('save')->assertHasErrors('how')->set('form.price', '')->set('form.speed', '2')->set('how', 'given')
            ->call('save')->assertHasNoErrors()->assertDispatched(ScanCheck::SAVED);
        $r = CalendarGiftRecipient::query()->sole();
        $this->assertSame(['survey', 'sent', 'office', 1, 'Иван Петров'], [$r->source, $r->status, $r->issued_from, $r->quantity, $r->contact_name]);
        $s = CalendarGiftSurvey::query()->sole();
        $this->assertSame([$r->id, null, 2, 'Есть всё', $s->id], [$s->recipient_id, $s->price, $s->speed->value, $s->strengths, $scan->refresh()->survey_id]);
        $check->call('save')->assertHasErrors('save');
        $this->assertSame(1, CalendarGiftRecipient::query()->count());
        Livewire::test(Surveys::class)->assertSee('без ответа')->assertSee('скан')->assertSee('Непроверенных сканов нет')
            ->set('onlyLow', true)->assertSee('ООО Метеор Лифт');

        // Тот же человек ещё раз: анкета у него уже есть.
        Livewire::test(ScanCheck::class, ['scanId' => $this->scan($this->readByModel(), 'b')->id])->assertSet('who', 'new')->assertSee('анкета уже есть');

        // С заказом без счёта — ждёт номера; самовывоз — код.
        Livewire::test(ScanCheck::class, ['scanId' => $this->scan($this->readByModel(['contact_name' => 'Олег Сидоров', 'company_name' => 'Доволен',
            'phone' => null, 'email' => 'oleg@example.ru', 'pickup' => false, 'with_order' => true, 'consent' => false]), 'c')->id])
            ->assertSet('how', 'with_order')->assertSet('form.phone', 'oleg@example.ru')->call('save')->assertHasNoErrors();
        $r = CalendarGiftRecipient::query()->latest('id')->first();
        $this->assertSame(['new', 'with_order', null, 'oleg@example.ru', null], [$r->status, $r->delivery, $r->invoice_number, $r->phone, $r->consent_at]);
        Livewire::test(ScanCheck::class, ['scanId' => $this->scan($this->readByModel(['contact_name' => 'Анна Ким', 'company_name' => 'Вертикаль', 'phone' => null]), 'd')->id])
            ->set('how', 'pickup')->call('save')->assertHasErrors('form.phone')->set('form.phone', '89005550000')->call('save')->assertHasNoErrors();
        $this->assertNotNull(CalendarGiftRecipient::query()->latest('id')->first()->pickup_code);

        $this->actingAs($this->staff());
        Livewire::test(ScanCheck::class, ['scanId' => $scan->id])->assertForbidden();
    }

    public function test_a_scan_is_attached_to_the_record_already_in_the_list(): void
    {
        $this->actingAs($this->staff(['secretary']));
        $r = CalendarGiftRecipient::query()->create(['campaign' => '2027', 'channel' => null, 'contact_name' => 'Петров Иван', 'company_name' => 'Метеор Лифт', 'delivery' => 'with_order']);
        Livewire::test(ScanCheck::class, ['scanId' => $this->scan($this->readByModel(['invoice_number' => '13825']))->id])
            ->assertSet('who', (string) $r->id)->call('save')->assertHasNoErrors();
        $this->assertSame([1, 'new', '13825', $r->id], [CalendarGiftRecipient::query()->count(), $r->refresh()->status, $r->invoice_number, CalendarGiftSurvey::query()->sole()->recipient_id]);

        $w = CalendarGiftRecipient::query()->create(['campaign' => '2027', 'channel' => null, 'contact_name' => 'Анна Ким', 'company_name' => 'Вертикаль', 'delivery' => 'pickup', 'quantity' => 2]);
        Livewire::test(ScanCheck::class, ['scanId' => $this->scan($this->readByModel(['contact_name' => 'Анна Ким', 'company_name' => 'ООО «Вертикаль»']), 'b')->id])
            ->assertSet('who', (string) $w->id)->set('how', 'given')->call('save')->assertHasNoErrors();
        $this->assertSame(['sent', 2], [$w->refresh()->status, $w->quantity]);
    }
}
