<?php

namespace Tests\Unit\Request;

use App\Http\Controllers\RequestLetterController;
use App\Models\Request;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Тело письма отдельным адресом: кому и какие письма отдаём, скрипты письма не выполняются. */
class RequestLetterControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('email_messages', function (Blueprint $t) {
            $t->id();
            foreach (['related_request_id', 'supplier_inquiry_id', 'draft_author_user_id'] as $c) {
                $t->unsignedBigInteger($c)->nullable();
            }
            foreach (['category', 'body_html', 'body_plain', 'raw_source', 'message_id'] as $c) {
                $t->text($c)->nullable();
            }
            $t->boolean('is_draft')->default(false);
            $t->boolean('is_history')->default(false);
            $t->timestamps();
        });
        Schema::create('email_attachments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('email_message_id');
            $t->string('content_id')->nullable();
            $t->timestamps();
        });
        $letters = [
            1 => ['related_request_id' => 10],
            2 => ['related_request_id' => 11],
            3 => ['related_request_id' => 10, 'is_draft' => true, 'draft_author_user_id' => 99],
            4 => ['related_request_id' => 10, 'supplier_inquiry_id' => 5],
            5 => ['related_request_id' => 9],
            6 => ['related_request_id' => 10, 'body_html' => null],
            7 => ['related_request_id' => 10, 'is_draft' => true, 'draft_author_user_id' => 1],
            8 => ['related_request_id' => 10, 'category' => 'supplier_reply'],
        ];
        foreach ($letters as $id => $row) {
            DB::table('email_messages')->insert($row + ['id' => $id, 'body_html' => '<!DOCTYPE html PUBLIC "-//W3C//DTD HTML 4.01//EN"><p>Письмо '.$id.'</p><script>alert(1)</script>']);
        }
    }

    private function show(int $letter, bool $viewable = true, string $query = '?v=1'): Response
    {
        $request = new class extends Request
        {
            public bool $viewable = true;

            public function isViewableBy(?User $user): bool
            {
                return $this->viewable;
            }
        };
        $request->forceFill(['id' => 10, 'email_message_id' => 5]);
        $request->viewable = $viewable;
        $http = HttpRequest::create('/x'.$query);
        $http->setUserResolver(fn () => (new User)->forceFill(['id' => 1]));

        return (new RequestLetterController)->show($http, $request, $letter);
    }

    private function code(int $letter, bool $viewable = true): int
    {
        try {
            return $this->show($letter, $viewable)->getStatusCode();
        } catch (HttpException $e) {
            return $e->getStatusCode();
        }
    }

    public function test_only_letters_of_this_card_and_only_for_those_who_see_it(): void
    {
        $this->assertSame(200, $this->code(1));
        $this->assertSame(200, $this->code(5), 'письмо-основание наследника лежит у родителя');
        $this->assertSame(200, $this->code(7), 'свой черновик');
        $this->assertSame(403, $this->code(1, viewable: false));
        $this->assertSame(404, $this->code(2), 'письмо другой заявки');
        $this->assertSame(404, $this->code(3), 'чужой черновик');
        $this->assertSame(404, $this->code(4), 'переписка с поставщиком');
        $this->assertSame(404, $this->code(8), 'ответ поставщика');
        $this->assertSame(404, $this->code(6), 'письмо без оформления показывает сама карточка');
    }

    public function test_letter_scripts_cannot_run_and_the_look_stays_standard(): void
    {
        $r = $this->show(1);

        $csp = (string) $r->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('sandbox', $csp);
        $this->assertStringNotContainsString('allow-scripts', $csp);
        $this->assertStringContainsString("script-src 'none'", $csp);
        $this->assertStringStartsWith('<!DOCTYPE html>', $r->getContent());
        $this->assertSame(1, substr_count(strtoupper($r->getContent()), '<!DOCTYPE'));
        $this->assertStringContainsString('Письмо 1', $r->getContent());
    }

    public function test_versioned_letter_is_cached_privately(): void
    {
        $this->assertStringContainsString('max-age=86400', (string) $this->show(1)->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $this->show(1)->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=0', (string) $this->show(1, query: '')->headers->get('Cache-Control'));
    }
}
