<?php

namespace App\Messaging\RabbitMq;

use App\Messaging\RetryPolicy;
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

    private const AUDIT_QUEUE = 'audit.q';

    /**
     * Fila => routing keys que ela escuta.
     * Com AUDIT_SINK=kafka a auditoria le do topico, entao a fila dela nao escuta nada
     * (senao acumularia mensagens sem consumidor).
     *
     * @return array<string, array<int, string>>
     */
    public static function bindings(): array
    {
        return [
            'contract.q' => ['proposta.aprovada'],
            'signature.q' => ['proposta.aprovada'],
            'notification.q' => ['proposta.aprovada'],
            self::AUDIT_QUEUE => config('messaging.audit_sink') === 'kafka' ? [] : self::auditRoutingKeys(),
        ];
    }

    /** @return array<int, string> */
    private static function auditRoutingKeys(): array
    {
        return ['proposta.#', 'burnbox.#'];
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

    /** @return array<int, string> */
    public static function retryQueues(): array
    {
        return array_merge(...array_map(
            fn (string $queue) => array_keys(RetryPolicy::retryQueuesFor($queue)),
            self::queues(),
        ));
    }

    public static function deadLetterQueueFor(string $queue): string
    {
        return "{$queue}.dlq";
    }

    /** Retry: sem consumidor; ao expirar o TTL volta para a fila original (exchange padrao). */
    public static function declareRetryQueues(AMQPChannel $channel, string $queue): void
    {
        foreach (RetryPolicy::retryQueuesFor($queue) as $retryQueue => $delayMs) {
            $channel->queue_declare($retryQueue, false, true, false, false, false, new AMQPTable([
                'x-message-ttl' => $delayMs,
                'x-dead-letter-exchange' => '',
                'x-dead-letter-routing-key' => $queue,
            ]));
        }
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

            self::declareRetryQueues($channel, $queue);

            foreach ($routingKeys as $routingKey) {
                $channel->queue_bind($queue, self::EXCHANGE, $routingKey);
            }

            // bindings sobrevivem ao redeploy: desfaz o que um setup anterior criou
            if ($queue === self::AUDIT_QUEUE && $routingKeys === []) {
                foreach (self::auditRoutingKeys() as $routingKey) {
                    $channel->queue_unbind($queue, self::EXCHANGE, $routingKey);
                }
            }
        }
    }
}
