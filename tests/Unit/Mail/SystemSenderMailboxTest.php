<?php

namespace Tests\Unit\Mail;

use App\Models\Mailbox;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * С какого ящика уходят служебные письма (коды бота, уведомления, отчёты). 04.12.2026: после появления общего
 * marketing@ коды подтверждения бота пошли с ящика пресс-службы, и ответы клиентов падали туда же.
 */
class SystemSenderMailboxTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.sender_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'sender_test',
            'services.mail_outbound.shared_email' => 'mail@myzip.ru',
            'services.marketing.mailbox_emails' => ['marketing@myzip.ru'],
        ]);
        Schema::create('mailboxes', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email');
            $t->string('type');
            $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->text('encrypted_credentials')->nullable();
            $t->string('auth_type')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
    }

    private static function box(string $email, bool $active = true, string $type = 'shared'): Mailbox
    {
        $m = new Mailbox(['name' => $email, 'email' => $email, 'type' => $type, 'auth_type' => 'password', 'is_active' => $active]);
        $m->writeCredentials(['password' => 'secret']);
        $m->save();

        return $m;
    }

    public function test_marketing_mailbox_is_never_the_system_sender(): void
    {
        // Порядок как на проде: mail@ выключен, marketing@ заведён позже info@ — но база может отдать его первым.
        self::box('marketing@myzip.ru');
        self::box('mail@myzip.ru', active: false);
        self::box('info@myzip.ru');
        self::box('rfq@mzcorp.ru');

        $this->assertSame('info@myzip.ru', Mailbox::systemSender()?->email);
    }

    public function test_the_configured_shared_mailbox_wins_when_it_is_alive(): void
    {
        self::box('info@myzip.ru');
        self::box('mail@myzip.ru');

        $this->assertSame('mail@myzip.ru', Mailbox::systemSender()?->email);
    }

    public function test_only_marketing_left_means_no_sender(): void
    {
        self::box('marketing@myzip.ru');
        self::box('ivan@myzip.ru', type: 'personal');

        $this->assertNull(Mailbox::systemSender());
    }
}
