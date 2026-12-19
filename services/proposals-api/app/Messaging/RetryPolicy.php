<?php

namespace App\Messaging;

/**
 * Retry com backoff exponencial. O RabbitMQ nao tem delay nativo: cada tentativa
 * tem uma fila `<fila>.retry.<n>` com TTL proprio e sem consumidor. Ao expirar o TTL,
 * a mensagem e dead-lettered para a fila original (pela exchange padrao).
 * Sao 5 tentativas no total: 4 esperas e, na quinta falha, a DLQ.
 */
final class RetryPolicy
{
    /** Espera antes da 2a, 3a, 4a e 5a tentativa. */
    public const DELAYS_MS = [2000, 4000, 8000, 16000];

    public const MAX_ATTEMPTS = 5;

    /** Fila de retry para a $failures-esima falha, ou null se as tentativas acabaram. */
    public static function retryQueueFor(string $queue, int $failures): ?string
    {
        if ($failures < 1 || $failures >= self::MAX_ATTEMPTS) {
            return null;
        }

        return "{$queue}.retry.{$failures}";
    }

    /**
     * @return array<string, int> nome da fila de retry => TTL em ms
     */
    public static function retryQueuesFor(string $queue): array
    {
        $queues = [];

        foreach (self::DELAYS_MS as $index => $delay) {
            $queues["{$queue}.retry.".($index + 1)] = $delay;
        }

        return $queues;
    }
}
