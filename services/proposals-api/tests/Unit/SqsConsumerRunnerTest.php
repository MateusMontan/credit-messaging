<?php

namespace Tests\Unit;

use App\Contracts\MessageHandler;
use App\Messaging\IdempotentExecutor;
use App\Messaging\InMemoryIdempotencyStore;
use App\Messaging\Sns\SqsConsumerRunner;
use Aws\Sqs\SqsClient;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SqsConsumerRunnerTest extends TestCase
{
    private MockInterface $sqs;

    private object $handler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sqs = Mockery::mock(SqsClient::class);
        $this->handler = new class implements MessageHandler
        {
            public int $calls = 0;

            public bool $fail = false;

            public function handle(array $payload, string $messageId): void
            {
                $this->calls++;

                if ($this->fail) {
                    throw new RuntimeException('falha simulada');
                }
            }
        };
    }

    protected function tearDown(): void
    {
        $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
        Mockery::close();
        parent::tearDown();
    }

    public function test_deletes_the_message_after_the_handler_succeeds(): void
    {
        $this->sqs->shouldReceive('deleteMessage')->once()->with(['QueueUrl' => 'q-url', 'ReceiptHandle' => 'rh']);

        $this->runner()->process($this->message());

        $this->assertSame(1, $this->handler->calls);
    }

    public function test_a_duplicate_is_deleted_without_running_the_handler_again(): void
    {
        $this->sqs->shouldReceive('deleteMessage')->twice();
        $runner = $this->runner();

        $runner->process($this->message());
        $runner->process($this->message());

        $this->assertSame(1, $this->handler->calls);
    }

    public function test_a_failure_postpones_the_message_by_the_backoff_of_its_attempt(): void
    {
        $this->handler->fail = true;
        $this->sqs->shouldReceive('deleteMessage')->never();
        $this->sqs->shouldReceive('changeMessageVisibility')->once()
            ->with(\Mockery::on(fn (array $args) => $args['ReceiptHandle'] === 'rh'
                && $args['VisibilityTimeout'] >= 2 && $args['VisibilityTimeout'] <= 4));

        $this->runner()->process($this->message(receiveCount: 2));
    }

    public function test_the_fifth_failure_returns_the_message_at_once_for_sqs_to_redrive_it(): void
    {
        $this->handler->fail = true;
        $this->sqs->shouldReceive('changeMessageVisibility')->once()
            ->with(['QueueUrl' => 'q-url', 'ReceiptHandle' => 'rh', 'VisibilityTimeout' => 0]);

        $this->runner()->process($this->message(receiveCount: 5));
    }

    public function test_a_message_without_message_id_goes_to_the_dead_letter_queue(): void
    {
        $this->sqs->shouldReceive('sendMessage')->once()->with(['QueueUrl' => 'dlq-url', 'MessageBody' => '{"a":1}']);
        $this->sqs->shouldReceive('deleteMessage')->once();

        $this->runner()->process(['Body' => '{"a":1}', 'ReceiptHandle' => 'rh', 'MessageAttributes' => []]);

        $this->assertSame(0, $this->handler->calls);
    }

    public function test_a_body_that_is_not_json_goes_to_the_dead_letter_queue(): void
    {
        $this->sqs->shouldReceive('sendMessage')->once();
        $this->sqs->shouldReceive('deleteMessage')->once();

        $this->runner()->process($this->message(body: 'isto nao e json'));

        $this->assertSame(0, $this->handler->calls);
    }

    public function test_consume_processes_until_the_max_and_stops_when_idle(): void
    {
        $this->sqs->shouldReceive('receiveMessage')->once()->andReturn(['Messages' => [$this->message()]]);
        $this->sqs->shouldReceive('deleteMessage')->once();

        $this->assertSame(1, $this->runner()->consume(maxMessages: 1));

        $this->sqs->shouldReceive('receiveMessage')->andReturn([]);
        $this->assertSame(0, $this->runner()->consume(idleTimeoutSeconds: 0));
    }

    public function test_stop_ends_the_loop(): void
    {
        $runner = $this->runner();
        $runner->stop();

        $this->assertSame(0, $runner->consume());
    }

    public function test_a_message_still_in_progress_is_postponed_instead_of_deleted(): void
    {
        $store = new InMemoryIdempotencyStore();
        $store->claim('contract:m-1', 10);
        $this->sqs->shouldReceive('deleteMessage')->never();
        $this->sqs->shouldReceive('changeMessageVisibility')->once();

        $this->runner($store)->process($this->message());

        $this->assertSame(0, $this->handler->calls);
    }

    private function runner(?InMemoryIdempotencyStore $store = null): SqsConsumerRunner
    {
        return new SqsConsumerRunner(
            $this->sqs,
            new IdempotentExecutor($store ?? new InMemoryIdempotencyStore()),
            'contract',
            'q-url',
            'dlq-url',
            $this->handler,
        );
    }

    /** @return array<string, mixed> */
    private function message(int $receiveCount = 1, string $body = '{"proposal_id":1}'): array
    {
        return [
            'Body' => $body,
            'ReceiptHandle' => 'rh',
            'Attributes' => ['ApproximateReceiveCount' => (string) $receiveCount],
            'MessageAttributes' => ['message_id' => ['DataType' => 'String', 'StringValue' => 'm-1']],
        ];
    }
}
