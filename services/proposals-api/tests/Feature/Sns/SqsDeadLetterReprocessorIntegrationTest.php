<?php

namespace Tests\Feature\Sns;

use App\Messaging\Sns\AwsClients;
use App\Messaging\Sns\SnsTopology;
use App\Messaging\Sns\SqsDeadLetterReprocessor;
use Aws\Sqs\SqsClient;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Precisa do LocalStack no ar: docker compose up -d localstack
 */
#[Group('integration')]
class SqsDeadLetterReprocessorIntegrationTest extends TestCase
{
    private SqsClient $sqs;

    private SnsTopology $topology;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sqs = AwsClients::sqs();
        $this->topology = new SnsTopology(AwsClients::sns(), $this->sqs, 'it-');
        $this->topology->declare();
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    public function test_moves_dead_letters_back_to_the_original_queue_keeping_the_message_id(): void
    {
        $this->sqs->sendMessage([
            'QueueUrl' => $this->url('it-signature-q-dlq'),
            'MessageBody' => '{"proposal_id":9}',
            'MessageAttributes' => ['message_id' => ['DataType' => 'String', 'StringValue' => 'm-9']],
        ]);

        $moved = (new SqsDeadLetterReprocessor($this->sqs, $this->topology))->reprocess('signature.q');

        $this->assertSame(1, $moved);

        $message = $this->sqs->receiveMessage([
            'QueueUrl' => $this->url('it-signature-q'),
            'WaitTimeSeconds' => 2,
            'MessageAttributeNames' => ['All'],
        ])['Messages'][0] ?? null;

        $this->assertNotNull($message);
        $this->assertSame('{"proposal_id":9}', $message['Body']);
        $this->assertSame('m-9', $message['MessageAttributes']['message_id']['StringValue']);
        $this->assertSame(0, (new SqsDeadLetterReprocessor($this->sqs, $this->topology))->reprocess('signature.q'), 'a DLQ ficou vazia');
    }

    public function test_respects_the_limit(): void
    {
        foreach ([1, 2, 3] as $n) {
            $this->sqs->sendMessage(['QueueUrl' => $this->url('it-contract-q-dlq'), 'MessageBody' => "{\"n\":{$n}}"]);
        }

        $this->assertSame(2, (new SqsDeadLetterReprocessor($this->sqs, $this->topology))->reprocess('contract.q', 2));
    }

    private function url(string $name): string
    {
        return $this->sqs->getQueueUrl(['QueueName' => $name])['QueueUrl'];
    }

    private function purge(): void
    {
        foreach (['contract-q', 'signature-q', 'notification-q', 'audit-q'] as $queue) {
            foreach ([$queue, "{$queue}-dlq"] as $name) {
                $this->sqs->purgeQueue(['QueueUrl' => $this->url("it-{$name}")]);
            }
        }
    }
}
