<?php

namespace Tests\Feature\Sns;

use App\Contracts\MessageHandler;
use App\Messaging\IdempotentExecutor;
use App\Messaging\InMemoryIdempotencyStore;
use App\Messaging\Sns\AwsClients;
use App\Messaging\Sns\SnsEventPublisher;
use App\Messaging\Sns\SnsTopology;
use App\Messaging\Sns\SqsConsumerRunner;
use Aws\Sqs\SqsClient;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

/**
 * Precisa do LocalStack no ar: docker compose up -d localstack
 */
#[Group('integration')]
class SqsConsumerRunnerIntegrationTest extends TestCase
{
    private const QUEUES = ['contract-q', 'signature-q', 'notification-q', 'audit-q'];

    private SqsClient $sqs;

    private SnsEventPublisher $publisher;

    private string $queueUrl;

    private string $dlqUrl;

    protected function setUp(): void
    {
        parent::setUp();

        $sns = AwsClients::sns();
        $this->sqs = AwsClients::sqs();
        $topology = new SnsTopology($sns, $this->sqs, 'it-');
        $topology->declare();
        $this->purge();

        $this->publisher = new SnsEventPublisher($sns, $topology->topicArn());
        $this->queueUrl = $this->sqs->getQueueUrl(['QueueName' => 'it-contract-q'])['QueueUrl'];
        $this->dlqUrl = $this->sqs->getQueueUrl(['QueueName' => 'it-contract-q-dlq'])['QueueUrl'];
    }

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    public function test_processes_a_message_and_deletes_it(): void
    {
        $handler = $this->handler();
        $this->publisher->publish('proposta.aprovada', ['proposal_id' => 1], 'm-1');

        $processed = $this->runner($handler)->consume(maxMessages: 1, idleTimeoutSeconds: 10);

        $this->assertSame(1, $processed);
        $this->assertSame([['proposal_id' => 1]], $handler->payloads);
        $this->assertSame(0, $this->depth($this->queueUrl), 'a mensagem deve ser apagada depois do efeito');
    }

    public function test_a_redelivered_message_runs_the_effect_once(): void
    {
        $handler = $this->handler();
        $runner = $this->runner($handler);
        $this->publisher->publish('proposta.aprovada', ['proposal_id' => 1], 'same-id');
        $this->publisher->publish('proposta.aprovada', ['proposal_id' => 1], 'same-id');

        $runner->consume(maxMessages: 2, idleTimeoutSeconds: 10);

        $this->assertCount(1, $handler->payloads);
    }

    public function test_retries_after_failures_and_then_succeeds(): void
    {
        $handler = $this->handler(failTimes: 2);
        $this->publisher->publish('proposta.aprovada', ['proposal_id' => 1], 'm-retry');

        $this->runner($handler)->consume(maxMessages: 3, idleTimeoutSeconds: 15);

        $this->assertSame(3, $handler->calls, '2 falhas e 1 sucesso');
        $this->assertCount(1, $handler->payloads);
        $this->assertSame(0, $this->depth($this->dlqUrl));
    }

    public function test_goes_to_the_dead_letter_queue_after_five_failures(): void
    {
        $handler = $this->handler(failTimes: 99);
        $this->publisher->publish('proposta.aprovada', ['proposal_id' => 1], 'm-dlq');

        $this->runner($handler)->consume(idleTimeoutSeconds: 12);

        $this->assertSame(5, $handler->calls, 'exatamente 5 tentativas');
        $this->assertSame(1, $this->depth($this->dlqUrl));
        $this->assertSame(0, $this->depth($this->queueUrl));
    }

    public function test_an_invalid_message_goes_straight_to_the_dead_letter_queue(): void
    {
        $handler = $this->handler();
        $this->sqs->sendMessage(['QueueUrl' => $this->queueUrl, 'MessageBody' => 'isto nao e json']);

        $this->runner($handler)->consume(idleTimeoutSeconds: 4);

        $this->assertSame(0, $handler->calls);
        $this->assertSame(1, $this->depth($this->dlqUrl));
        $this->assertSame(0, $this->depth($this->queueUrl));
    }

    private function runner(MessageHandler $handler): SqsConsumerRunner
    {
        return new SqsConsumerRunner(
            $this->sqs,
            new IdempotentExecutor(new InMemoryIdempotencyStore()),
            'contract',
            $this->queueUrl,
            $this->dlqUrl,
            $handler,
            delaysSeconds: [1, 1, 1, 1],
        );
    }

    private function handler(int $failTimes = 0): object
    {
        return new class($failTimes) implements MessageHandler
        {
            public int $calls = 0;

            /** @var array<int, array<string, mixed>> */
            public array $payloads = [];

            public function __construct(private readonly int $failTimes) {}

            public function handle(array $payload, string $messageId): void
            {
                $this->calls++;

                if ($this->calls <= $this->failTimes) {
                    throw new RuntimeException('falha simulada');
                }

                $this->payloads[] = $payload;
            }
        };
    }

    /** Mensagens na fila, incluindo as invisiveis (em atraso de retry). */
    private function depth(string $queueUrl): int
    {
        $attributes = $this->sqs->getQueueAttributes([
            'QueueUrl' => $queueUrl,
            'AttributeNames' => ['ApproximateNumberOfMessages', 'ApproximateNumberOfMessagesNotVisible'],
        ])['Attributes'];

        return (int) $attributes['ApproximateNumberOfMessages'] + (int) $attributes['ApproximateNumberOfMessagesNotVisible'];
    }

    private function purge(): void
    {
        foreach (self::QUEUES as $queue) {
            foreach ([$queue, "{$queue}-dlq"] as $name) {
                $this->sqs->purgeQueue(['QueueUrl' => $this->sqs->getQueueUrl(['QueueName' => "it-{$name}"])['QueueUrl']]);
            }
        }
    }
}
