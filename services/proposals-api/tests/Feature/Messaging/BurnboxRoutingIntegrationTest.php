<?php

namespace Tests\Feature\Messaging;

use App\Contracts\EventPublisher;
use App\Messaging\OutboxRelay;
use App\Messaging\RabbitMq\AmqpEventPublisher;
use App\Messaging\RabbitMq\Topology;
use App\Models\OutboxEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Os eventos do burnbox chegam a auditoria, sem travar a outbox.
 * Precisa do RabbitMQ no ar.
 */
#[Group('integration')]
class BurnboxRoutingIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private AMQPStreamConnection $connection;

    private AMQPChannel $channel;

    protected function setUp(): void
    {
        parent::setUp();

        $config = config('rabbitmq');
        $this->connection = new AMQPStreamConnection(
            $config['host'], $config['port'], $config['user'], $config['password'], $config['vhost'],
        );
        $this->channel = $this->connection->channel();
        Topology::declare($this->channel);
        $this->purge();
    }

    protected function tearDown(): void
    {
        config(['messaging.audit_sink' => 'broker']);
        Topology::declare($this->channel); // devolve os bindings padrao
        $this->purge();
        $this->connection->close();

        parent::tearDown();
    }

    private function purge(): void
    {
        foreach ([...Topology::queues(), ...Topology::deadLetterQueues()] as $queue) {
            $this->channel->queue_purge($queue);
        }
    }

    public function test_a_burnbox_event_in_the_outbox_reaches_only_the_audit_queue(): void
    {
        OutboxEvent::create([
            'message_id' => $id = (string) Str::uuid(),
            'event_type' => 'burnbox.segredo.consumido',
            'payload' => ['ref' => 'abc'],
        ]);
        $publisher = new AmqpEventPublisher($this->connection->channel(), Topology::EXCHANGE);

        $this->assertSame(1, (new OutboxRelay($publisher))->publishPending());

        $this->assertSame($id, $this->channel->basic_get('audit.q', true)?->get('message_id'));
        foreach (['contract.q', 'signature.q', 'notification.q'] as $queue) {
            $this->assertNull($this->channel->basic_get($queue, true), "{$queue} nao deveria receber");
        }
    }

    /** Com a auditoria no Kafka nao ha fila para o evento: ele nao pode ir ao RabbitMQ. */
    public function test_with_kafka_audit_the_event_goes_only_to_kafka(): void
    {
        config(['messaging.audit_sink' => 'kafka']);
        Topology::declare($this->channel);
        Http::fake();

        $this->app->make(EventPublisher::class)->publish('burnbox.segredo.criado', ['ref' => 'abc'], (string) Str::uuid());

        Http::assertSentCount(1);
        $this->assertNull($this->channel->basic_get('audit.q', true));
    }
}
