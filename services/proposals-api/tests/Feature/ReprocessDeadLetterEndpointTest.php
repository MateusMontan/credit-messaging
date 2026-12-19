<?php

namespace Tests\Feature;

use App\Messaging\RabbitMq\DeadLetterReprocessor;
use Mockery\MockInterface;
use Tests\TestCase;

class ReprocessDeadLetterEndpointTest extends TestCase
{
    public function test_reprocesses_the_dlq_of_a_known_queue(): void
    {
        $this->mock(DeadLetterReprocessor::class, function (MockInterface $mock) {
            $mock->shouldReceive('reprocess')->once()->with('contract.q', 100)->andReturn(3);
        });

        $this->postJson('/api/dlq/contract.q/reprocess')
            ->assertOk()
            ->assertJson(['queue' => 'contract.q', 'reprocessed' => 3]);
    }

    public function test_unknown_queue_returns_not_found(): void
    {
        $this->mock(DeadLetterReprocessor::class, function (MockInterface $mock) {
            $mock->shouldReceive('reprocess')->never();
        });

        $this->postJson('/api/dlq/inexistente.q/reprocess')->assertNotFound();
    }
}
