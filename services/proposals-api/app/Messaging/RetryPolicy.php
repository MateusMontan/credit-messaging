<?php

namespace App\Messaging;

/**
 * Retry com backoff exponencial. O RabbitMQ nao tem delay nativo: cada tentativa
 * tem uma fila `<fila>.retry.<n>` com TTL proprio e sem consumidor. Ao expirar o TTL,
 * a mensagem e dead-lettered para a fila original (pela exchange padrao).
 *
 * Jitter: para mensagens que falham juntas nao voltarem juntas, cada tentativa tem tres
 * filas, com 100%, 75% e 50% do atraso, e a mensagem sorteia uma. TTL por mensagem nao
 * serviria: o RabbitMQ so expira quem esta na cabeca da fila, e numa rajada os atrasos
 * curtos ficariam presos atras dos longos.
 *
 * Sao 5 tentativas no total: 4 esperas e, na quinta falha, a DLQ.
 */
final class RetryPolicy
{
    /** Espera antes da 2a, 3a, 4a e 5a tentativa. */
    public const DELAYS_MS = [2000, 4000, 8000, 16000];

    public const MAX_ATTEMPTS = 5;

    /** Fracoes do atraso, em %, entre as quais as retentativas se espalham. */
    public const JITTER_PERCENT = [100, 75, 50];

    /** Fila de retry para a $failures-esima falha, ou null se as tentativas acabaram. */
    public static function retryQueueFor(string $queue, int $failures, ?int $percent = null): ?string
    {
        if ($failures < 1 || $failures >= self::MAX_ATTEMPTS) {
            return null;
        }

        return self::queueName($queue, $failures, $percent ?? self::JITTER_PERCENT[array_rand(self::JITTER_PERCENT)]);
    }

    /**
     * @return array<string, int> nome da fila de retry => TTL em ms
     */
    public static function retryQueuesFor(string $queue): array
    {
        $queues = [];

        foreach (self::DELAYS_MS as $index => $delay) {
            foreach (self::JITTER_PERCENT as $percent) {
                $queues[self::queueName($queue, $index + 1, $percent)] = intdiv($delay * $percent, 100);
            }
        }

        return $queues;
    }

    /** Atraso sorteado entre a metade e o total (SQS aceita um valor por mensagem). */
    public static function jitteredSeconds(int $seconds): int
    {
        return random_int(intdiv($seconds + 1, 2), $seconds);
    }

    /** A fila de 100% mantem o nome que ja existia. */
    private static function queueName(string $queue, int $attempt, int $percent): string
    {
        $suffix = $percent === 100 ? '' : ".{$percent}";

        return "{$queue}.retry.{$attempt}{$suffix}";
    }
}
