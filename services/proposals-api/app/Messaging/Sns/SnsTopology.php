<?php

namespace App\Messaging\Sns;

use App\Messaging\RabbitMq\Topology;
use App\Messaging\RetryPolicy;
use Aws\Sns\SnsClient;
use Aws\Sqs\SqsClient;

/**
 * A mesma topologia da fase 1, em SNS + SQS:
 *
 *   exchange topic "proposals"      -> topico SNS "proposals"
 *   binding por routing key         -> assinatura SQS com filter policy em event_type
 *   fila + DLX + DLQ + filas retry  -> fila SQS com redrive policy (maxReceiveCount = 5)
 *
 * Nao existem filas de retry: o backoff e feito mudando o visibility timeout da mensagem.
 * Declarar e idempotente.
 */
class SnsTopology
{
    public function __construct(
        private readonly SnsClient $sns,
        private readonly SqsClient $sqs,
        private readonly string $prefix = '',
        private readonly string $topic = 'proposals',
    ) {}

    /** "contract.q" -> "contract-q" (SQS nao aceita ponto no nome). */
    public function queueName(string $logicalQueue): string
    {
        return $this->prefix.str_replace('.', '-', $logicalQueue);
    }

    public function deadLetterQueueName(string $logicalQueue): string
    {
        return $this->queueName($logicalQueue).'-dlq';
    }

    public function topicArn(): string
    {
        return $this->sns->createTopic(['Name' => $this->prefix.$this->topic])['TopicArn'];
    }

    public function declare(): void
    {
        $topicArn = $this->topicArn();

        foreach (Topology::bindings() as $logicalQueue => $routingKeys) {
            $dlqArn = $this->createQueue($this->deadLetterQueueName($logicalQueue), []);

            $queueName = $this->queueName($logicalQueue);
            $queueArn = $this->createQueue($queueName, [
                'VisibilityTimeout' => '30',
                'RedrivePolicy' => json_encode([
                    'deadLetterTargetArn' => $dlqArn,
                    'maxReceiveCount' => (string) RetryPolicy::MAX_ATTEMPTS,
                ]),
                // permite que o topico entregue na fila (a AWS exige; o LocalStack aceita)
                'Policy' => json_encode([
                    'Version' => '2012-10-17',
                    'Statement' => [[
                        'Effect' => 'Allow',
                        'Principal' => ['Service' => 'sns.amazonaws.com'],
                        'Action' => 'sqs:SendMessage',
                        'Resource' => $this->arnFor($queueName),
                        'Condition' => ['ArnEquals' => ['aws:SourceArn' => $topicArn]],
                    ]],
                ]),
            ]);

            // fila sem routing keys (auditoria em Kafka): fica sem assinatura
            if ($routingKeys === []) {
                $this->unsubscribe($topicArn, $queueArn);

                continue;
            }

            $subscriptionArn = $this->sns->subscribe([
                'TopicArn' => $topicArn,
                'Protocol' => 'sqs',
                'Endpoint' => $queueArn,
                'ReturnSubscriptionArn' => true,
            ])['SubscriptionArn'];

            $this->setSubscriptionAttribute($subscriptionArn, 'RawMessageDelivery', 'true');
            $this->setSubscriptionAttribute($subscriptionArn, 'FilterPolicy', json_encode($this->filterFor($routingKeys)));
        }
    }

    /** Assinaturas sobrevivem ao redeploy: remove a que um setup anterior criou para a fila. */
    private function unsubscribe(string $topicArn, string $queueArn): void
    {
        $args = ['TopicArn' => $topicArn];

        do {
            $page = $this->sns->listSubscriptionsByTopic($args);

            foreach ($page['Subscriptions'] as $subscription) {
                if ($subscription['Endpoint'] === $queueArn) {
                    $this->sns->unsubscribe(['SubscriptionArn' => $subscription['SubscriptionArn']]);
                }
            }

            $args['NextToken'] = $page['NextToken'] ?? null;
        } while ($args['NextToken'] !== null);
    }

    /**
     * Routing key do RabbitMQ -> filtro do SNS: "proposta.#" vira prefixo, o resto e igualdade.
     *
     * @param  array<int, string>  $routingKeys
     * @return array<string, array<int, mixed>>
     */
    private function filterFor(array $routingKeys): array
    {
        $rules = array_map(
            fn (string $key) => str_ends_with($key, '.#') ? ['prefix' => substr($key, 0, -1)] : $key,
            $routingKeys,
        );

        return ['event_type' => $rules];
    }

    /** @param array<string, string> $attributes */
    private function createQueue(string $name, array $attributes): string
    {
        $args = ['QueueName' => $name];

        if ($attributes !== []) {
            $args['Attributes'] = $attributes;
        }

        $url = $this->sqs->createQueue($args)['QueueUrl'];

        return $this->sqs->getQueueAttributes([
            'QueueUrl' => $url,
            'AttributeNames' => ['QueueArn'],
        ])['Attributes']['QueueArn'];
    }

    private function setSubscriptionAttribute(string $subscriptionArn, string $name, string $value): void
    {
        $this->sns->setSubscriptionAttributes([
            'SubscriptionArn' => $subscriptionArn,
            'AttributeName' => $name,
            'AttributeValue' => $value,
        ]);
    }

    private function arnFor(string $queueName): string
    {
        return 'arn:aws:sqs:'.config('messaging.sns.region').':000000000000:'.$queueName;
    }
}
