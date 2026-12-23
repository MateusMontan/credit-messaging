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
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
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
        foreach ([...Topology::queues(), ...Topology::deadLetterQueues(), ...Topology::retryQueues()] as $queue) {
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

    public function test_a_failure_is_retried_after_the_backoff_and_then_succeeds(): void
    {
        $id = $this->newMessageId();
        $this->publisher->publish('proposta.aprovada', ['proposal_id' => 1], $id);

        $attempts = [];
        $flaky = new class($attempts) implements MessageHandler
        {
            public function __construct(private array &$attempts) {}

            public function handle(array $payload, string $messageId): void
            {
                $this->attempts[] = microtime(true);

                if (count($this->attempts) === 1) {
                    throw new RuntimeException('falha temporaria');
                }
            }
        };

        // 1a entrega falha; a 2a chega depois de 1 a 2 s (jitter entre as filas contract.q.retry.1*)
        $processed = $this->runner($flaky)->consume(maxMessages: 2, idleTimeoutSeconds: 10);

        $this->assertSame(2, $processed);
        $this->assertCount(2, $attempts);
        $this->assertGreaterThanOrEqual(0.8, $attempts[1] - $attempts[0], 'o backoff nao esperou');
        $this->assertNull($this->channel->basic_get('contract.q.dlq'));
    }

    public function test_the_fifth_failure_sends_the_message_to_the_dlq(): void
    {
        $id = $this->newMessageId();

        // mensagem que ja falhou 4 vezes: a proxima falha esgota as tentativas
        $message = new AMQPMessage('{"proposal_id":1}', [
            'message_id' => $id,
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'application_headers' => new AMQPTable(['x-attempt' => 4]),
        ]);
        $this->channel->basic_publish($message, '', 'contract.q');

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
