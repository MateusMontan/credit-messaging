<?php

namespace Tests\Feature\Messaging;

use App\Contracts\MessageHandler;
use App\Messaging\ConsumerRunner;
use App\Messaging\IdempotentExecutor;
use App\Messaging\RabbitMq\AmqpEventPublisher;
use App\Messaging\RabbitMq\Topology;
use App\Messaging\RedisIdempotencyStore;
use Illuminate\Support\Str;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

/**
 * Precisa de RabbitMQ e Redis no ar: php artisan test --group=integration
 */
#[Group('integration')]
class ConsumerRunnerIntegrationTest extends TestCase
{
    private AMQPStreamConnection $connection;

    private AMQPChannel $channel;

    private AmqpEventPublisher $publisher;

    private RedisIdempotencyStore $store;

    /** @var array<int, string> */
    private array $claimedKeys = [];

    protected function setUp(): void
    {
        parent::setUp();

        $config = config('rabbitmq');
        $this->connection = new AMQPStreamConnection(
            $config['host'], $config['port'], $config['user'], $config['password'], $config['vhost'],
        );
        $this->channel = $this->connection->channel();

        Topology::declare($this->channel);
        $this->purgeQueues();

        $this->publisher = new AmqpEventPublisher($this->connection->channel(), Topology::EXCHANGE);
        $this->store = new RedisIdempotencyStore();
    }

    protected function tearDown(): void
    {
        foreach ($this->claimedKeys as $key) {
            $this->store->release($key);
        }

        $this->purgeQueues();
        $this->connection->close();

        parent::tearDown();
    }

    private function purgeQueues(): void
    {
        foreach ([...Topology::queues(), ...Topology::deadLetterQueues()] as $queue) {
            $this->channel->queue_purge($queue);
        }
    }

    private function newMessageId(): string
    {
        $id = (string) Str::uuid();
        $this->claimedKeys[] = "contract:{$id}";

        return $id;
    }

    private function runner(MessageHandler $handler): ConsumerRunner
    {
        return new ConsumerRunner(
            $this->connection->channel(),
            new IdempotentExecutor($this->store),
            'contract',
            'contract.q',
            $handler,
        );
    }

    private function handler(array &$handled, ?RuntimeException $failure = null): MessageHandler
    {
        return new class($handled, $failure) implements MessageHandler
        {
            public function __construct(private array &$handled, private ?RuntimeException $failure) {}

            public function handle(array $payload, string $messageId): void
            {
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                $this->handled[] = $messageId;
            }
        };
    }

    public function test_consumes_a_published_message_and_empties_the_queue(): void
    {
        $id = $this->newMessageId();
        $this->publisher->publish('proposta.aprovada', ['proposal_id' => 1], $id);

        $handled = [];
        $processed = $this->runner($this->handler($handled))->consume(maxMessages: 1, idleTimeoutSeconds: 5);

        $this->assertSame(1, $processed);
        $this->assertSame([$id], $handled);
        $this->assertNull($this->channel->basic_get('contract.q'));
        $this->assertNull($this->channel->basic_get('contract.q.dlq'));
    }

    public function test_a_duplicate_delivery_runs_the_effect_only_once(): void
    {
        $id = $this->newMessageId();
        $this->publisher->publish('proposta.aprovada', ['proposal_id' => 1], $id);
        $this->publisher->publish('proposta.aprovada', ['proposal_id' => 1], $id);

        $handled = [];
        $processed = $this->runner($this->handler($handled))->consume(maxMessages: 2, idleTimeoutSeconds: 5);

        $this->assertSame(2, $processed);
        $this->assertSame([$id], $handled);
        $this->assertNull($this->channel->basic_get('contract.q'));
    }

    public function test_a_failing_handler_sends_the_message_to_the_dlq(): void
    {
        $id = $this->newMessageId();
        $this->publisher->publish('proposta.aprovada', ['proposal_id' => 1], $id);

        $handled = [];
        $this->runner($this->handler($handled, new RuntimeException('falhou')))
            ->consume(maxMessages: 1, idleTimeoutSeconds: 5);

        $dead = null;
        for ($i = 0; $i < 20 && $dead === null; $i++) {
            $dead = $this->channel->basic_get('contract.q.dlq', true);
            $dead ?? usleep(100_000);
        }

        $this->assertNotNull($dead, 'a mensagem nao chegou na DLQ');
        $this->assertSame($id, $dead->get('message_id'));
        $this->assertSame([], $handled);
    }
}
