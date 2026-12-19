<?php

namespace Tests\Feature\Sns;

use App\Messaging\Sns\AwsClients;
use App\Messaging\Sns\SnsEventPublisher;
use App\Messaging\Sns\SnsTopology;
use Aws\Sqs\SqsClient;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Precisa do LocalStack no ar: docker compose up -d localstack
 */
#[Group('integration')]
class SnsEventPublisherIntegrationTest extends TestCase
{
    private const QUEUES = ['contract-q', 'signature-q', 'notification-q', 'audit-q'];

    private SqsClient $sqs;

    private SnsTopology $topology;

    private SnsEventPublisher $publisher;

    protected function setUp(): void
    {
        parent::setUp();

        config(['messaging.sns.prefix' => 'it-']);
        $sns = AwsClients::sns();
        $this->sqs = AwsClients::sqs();
        $this->topology = new SnsTopology($sns, $this->sqs, 'it-');
        $this->topology->declare();
        $this->purge();

        $this->publisher = new SnsEventPublisher($sns, $this->topology->topicArn());
    }

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    public function test_an_approved_event_reaches_all_four_queues(): void
    {
        $this->publisher->publish('proposta.aprovada', ['proposal_id' => 42], 'msg-1');

        foreach (self::QUEUES as $queue) {
            $message = $this->receive($queue);

            $this->assertNotNull($message, "{$queue} deveria ter recebido o evento");
            $this->assertSame(['proposal_id' => 42], json_decode($message['Body'], true));
            $this->assertSame('msg-1', $message['MessageAttributes']['message_id']['StringValue']);
            $this->assertSame('proposta.aprovada', $message['MessageAttributes']['event_type']['StringValue']);
        }
    }

    public function test_audit_also_receives_other_proposal_events_but_the_workers_do_not(): void
    {
        $this->publisher->publish('proposta.rejeitada', ['proposal_id' => 7], 'msg-2');

        $this->assertNotNull($this->receive('audit-q'), 'a auditoria assina proposta.#');

        foreach (['contract-q', 'signature-q', 'notification-q'] as $queue) {
            $this->assertNull($this->receive($queue), "{$queue} so assina proposta.aprovada");
        }
    }

    private function receive(string $queue): ?array
    {
        $url = $this->sqs->getQueueUrl(['QueueName' => "it-{$queue}"])['QueueUrl'];
        $result = $this->sqs->receiveMessage([
            'QueueUrl' => $url,
            'MaxNumberOfMessages' => 1,
            'WaitTimeSeconds' => 2,
            'MessageAttributeNames' => ['All'],
        ]);

        return $result['Messages'][0] ?? null;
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
