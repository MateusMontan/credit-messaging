<?php

namespace App\Messaging\Sns;

use App\Contracts\DeadLetterRedriver;
use Aws\Sqs\SqsClient;

/**
 * O DeadLetterReprocessor da fase 1, em SQS: le da DLQ, reenvia para a fila original e so
 * entao apaga. A message_id viaja nos atributos e continua a mesma, entao a idempotencia
 * protege contra repeticao. A mensagem reenviada e nova para o SQS, entao ganha as 5
 * tentativas de novo.
 */
class SqsDeadLetterReprocessor implements DeadLetterRedriver
{
    public function __construct(
        private readonly SqsClient $sqs,
        private readonly SnsTopology $topology,
    ) {}

    public function reprocess(string $queue, int $max = 100): int
    {
        $source = $this->url($this->topology->queueName($queue));
        $dlq = $this->url($this->topology->deadLetterQueueName($queue));
        $count = 0;

        while ($count < $max) {
            $message = $this->sqs->receiveMessage([
                'QueueUrl' => $dlq,
                'MaxNumberOfMessages' => 1,
                'MessageAttributeNames' => ['All'],
            ])['Messages'][0] ?? null;

            if ($message === null) {
                break;
            }

            $args = ['QueueUrl' => $source, 'MessageBody' => $message['Body']];

            if (! empty($message['MessageAttributes'])) {
                $args['MessageAttributes'] = array_map(
                    fn (array $attribute) => ['DataType' => $attribute['DataType'], 'StringValue' => $attribute['StringValue']],
                    $message['MessageAttributes'],
                );
            }

            $this->sqs->sendMessage($args);
            $this->sqs->deleteMessage(['QueueUrl' => $dlq, 'ReceiptHandle' => $message['ReceiptHandle']]);

            $count++;
        }

        return $count;
    }

    private function url(string $queueName): string
    {
        return $this->sqs->getQueueUrl(['QueueName' => $queueName])['QueueUrl'];
    }
}
