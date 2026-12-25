<?php

namespace Tests\Feature\QuoteParts;

use App\Jobs\QuoteParts\HandleQuotePartsEventJob;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class QuotePartsWebhookTest extends TestCase
{
    private const SECRET = 'test-secret-0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['services.quoteparts.webhook_secret' => self::SECRET, 'services.quoteparts.webhook_tolerance' => 300]);
    }

    private function deliver(array $payload, ?string $secret = self::SECRET, ?int $at = null)
    {
        $body = json_encode($payload);
        $ts = (string) ($at ?? time());

        return $this->call('POST', '/api/quoteparts/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_QUOTEPARTS_TIMESTAMP' => $ts,
            'HTTP_X_QUOTEPARTS_SIGNATURE' => 'sha256='.hash_hmac('sha256', $ts.'.'.$body, (string) $secret),
        ], $body);
    }

    public function test_signed_event_is_queued(): void
    {
        $this->deliver(['event' => 'supplier.question', 'rfq_id' => 42, 'supplier' => 'org:7', 'questions' => ['Which voltage?']])
            ->assertStatus(202);

        Queue::assertPushed(HandleQuotePartsEventJob::class, fn ($job) => $job->remoteId === 42
            && $job->event === 'supplier.question'
            && $job->supplierKey === 'org:7'
            && $job->questions === ['Which voltage?']);
    }

    public function test_wrong_signature_or_stale_timestamp_is_refused(): void
    {
        $this->deliver(['event' => 'rfq.updated', 'rfq_id' => 42], 'another-secret')->assertStatus(401);
        $this->deliver(['event' => 'rfq.updated', 'rfq_id' => 42], self::SECRET, time() - 3600)->assertStatus(401);

        config(['services.quoteparts.webhook_secret' => '']);
        $this->deliver(['event' => 'rfq.updated', 'rfq_id' => 42])->assertStatus(401);

        Queue::assertNothingPushed();
    }

    public function test_a_supplier_message_in_a_conversation_is_queued(): void
    {
        $this->deliver(['event' => 'conversation.message', 'conversation_id' => 5, 'subject' => 'Claim', 'started_by' => 'supplier', 'supplier' => 'org:7', 'crm_author_ref' => null])
            ->assertStatus(202);

        Queue::assertPushed(\App\Jobs\QuoteParts\HandleQuotePartsConversationJob::class, fn ($job) => $job->payload['conversation_id'] === 5
            && $job->payload['started_by'] === 'supplier');
    }

    public function test_a_letter_to_support_keeps_its_sender(): void
    {
        $this->deliver(['event' => 'conversation.message', 'conversation_id' => 6, 'topic' => 'support', 'subject' => 'Cannot sign in', 'started_by' => 'supplier',
            'supplier' => null, 'contact_email' => 'anna@newparts.example', 'contact_name' => 'Anna'])->assertStatus(202);

        Queue::assertPushed(\App\Jobs\QuoteParts\HandleQuotePartsConversationJob::class, fn ($job) => $job->payload['topic'] === 'support'
            && $job->payload['contact_email'] === 'anna@newparts.example' && $job->payload['contact_name'] === 'Anna');
    }

    public function test_a_matched_price_list_is_queued_and_resolve_needs_the_signature(): void
    {
        $this->deliver(['event' => 'price_list.matched', 'price_list_id' => 9, 'supplier' => 'org:12', 'stats' => ['exact' => 17, 'check' => 3]])
            ->assertStatus(202);
        Queue::assertPushed(\App\Jobs\QuoteParts\HandleQuotePartsPriceListJob::class, fn ($job) => $job->payload['price_list_id'] === 9);

        $this->postJson('/api/quoteparts/resolve', ['rows' => [['ref' => 1, 'our_code' => 'M28291']]])->assertStatus(401);
    }

    public function test_items_declined_by_a_supplier_queue_the_declines_sync(): void
    {
        $this->deliver(['event' => 'supplier.items_declined', 'supplier' => 'org:7'])->assertStatus(202);

        Queue::assertPushed(\App\Jobs\QuoteParts\SyncQuotePartsDeclinesJob::class);
    }

    public function test_photos_added_to_an_offer_are_queued(): void
    {
        $this->deliver(['event' => 'offer.photos', 'offer_id' => 5186, 'rfq_id' => 42, 'supplier' => 'org:7', 'added' => 2, 'with_price' => false])->assertStatus(202);
        Queue::assertPushed(\App\Jobs\QuoteParts\HandleQuotePartsPhotosJob::class, fn ($job) => [$job->offerId, $job->rfqId, $job->supplierKey, $job->added, $job->withPrice]
            === [5186, 42, 'org:7', 2, false]);

        // Цена из кабинета, без запроса.
        $this->deliver(['event' => 'offer.photos', 'offer_id' => 5187, 'rfq_id' => null, 'added' => 1, 'with_price' => true])->assertStatus(202);
        $this->deliver(['event' => 'offer.photos', 'rfq_id' => 42])->assertStatus(422);
        Queue::assertPushed(\App\Jobs\QuoteParts\HandleQuotePartsPhotosJob::class, 2);
    }

    public function test_unknown_event_is_refused(): void
    {
        $this->deliver(['event' => 'item.deleted', 'rfq_id' => 42])->assertStatus(422);
        $this->deliver(['event' => 'rfq.updated', 'rfq_id' => '42'])->assertStatus(422);

        Queue::assertNothingPushed();
    }
}
