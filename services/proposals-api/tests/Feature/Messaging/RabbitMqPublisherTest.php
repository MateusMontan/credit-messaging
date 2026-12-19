<?php

namespace Tests\Feature\Messaging;

use App\Messaging\RabbitMq\AmqpEventPublisher;
use App\Messaging\RabbitMq\Topology;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

/**
 * Precisa do RabbitMQ no ar: docker compose run --rm proposals-api php artisan test --group=integration
 */
#[Group('integration')]
class RabbitMqPublisherTest extends TestCase
{
    private AMQPStreamConnection $connection;

    private AMQPChannel $channel;

    private AmqpEventPublisher $publisher;

    protected function setUp(): void
    {
        parent::setUp();

        $config = config('rabbitmq');

        $this->connection = new AMQPStreamConnection(
            $config['host'],
            $config['port'],
            $config['user'],
            $config['password'],
            $config['vhost'],
        );
        $this->channel = $this->connection->channel();

        Topology::declare($this->channel);

        $this->purgeQueues();

        $this->publisher = new AmqpEventPublisher($this->connection->channel(), Topology::EXCHANGE);
    }

    protected function tearDown(): void
    {
        // as filas sao as mesmas do ambiente de desenvolvimento: nao deixar sobras
        $this->purgeQueues();
        $this->connection->close();

        parent::tearDown();
    }

    private function purgeQueues(): void
    {
        foreach ([...Topology::queues(), ...Topology::deadLetterQueues(), ...Topology::retryQueues()] as $queue) {
            $this->channel->queue_purge($queue);
        }
    }

    public function test_an_approved_event_reaches_all_four_queues(): void
    {
        $this->publisher->publish('proposta.aprovada', ['proposal_id' => 9], 'msg-123');

        foreach (['contract.q', 'signature.q', 'notification.q', 'audit.q'] as $queue) {
            $message = $this->channel->basic_get($queue, true);

            $this->assertNotNull($message, "{$queue} nao recebeu a mensagem");
            $this->assertSame(['proposal_id' => 9], json_decode($message->getBody(), true));
            $this->assertSame('msg-123', $message->get('message_id'));
            $this->assertSame(AMQPMessage::DELIVERY_MODE_PERSISTENT, $message->get('delivery_mode'));
        }
    }

    public function test_audit_also_receives_other_proposal_events(): void
    {
        $this->publisher->publish('proposta.cancelada', ['proposal_id' => 1], 'msg-456');

        $this->assertNotNull($this->channel->basic_get('audit.q', true));
        $this->assertNull($this->channel->basic_get('contract.q', true));
    }

    public function test_publishing_without_a_bound_queue_fails(): void
    {
        $this->expectException(RuntimeException::class);

        $this->publisher->publish('outro.evento', ['x' => 1], 'msg-789');
    }

    public function test_a_rejected_message_goes_to_the_dead_letter_queue(): void
    {
        $this->publisher->publish('proposta.aprovada', ['proposal_id' => 2], 'msg-dlq');

        $message = $this->channel->basic_get('contract.q');
        $this->channel->basic_nack($message->getDeliveryTag(), false, false);

        $dead = null;
        for ($i = 0; $i < 20 && $dead === null; $i++) {
            $dead = $this->channel->basic_get('contract.q.dlq', true);
            $dead ?? usleep(100_000);
        }

        $this->assertNotNull($dead, 'a mensagem nao chegou na DLQ');
        $this->assertSame('msg-dlq', $dead->get('message_id'));
    }
}
