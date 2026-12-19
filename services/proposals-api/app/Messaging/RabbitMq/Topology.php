<?php

namespace App\Messaging\RabbitMq;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Wire\AMQPTable;

/**
 * Topologia explicita do RabbitMQ (ADR 0002). Declarar e idempotente,
 * mas os argumentos de uma fila nao mudam depois de criada, por isso
 * a DLX ja nasce junto com as filas.
 */
final class Topology
{
    public const EXCHANGE = 'proposals';

    public const DEAD_LETTER_EXCHANGE = 'proposals.dlx';

    /**
     * Fila => routing keys que ela escuta.
     *
     * @return array<string, array<int, string>>
     */
    public static function bindings(): array
    {
        return [
            'contract.q' => ['proposta.aprovada'],
            'signature.q' => ['proposta.aprovada'],
            'notification.q' => ['proposta.aprovada'],
            'audit.q' => ['proposta.#'],
        ];
    }

    /** @return array<int, string> */
    public static function queues(): array
    {
        return array_keys(self::bindings());
    }

    /** @return array<int, string> */
    public static function deadLetterQueues(): array
    {
        return array_map(fn (string $queue) => self::deadLetterQueueFor($queue), self::queues());
    }

    public static function deadLetterQueueFor(string $queue): string
    {
        return "{$queue}.dlq";
    }

    public static function declare(AMQPChannel $channel): void
    {
        $channel->exchange_declare(self::EXCHANGE, 'topic', false, true, false);
        $channel->exchange_declare(self::DEAD_LETTER_EXCHANGE, 'direct', false, true, false);

        foreach (self::bindings() as $queue => $routingKeys) {
            $deadLetterQueue = self::deadLetterQueueFor($queue);

            $channel->queue_declare($deadLetterQueue, false, true, false, false);
            $channel->queue_bind($deadLetterQueue, self::DEAD_LETTER_EXCHANGE, $queue);

            $channel->queue_declare($queue, false, true, false, false, false, new AMQPTable([
                'x-dead-letter-exchange' => self::DEAD_LETTER_EXCHANGE,
                'x-dead-letter-routing-key' => $queue,
            ]));

            foreach ($routingKeys as $routingKey) {
                $channel->queue_bind($queue, self::EXCHANGE, $routingKey);
            }
        }
    }
}
