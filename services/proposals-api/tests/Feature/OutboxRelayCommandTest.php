<?php

namespace Tests\Feature;

use App\Contracts\EventPublisher;
use App\Messaging\InMemoryEventPublisher;
use App\Models\Proposal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OutboxRelayCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_once_publishes_the_pending_events_and_exits(): void
    {
        $publisher = new InMemoryEventPublisher();
        $this->app->instance(EventPublisher::class, $publisher);

        $proposal = Proposal::factory()->create();
        $this->postJson("/api/proposals/{$proposal->id}/approve")->assertOk();

        $this->artisan('outbox:relay', ['--once' => true])
            ->expectsOutputToContain('1 evento(s) publicado(s)')
            ->assertSuccessful();

        $this->assertCount(1, $publisher->published);
        $this->assertSame('proposta.aprovada', $publisher->published[0]['routing_key']);
    }

    public function test_fails_with_a_non_zero_exit_code_when_the_publisher_fails(): void
    {
        $publisher = new InMemoryEventPublisher();
        $publisher->failWith(new \RuntimeException('broker fora do ar'));
        $this->app->instance(EventPublisher::class, $publisher);

        $proposal = Proposal::factory()->create();
        $this->postJson("/api/proposals/{$proposal->id}/approve")->assertOk();

        $this->artisan('outbox:relay', ['--once' => true])
            ->expectsOutputToContain('broker fora do ar')
            ->assertFailed();
    }
}
