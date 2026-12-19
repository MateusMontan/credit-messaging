<?php

namespace Tests\Unit;

use App\Contracts\MessageHandler;
use App\Messaging\ConsumerRunner;
use App\Messaging\IdempotentExecutor;
use App\Messaging\InMemoryIdempotencyStore;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ConsumerRunnerTest extends TestCase
{
    private AMQPChannel&MockObject $channel;

    private InMemoryIdempotencyStore $store;

    protected function setUp(): void
    {
        $this->channel = $this->createMock(AMQPChannel::class);
        $this->store = new InMemoryIdempotencyStore();
    }

    private function runner(MessageHandler $handler): ConsumerRunner
    {
        return new ConsumerRunner(
            $this->channel,
            new IdempotentExecutor($this->store),
            'contract',
            'contract.q',
            $handler,
        );
    }

    private function message(string $body, ?string $messageId = 'msg-1', int $tag = 1): AMQPMessage
    {
        $properties = $messageId === null ? [] : ['message_id' => $messageId];

        $message = new AMQPMessage($body, $properties);
        $message->setChannel($this->channel);
        $message->setDeliveryTag($tag);

        return $message;
    }

    private function recordingHandler(array &$calls, ?RuntimeException $failure = null): MessageHandler
    {
        return new class($calls, $failure) implements MessageHandler
        {
            public function __construct(private array &$calls, private ?RuntimeException $failure) {}

            public function handle(array $payload, string $messageId): void
            {
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                $this->calls[] = [$payload, $messageId];
            }
        };
    }

    public function test_acks_the_message_after_the_handler_succeeds(): void
    {
        $calls = [];
        $this->channel->expects($this->once())->method('basic_ack')->with(1, false);
        $this->channel->expects($this->never())->method('basic_nack');

        $this->runner($this->recordingHandler($calls))
            ->process($this->message('{"proposal_id":5}'));

        $this->assertSame([[['proposal_id' => 5], 'msg-1']], $calls);
    }

    public function test_acks_a_duplicate_without_running_the_handler_again(): void
    {
        $calls = [];
        $runner = $this->runner($this->recordingHandler($calls));

        $this->channel->expects($this->exactly(2))->method('basic_ack');
        $this->channel->expects($this->never())->method('basic_nack');

        $runner->process($this->message('{"proposal_id":5}', 'msg-1', 1));
        $runner->process($this->message('{"proposal_id":5}', 'msg-1', 2));

        $this->assertCount(1, $calls);
    }

    public function test_nacks_without_requeue_when_the_handler_fails(): void
    {
        $calls = [];
        $this->channel->expects($this->never())->method('basic_ack');
        $this->channel->expects($this->once())->method('basic_nack')->with(1, false, false);

        $this->runner($this->recordingHandler($calls, new RuntimeException('falhou')))
            ->process($this->message('{"proposal_id":5}'));
    }

    public function test_a_failed_message_can_be_processed_again_after_redelivery(): void
    {
        $ignored = [];
        $failing = $this->recordingHandler($ignored, new RuntimeException('falhou'));
        $this->runner($failing)->process($this->message('{"proposal_id":5}', 'msg-1', 1));

        $calls = [];
        $this->runner($this->recordingHandler($calls))
            ->process($this->message('{"proposal_id":5}', 'msg-1', 2));

        $this->assertCount(1, $calls);
    }

    public function test_nacks_a_message_with_invalid_json(): void
    {
        $calls = [];
        $this->channel->expects($this->once())->method('basic_nack')->with(1, false, false);

        $this->runner($this->recordingHandler($calls))->process($this->message('nao e json'));

        $this->assertSame([], $calls);
    }

    public function test_nacks_a_message_without_message_id(): void
    {
        $calls = [];
        $this->channel->expects($this->once())->method('basic_nack')->with(1, false, false);

        $this->runner($this->recordingHandler($calls))
            ->process($this->message('{"proposal_id":5}', messageId: null));

        $this->assertSame([], $calls);
    }
}
