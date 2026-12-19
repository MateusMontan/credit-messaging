<?php

namespace Tests\Unit;

use App\Messaging\RabbitMq\DeadLetterReprocessor;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DeadLetterReprocessorTest extends TestCase
{
    private AMQPChannel&MockObject $channel;

    protected function setUp(): void
    {
        $this->channel = $this->createMock(AMQPChannel::class);
    }

    private function deadMessage(int $tag): AMQPMessage
    {
        $message = new AMQPMessage('{"proposal_id":1}', [
            'message_id' => "msg-{$tag}",
            'content_type' => 'application/json',
            'application_headers' => new AMQPTable(['x-attempt' => 4, 'x-death' => [['count' => 1]], 'correlation_id' => 'abc']),
        ]);
        $message->setChannel($this->channel);
        $message->setDeliveryTag($tag);

        return $message;
    }

    public function test_moves_every_dead_message_back_to_the_original_queue(): void
    {
        $this->channel->method('basic_get')
            ->with('contract.q.dlq', false)
            ->willReturnOnConsecutiveCalls($this->deadMessage(1), $this->deadMessage(2), null);

        $published = [];
        $this->channel->expects($this->exactly(2))->method('basic_publish')
            ->willReturnCallback(function (AMQPMessage $message, string $exchange, string $routingKey) use (&$published) {
                $published[] = [$message, $exchange, $routingKey];
            });
        $this->channel->expects($this->exactly(2))->method('basic_ack');

        $count = (new DeadLetterReprocessor($this->channel))->reprocess('contract.q');

        $this->assertSame(2, $count);
        $this->assertSame('', $published[0][1]);
        $this->assertSame('contract.q', $published[0][2]);
        $this->assertSame('msg-1', $published[0][0]->get('message_id'));
    }

    public function test_resets_the_attempt_counter_but_keeps_other_headers(): void
    {
        $this->channel->method('basic_get')->willReturnOnConsecutiveCalls($this->deadMessage(1), null);

        $headers = null;
        $this->channel->method('basic_publish')
            ->willReturnCallback(function (AMQPMessage $message) use (&$headers) {
                $headers = $message->get('application_headers')->getNativeData();
            });

        (new DeadLetterReprocessor($this->channel))->reprocess('contract.q');

        $this->assertArrayNotHasKey('x-attempt', $headers);
        $this->assertArrayNotHasKey('x-death', $headers);
        $this->assertSame('abc', $headers['correlation_id']);
    }

    public function test_respects_the_limit(): void
    {
        $this->channel->method('basic_get')->willReturn($this->deadMessage(1));
        $this->channel->expects($this->exactly(1))->method('basic_publish');

        $count = (new DeadLetterReprocessor($this->channel))->reprocess('contract.q', max: 1);

        $this->assertSame(1, $count);
    }

    public function test_an_empty_dlq_reprocesses_nothing(): void
    {
        $this->channel->method('basic_get')->willReturn(null);
        $this->channel->expects($this->never())->method('basic_publish');

        $this->assertSame(0, (new DeadLetterReprocessor($this->channel))->reprocess('contract.q'));
    }
}
