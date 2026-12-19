<?php

namespace App\Contracts;

/**
 * Devolve as mensagens da DLQ de uma fila para a fila original, depois que a causa da
 * falha foi corrigida. Uma implementacao por broker (RabbitMQ, SQS).
 */
interface DeadLetterRedriver
{
    /**
     * @param  string  $queue  nome logico da fila, por exemplo "signature.q"
     * @return int quantas mensagens foram devolvidas
     */
    public function reprocess(string $queue, int $max = 100): int;
}
