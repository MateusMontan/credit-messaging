<?php

namespace App\Messaging\RabbitMq;

use App\Contracts\DeadLetterRedriver;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

/**
 * Devolve as mensagens de uma DLQ para a fila original, depois que a causa da falha
 * foi corrigida. O contador de tentativas zera, entao elas ganham as 5 tentativas
 * de novo; a message_id continua a mesma, e a idempotencia protege contra repeticao.
 */
class DeadLetterReprocessor implements DeadLetterRedriver
{
    public function __construct(private readonly AMQPChannel $channel) {}

    /**
     * @return int quantas mensagens foram devolvidas a fila original
     */
    public function reprocess(string $queue, int $max = 100): int
    {
        $dlq = Topology::deadLetterQueueFor($queue);
        $count = 0;

        while ($count < $max) {
            $dead = $this->channel->basic_get($dlq, false);

            if ($dead === null) {
                break;
            }

            // exchange padrao: a routing key e o nome da fila de destino
            $this->channel->basic_publish($this->fresh($dead), '', $queue);
            $dead->ack();

            $count++;
        }

        return $count;
    }

    private function fresh(AMQPMessage $dead): AMQPMessage
    {
        $headers = $dead->has('application_headers')
            ? $dead->get('application_headers')->getNativeData()
            : [];

        unset($headers['x-attempt'], $headers['x-death'], $headers['x-first-death-exchange'],
            $headers['x-first-death-queue'], $headers['x-first-death-reason']);

        $properties = $dead->get_properties();
        unset($properties['application_headers']);

        if ($headers !== []) {
            $properties['application_headers'] = new AMQPTable($headers);
        }

        return new AMQPMessage($dead->getBody(), $properties);
    }
}
