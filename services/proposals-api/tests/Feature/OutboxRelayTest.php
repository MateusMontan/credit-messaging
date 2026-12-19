<?php

namespace Tests\Feature;

use App\Contracts\EventPublisher;
use App\Messaging\InMemoryEventPublisher;
use App\Messaging\OutboxRelay;
use App\Models\OutboxEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class OutboxRelayTest extends TestCase
{
    use RefreshDatabase;

    private InMemoryEventPublisher $publisher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->publisher = new InMemoryEventPublisher();
        $this->app->instance(EventPublisher::class, $this->publisher);
    }

    private function pendingEvent(array $payload = ['proposal_id' => 1]): OutboxEvent
    {
        return OutboxEvent::create([
            'message_id' => (string) \Illuminate\Support\Str::uuid(),
            'event_type' => 'proposta.aprovada',
            'payload' => $payload,
        ]);
    }

    public function test_publishes_pending_events_and_marks_them_as_published(): void
    {
        $event = $this->pendingEvent(['proposal_id' => 7]);

        $count = $this->app->make(OutboxRelay::class)->publishPending();

        $this->assertSame(1, $count);
        $this->assertCount(1, $this->publisher->published);
        $this->assertSame('proposta.aprovada', $this->publisher->published[0]['routing_key']);
        $this->assertSame($event->message_id, $this->publisher->published[0]['message_id']);
        $this->assertSame(['proposal_id' => 7], $this->publisher->published[0]['payload']);
        $this->assertNotNull($event->fresh()->published_at);
    }

    public function test_does_not_publish_events_that_were_already_published(): void
    {
        $event = $this->pendingEvent();
        $event->update(['published_at' => now()]);

        $count = $this->app->make(OutboxRelay::class)->publishPending();

        $this->assertSame(0, $count);
        $this->assertCount(0, $this->publisher->published);
    }

    public function test_publishes_in_creation_order(): void
    {
        $first = $this->pendingEvent(['proposal_id' => 1]);
        $second = $this->pendingEvent(['proposal_id' => 2]);

        $this->app->make(OutboxRelay::class)->publishPending();

        $this->assertSame(
            [$first->message_id, $second->message_id],
            array_column($this->publisher->published, 'message_id'),
        );
    }

    public function test_respects_the_batch_size(): void
    {
        $this->pendingEvent();
        $this->pendingEvent();
        $this->pendingEvent();

        $count = $this->app->make(OutboxRelay::class)->publishPending(batchSize: 2);

        $this->assertSame(2, $count);
        $this->assertSame(1, OutboxEvent::whereNull('published_at')->count());
    }

    public function test_keeps_the_event_pending_when_publishing_fails(): void
    {
        $event = $this->pendingEvent();
        $this->publisher->failWith(new RuntimeException('broker fora do ar'));

        try {
            $this->app->make(OutboxRelay::class)->publishPending();
            $this->fail('A falha do publisher deveria subir.');
        } catch (RuntimeException) {
            // esperado: o relay nao engole o erro
        }

        $this->assertNull($event->fresh()->published_at);
    }
}
