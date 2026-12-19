<?php

namespace Tests\Unit;

use App\Messaging\Sns\SnsTopology;
use Aws\Sns\SnsClient;
use Aws\Sqs\SqsClient;
use Mockery;
use Tests\TestCase;

class SnsTopologyTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $queues = [];

    /** @var array<string, array<string, string>> */
    private array $subscriptionAttributes = [];

    protected function tearDown(): void
    {
        $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
        Mockery::close();
        parent::tearDown();
    }

    public function test_names_use_dashes_and_the_prefix(): void
    {
        $topology = new SnsTopology(Mockery::mock(SnsClient::class), Mockery::mock(SqsClient::class), 'it-');

        $this->assertSame('it-contract-q', $topology->queueName('contract.q'));
        $this->assertSame('it-contract-q-dlq', $topology->deadLetterQueueName('contract.q'));
    }

    public function test_declare_creates_dlqs_redrive_and_one_filtered_raw_subscription_per_queue(): void
    {
        $this->topology()->declare();

        $this->assertEqualsCanonicalizing(
            ['contract-q', 'contract-q-dlq', 'signature-q', 'signature-q-dlq', 'notification-q', 'notification-q-dlq', 'audit-q', 'audit-q-dlq'],
            array_keys($this->queues),
        );

        foreach (['contract-q', 'signature-q', 'notification-q', 'audit-q'] as $queue) {
            $redrive = json_decode($this->queues[$queue]['RedrivePolicy'], true);
            $this->assertSame('5', $redrive['maxReceiveCount'], "{$queue} vai para a DLQ na 5a recepcao");
            $this->assertSame("arn:{$queue}-dlq", $redrive['deadLetterTargetArn']);
            $this->assertArrayNotHasKey('RedrivePolicy', $this->queues["{$queue}-dlq"] ?? []);
        }

        foreach (['contract-q', 'signature-q', 'notification-q'] as $queue) {
            $this->assertSame('true', $this->subscriptionAttributes["arn:{$queue}"]['RawMessageDelivery']);
            $this->assertSame(
                ['event_type' => ['proposta.aprovada']],
                json_decode($this->subscriptionAttributes["arn:{$queue}"]['FilterPolicy'], true),
                "{$queue} so recebe proposta.aprovada",
            );
        }

        $this->assertSame(
            ['event_type' => [['prefix' => 'proposta.']]],
            json_decode($this->subscriptionAttributes['arn:audit-q']['FilterPolicy'], true),
            'a auditoria recebe tudo que comeca com proposta.',
        );
    }

    private function topology(): SnsTopology
    {
        $sqs = Mockery::mock(SqsClient::class);
        $sqs->shouldReceive('createQueue')->andReturnUsing(function (array $args): array {
            $this->queues[$args['QueueName']] = $args['Attributes'] ?? [];

            return ['QueueUrl' => 'url/'.$args['QueueName']];
        });
        $sqs->shouldReceive('getQueueAttributes')->andReturnUsing(fn (array $args): array => [
            'Attributes' => ['QueueArn' => 'arn:'.basename($args['QueueUrl'])],
        ]);

        $sns = Mockery::mock(SnsClient::class);
        $sns->shouldReceive('createTopic')->andReturn(['TopicArn' => 'arn:topic']);
        $sns->shouldReceive('subscribe')->andReturnUsing(fn (array $args): array => [
            'SubscriptionArn' => 'sub:'.$args['Endpoint'],
        ]);
        $sns->shouldReceive('setSubscriptionAttributes')->andReturnUsing(function (array $args): array {
            $endpoint = substr($args['SubscriptionArn'], strlen('sub:'));
            $this->subscriptionAttributes[$endpoint][$args['AttributeName']] = $args['AttributeValue'];

            return [];
        });

        return new SnsTopology($sns, $sqs);
    }
}
