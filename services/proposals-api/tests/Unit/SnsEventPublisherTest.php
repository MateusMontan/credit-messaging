<?php

namespace Tests\Unit;

use App\Messaging\Sns\SnsEventPublisher;
use Aws\Sns\SnsClient;
use Mockery;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SnsEventPublisherTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
        Mockery::close();
        parent::tearDown();
    }

    public function test_publishes_the_payload_with_the_event_type_and_message_id_as_attributes(): void
    {
        $sns = Mockery::mock(SnsClient::class);
        $sns->shouldReceive('publish')->once()->with([
            'TopicArn' => 'arn:topic',
            'Message' => '{"proposal_id":42}',
            'MessageAttributes' => [
                'event_type' => ['DataType' => 'String', 'StringValue' => 'proposta.aprovada'],
                'message_id' => ['DataType' => 'String', 'StringValue' => 'msg-1'],
            ],
        ]);

        (new SnsEventPublisher($sns, 'arn:topic'))->publish('proposta.aprovada', ['proposal_id' => 42], 'msg-1');
    }

    public function test_lets_the_error_rise_when_sns_refuses_so_the_relay_does_not_mark_it_published(): void
    {
        $sns = Mockery::mock(SnsClient::class);
        $sns->shouldReceive('publish')->andThrow(new RuntimeException('SNS fora do ar'));

        $this->expectException(RuntimeException::class);

        (new SnsEventPublisher($sns, 'arn:topic'))->publish('proposta.aprovada', [], 'msg-1');
    }
}
