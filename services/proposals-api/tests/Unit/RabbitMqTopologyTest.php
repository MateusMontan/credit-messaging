<?php

namespace Tests\Unit;

use App\Messaging\RabbitMq\Topology;
use Mockery;
use PhpAmqpLib\Channel\AMQPChannel;
use Tests\TestCase;

class RabbitMqTopologyTest extends TestCase
{
    /** @var array<int, string> "fila <- routing key" */
    private array $bound = [];

    /** @var array<int, string> */
    private array $unbound = [];

    protected function tearDown(): void
    {
        $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
        Mockery::close();
        parent::tearDown();
    }

    public function test_audit_queue_receives_every_proposal_event_by_default(): void
    {
        Topology::declare($this->channel());

        $this->assertContains('audit.q <- proposta.#', $this->bound);
        $this->assertContains('audit.q <- burnbox.#', $this->bound);
        $this->assertSame([], $this->unbound);
    }

    public function test_kafka_audit_sink_unbinds_the_audit_queue(): void
    {
        config(['messaging.audit_sink' => 'kafka']);

        Topology::declare($this->channel());

        $this->assertNotContains('audit.q <- proposta.#', $this->bound);
        $this->assertSame(['audit.q <- proposta.#', 'audit.q <- burnbox.#'], $this->unbound, 'desfaz os bindings criados antes');
        $this->assertContains('contract.q <- proposta.aprovada', $this->bound);
    }

    private function channel(): AMQPChannel
    {
        $channel = Mockery::mock(AMQPChannel::class);
        $channel->shouldReceive('exchange_declare', 'queue_declare');
        $channel->shouldReceive('queue_bind')->andReturnUsing(function (string $queue, string $exchange, string $key): void {
            if ($exchange === Topology::EXCHANGE) {
                $this->bound[] = "{$queue} <- {$key}";
            }
        });
        $channel->shouldReceive('queue_unbind')->andReturnUsing(function (string $queue, string $exchange, string $key): void {
            $this->unbound[] = "{$queue} <- {$key}";
        });

        return $channel;
    }
}
