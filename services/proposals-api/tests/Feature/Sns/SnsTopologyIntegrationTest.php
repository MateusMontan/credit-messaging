<?php

namespace Tests\Feature\Sns;

use App\Messaging\Sns\AwsClients;
use App\Messaging\Sns\SnsEventPublisher;
use App\Messaging\Sns\SnsTopology;
use Aws\Sns\SnsClient;
use Aws\Sqs\SqsClient;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Precisa do LocalStack no ar: docker compose up -d localstack
 */
#[Group('integration')]
class SnsTopologyIntegrationTest extends TestCase
{
    private SnsClient $sns;

    private SqsClient $sqs;

    private SnsTopology $topology;

    protected function setUp(): void
    {
        parent::setUp();

        config(['messaging.sns.prefix' => 'it-']);
        $this->sns = AwsClients::sns();
        $this->sqs = AwsClients::sqs();
        $this->topology = new SnsTopology($this->sns, $this->sqs, 'it-');
        $this->topology->declare();
    }

    public function test_declares_the_four_queues_with_their_dead_letter_queues(): void
    {
        foreach (['contract-q', 'signature-q', 'notification-q', 'audit-q'] as $queue) {
            $url = $this->sqs->getQueueUrl(['QueueName' => "it-{$queue}"])['QueueUrl'];
            $dlqUrl = $this->sqs->getQueueUrl(['QueueName' => "it-{$queue}-dlq"])['QueueUrl'];

            $attributes = $this->sqs->getQueueAttributes(['QueueUrl' => $url, 'AttributeNames' => ['All']])['Attributes'];
            $redrive = json_decode($attributes['RedrivePolicy'], true);

            $this->assertSame(5, (int) $redrive['maxReceiveCount'], "{$queue} deveria ir para a DLQ na 5a recepcao");
            $this->assertStringEndsWith("it-{$queue}-dlq", $redrive['deadLetterTargetArn']);
            $this->assertNotEmpty($dlqUrl);
        }
    }

    public function test_declaring_twice_is_harmless(): void
    {
        $this->topology->declare();
        $this->topology->declare();

        $subscriptions = $this->sns->listSubscriptionsByTopic([
            'TopicArn' => $this->topology->topicArn(),
        ])['Subscriptions'];

        $this->assertCount(4, $subscriptions, 'cada fila deve ter uma unica assinatura');
    }

    public function test_a_burnbox_event_reaches_the_audit_queue(): void
    {
        $url = $this->sqs->getQueueUrl(['QueueName' => 'it-audit-q'])['QueueUrl'];
        $this->sqs->purgeQueue(['QueueUrl' => $url]);

        (new SnsEventPublisher($this->sns, $this->topology->topicArn()))
            ->publish('burnbox.segredo.consumido', ['ref' => 'abc'], 'msg-burnbox');

        $messages = $this->sqs->receiveMessage([
            'QueueUrl' => $url, 'WaitTimeSeconds' => 5, 'MessageAttributeNames' => ['All'],
        ])['Messages'] ?? [];

        $this->assertCount(1, $messages);
        $this->assertSame('msg-burnbox', $messages[0]['MessageAttributes']['message_id']['StringValue']);
        $this->sqs->purgeQueue(['QueueUrl' => $url]);
    }

    public function test_subscriptions_use_raw_delivery_and_filter_by_event_type(): void
    {
        $subscriptions = $this->sns->listSubscriptionsByTopic([
            'TopicArn' => $this->topology->topicArn(),
        ])['Subscriptions'];

        foreach ($subscriptions as $subscription) {
            $attributes = $this->sns->getSubscriptionAttributes([
                'SubscriptionArn' => $subscription['SubscriptionArn'],
            ])['Attributes'];

            $this->assertSame('true', $attributes['RawMessageDelivery']);

            $isAudit = str_ends_with($subscription['Endpoint'], 'it-audit-q');
            $filter = json_decode($attributes['FilterPolicy'] ?? 'null', true);

            if ($isAudit) {
                $this->assertSame(['event_type' => [['prefix' => 'proposta.'], ['prefix' => 'burnbox.']]], $filter);
            } else {
                $this->assertSame(['event_type' => ['proposta.aprovada']], $filter);
            }
        }
    }
}
