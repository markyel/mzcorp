<?php

namespace Tests\Unit\Mail;

use App\Models\EmailAttachment;
use App\Models\EmailMessage;
use App\Models\Request;
use App\Services\Mail\DuplicateLetterDetector;
use App\Services\Mail\NoReplySenderResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * MZ2026-06560/06562 (22.12.2026): Битрикс24 клиента прислал запрос дважды за 20 секунд с no-reply@…bitrix24.ru,
 * настоящий адрес — в Reply-To. Заводились две заявки, обе на no-reply: ответ менеджера ушёл бы в никуда.
 */
class NoReplyAndDuplicateLetterTest extends TestCase
{
    private const BODY = "Добрый день.\nПрошу дать КП на поставку микропереключателя Crouzet серии 83160 в количестве 2 шт.";

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.dup_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'dup_test',
            'services.mail.internal_domains' => ['myzip.ru'],
            'services.mail.no_reply_local_parts' => ['noreply', 'no-reply', 'donotreply'],
            'services.mail.duplicate_letter_window_hours' => 168,
        ]);
        Schema::create('mailboxes', function (Blueprint $t) {
            $t->id();
            $t->string('email');
            $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->timestamps();
        });
        Schema::create('requests', function (Blueprint $t) {
            $t->id();
            $t->string('status');
            $t->unsignedBigInteger('assigned_user_id')->nullable();
            $t->timestamps();
        });
        Schema::create('email_messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('mailbox_id')->nullable();
            $t->string('direction');
            $t->string('message_id')->nullable();
            $t->string('from_email')->nullable();
            $t->string('from_name')->nullable();
            $t->text('body_plain')->nullable();
            $t->text('body_html')->nullable();
            $t->text('headers')->nullable();
            $t->unsignedBigInteger('related_request_id')->nullable();
            $t->boolean('is_draft')->default(false);
            $t->boolean('is_history')->default(false);
            $t->dateTime('sent_at')->nullable();
            $t->timestamps();
        });
        Schema::create('email_attachments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('email_message_id');
            $t->string('filename');
            $t->unsignedBigInteger('size_bytes')->nullable();
            $t->boolean('is_inline')->default(false);
            $t->timestamps();
        });
        DB::table('mailboxes')->insert([
            ['id' => 1, 'email' => 'info@myzip.ru', 'owner_user_id' => null],
            ['id' => 2, 'email' => 'ivanov@myzip.ru', 'owner_user_id' => 7],
        ]);
    }

    private static function bitrix(array $replyTo = ['mail' => 'buyer@lift-client.example', 'personal' => 'Ирина Покупатель']): EmailMessage
    {
        return new EmailMessage([
            'direction' => 'inbound',
            'from_email' => 'no-reply@b24-portal.bitrix24.example',
            'from_name' => 'Ирина Покупатель',
            'headers' => ['reply_to' => $replyTo],
        ]);
    }

    public function test_no_reply_sender_resolves_to_reply_to(): void
    {
        $real = app(NoReplySenderResolver::class)->realSender(self::bitrix());

        $this->assertSame(['email' => 'buyer@lift-client.example', 'name' => 'Ирина Покупатель'], $real);
        $this->assertSame('buyer@lift-client.example', app(NoReplySenderResolver::class)->clientEmail(self::bitrix()));
    }

    public function test_several_reply_to_addresses_take_the_first_usable(): void
    {
        $m = self::bitrix([['mail' => 'noreply@lift-client.example'], ['mail' => 'Zakaz@Lift-Client.example', 'personal' => '']]);

        $this->assertSame(['email' => 'zakaz@lift-client.example', 'name' => 'Ирина Покупатель'], app(NoReplySenderResolver::class)->realSender($m));
    }

    public function test_reply_to_is_ignored_for_ordinary_senders_and_our_addresses(): void
    {
        $resolver = app(NoReplySenderResolver::class);
        $ordinary = new EmailMessage(['direction' => 'inbound', 'from_email' => 'client@service.carrier.example', 'headers' => ['reply_to' => ['mail' => 'manager@carrier.example']]]);
        $toUs = new EmailMessage(['direction' => 'inbound', 'from_email' => 'noreply@supplier.example', 'headers' => ['reply_to' => ['mail' => 'buyer@myzip.ru']]]);
        $ours = new EmailMessage(['direction' => 'inbound', 'from_email' => 'noreply@myzip.ru', 'headers' => ['reply_to' => ['mail' => 'buyer@lift-client.example']]]);
        $platform = new EmailMessage(['direction' => 'inbound', 'from_email' => 'noreply@tenders.example', 'headers' => ['reply_to' => ['mail' => 'noreply@tenders.example']]]);
        $none = new EmailMessage(['direction' => 'inbound', 'from_email' => 'no-reply@crm.example', 'headers' => []]);

        foreach ([$ordinary, $toUs, $ours, $platform, $none] as $m) {
            $this->assertNull($resolver->realSender($m), (string) $m->from_email);
        }
        $this->assertSame('client@service.carrier.example', $resolver->clientEmail($ordinary));
    }

    private function letter(array $attrs, array $files = [['photo.jpg', 1000]]): EmailMessage
    {
        $m = EmailMessage::query()->create(array_merge([
            'mailbox_id' => 1,
            'direction' => 'inbound',
            'from_email' => 'no-reply@b24-portal.bitrix24.example',
            'from_name' => 'Ирина Покупатель',
            'body_plain' => self::BODY,
            'headers' => ['reply_to' => ['mail' => 'buyer@lift-client.example']],
            'sent_at' => '2026-12-22 12:37:22',
        ], $attrs));
        foreach ($files as [$name, $size]) {
            EmailAttachment::query()->create(['email_message_id' => $m->id, 'filename' => $name, 'size_bytes' => $size, 'is_inline' => false]);
        }

        return $m->fresh();
    }

    private static function request(string $status = 'assigned', ?int $user = 3): Request
    {
        $id = DB::table('requests')->insertGetId(['status' => $status, 'assigned_user_id' => $user]);

        return Request::query()->findOrFail($id);
    }

    public function test_second_identical_letter_finds_the_open_request_of_the_first(): void
    {
        $req = self::request();
        $first = $this->letter(['message_id' => 'a@b24', 'related_request_id' => $req->id]);
        $second = $this->letter(['message_id' => 'b@b24', 'sent_at' => '2026-12-22 12:37:42',
            'body_plain' => "Добрый  день.\r\nПрошу дать КП на поставку микропереключателя Crouzet серии 83160 в количестве 2 шт.\n"]);

        $found = app(DuplicateLetterDetector::class)->original($second);

        $this->assertNotNull($found);
        $this->assertSame($first->id, $found['message']->id);
        $this->assertSame($req->id, $found['request']->id);
    }

    public function test_not_a_duplicate_when_anything_differs_or_the_request_is_closed(): void
    {
        $detector = app(DuplicateLetterDetector::class);
        $open = self::request();
        $this->letter(['message_id' => 'a@b24', 'related_request_id' => $open->id]);

        $otherText = $this->letter(['message_id' => 'c@b24', 'body_plain' => self::BODY.' И ещё 3 шт. M10666.']);
        $otherFile = $this->letter(['message_id' => 'd@b24'], [['photo.jpg', 2000]]);
        $otherClient = $this->letter(['message_id' => 'e@b24', 'headers' => ['reply_to' => ['mail' => 'other@lift-client.example']]]);
        $tooLate = $this->letter(['message_id' => 'f@b24', 'sent_at' => '2027-01-10 10:00:00']);
        $sameCopy = $this->letter(['message_id' => 'a@b24', 'mailbox_id' => 1]);

        foreach ([$otherText, $otherFile, $otherClient, $tooLate, $sameCopy] as $m) {
            $this->assertNull($detector->original($m), (string) $m->message_id);
        }

        DB::table('requests')->update(['status' => 'closed_lost']);
        $repeat = $this->letter(['message_id' => 'g@b24']);
        $this->assertNull($detector->original($repeat));
    }

    public function test_personal_mailbox_letter_does_not_join_another_managers_request(): void
    {
        $detector = app(DuplicateLetterDetector::class);
        $req = self::request('assigned', 3);
        $this->letter(['message_id' => 'a@b24', 'related_request_id' => $req->id]);

        $this->assertNull($detector->original($this->letter(['message_id' => 'b@b24', 'mailbox_id' => 2])));

        DB::table('requests')->update(['assigned_user_id' => 7]);
        $this->assertNotNull($detector->original($this->letter(['message_id' => 'c@b24', 'mailbox_id' => 2])));
    }

    public function test_letter_with_only_a_file_is_a_duplicate_only_within_half_an_hour(): void
    {
        $detector = app(DuplicateLetterDetector::class);
        $req = self::request();
        $this->letter(['message_id' => 'a@b24', 'related_request_id' => $req->id, 'body_plain' => ''], [['Заказ.doc', 56052]]);

        $this->assertNotNull($detector->original($this->letter(['message_id' => 'b@b24', 'body_plain' => '', 'sent_at' => '2026-12-22 12:50:00'], [['Заказ.doc', 56052]])));
        $this->assertNull($detector->original($this->letter(['message_id' => 'c@b24', 'body_plain' => '', 'sent_at' => '2026-12-23 14:00:00'], [['Заказ.doc', 56052]])));
    }

    public function test_short_text_without_files_is_never_matched(): void
    {
        $req = self::request();
        $this->letter(['message_id' => 'a@b24', 'related_request_id' => $req->id, 'body_plain' => 'Спасибо!'], []);

        $this->assertNull(app(DuplicateLetterDetector::class)->original($this->letter(['message_id' => 'b@b24', 'body_plain' => 'Спасибо!'], [])));
    }
}
