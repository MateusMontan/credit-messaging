<?php

namespace Tests\Unit;

use App\Messaging\Sns\SnsTopology;
use App\Messaging\Sns\SqsDeadLetterReprocessor;
use Aws\Sns\SnsClient;
use Aws\Sqs\SqsClient;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\TestCase;

class SqsDeadLetterReprocessorTest extends TestCase
{
    private MockInterface $sqs;

    private SqsDeadLetterReprocessor $reprocessor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sqs = Mockery::mock(SqsClient::class);
        $this->sqs->shouldReceive('getQueueUrl')->with(['QueueName' => 'signature-q'])->andReturn(['QueueUrl' => 'src-url']);
        $this->sqs->shouldReceive('getQueueUrl')->with(['QueueName' => 'signature-q-dlq'])->andReturn(['QueueUrl' => 'dlq-url']);

        $this->reprocessor = new SqsDeadLetterReprocessor(
            $this->sqs,
            new SnsTopology(Mockery::mock(SnsClient::class), $this->sqs),
        );
    }

    protected function tearDown(): void
    {
        $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
        Mockery::close();
        parent::tearDown();
    }

    public function test_sends_each_dead_letter_back_with_its_attributes_and_only_then_deletes_it(): void
    {
        $this->sqs->shouldReceive('receiveMessage')->twice()->andReturn(
            ['Messages' => [[
                'Body' => '{"proposal_id":9}',
                'ReceiptHandle' => 'rh-9',
                'MessageAttributes' => ['message_id' => ['DataType' => 'String', 'StringValue' => 'm-9', 'Extra' => 'x']],
            ]]],
            [],
        );
        $this->sqs->shouldReceive('sendMessage')->once()->ordered()->with([
            'QueueUrl' => 'src-url',
            'MessageBody' => '{"proposal_id":9}',
            'MessageAttributes' => ['message_id' => ['DataType' => 'String', 'StringValue' => 'm-9']],
        ]);
        $this->sqs->shouldReceive('deleteMessage')->once()->ordered()->with(['QueueUrl' => 'dlq-url', 'ReceiptHandle' => 'rh-9']);

        $this->assertSame(1, $this->reprocessor->reprocess('signature.q'));
    }

    public function test_a_message_without_attributes_is_sent_without_them(): void
    {
        $this->sqs->shouldReceive('receiveMessage')->once()->andReturn(['Messages' => [['Body' => 'x', 'ReceiptHandle' => 'rh']]]);
        $this->sqs->shouldReceive('sendMessage')->once()->with(['QueueUrl' => 'src-url', 'MessageBody' => 'x']);
        $this->sqs->shouldReceive('deleteMessage')->once();

        $this->assertSame(1, $this->reprocessor->reprocess('signature.q', 1));
    }
}
