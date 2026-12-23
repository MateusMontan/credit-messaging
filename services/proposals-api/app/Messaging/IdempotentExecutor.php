<?php

namespace App\Messaging;

use App\Contracts\IdempotencyStore;
use Throwable;

/**
 * Evita que o efeito de uma mensagem rode duas vezes para o mesmo consumer,
 * mesmo que o broker a entregue de novo (at-least-once).
 *
 * A chave e reservada ("fazendo") ANTES do efeito, por pouco tempo, e so depois
 * dele vira "feito". Se o efeito falha, a chave e liberada. Se o processo morrer
 * no meio, ninguem libera, mas a reserva expira e a proxima entrega roda o efeito.
 *
 * Limites: se morrer depois do efeito e antes de marcar "feito", o efeito repete;
 * e um efeito mais lento que $processingSeconds pode ser iniciado por outro consumer.
 * $processingSeconds precisa ser menor que a soma das esperas de retry (15 s no pior
 * caso), senao uma mensagem de um consumer morto acaba na DLQ.
 */
class IdempotentExecutor
{
    public function __construct(
        private readonly IdempotencyStore $store,
        private readonly int $doneTtlSeconds = 86400,
        private readonly int $processingSeconds = 10,
    ) {}

    public function run(string $consumer, string $messageId, callable $effect): ExecutionResult
    {
        $key = "{$consumer}:{$messageId}";

        if (! $this->store->claim($key, $this->processingSeconds)) {
            return $this->store->isDone($key) ? ExecutionResult::Duplicate : ExecutionResult::InProgress;
        }

        try {
            $effect();
        } catch (Throwable $e) {
            $this->store->release($key);

            throw $e;
        }

        $this->store->complete($key, $this->doneTtlSeconds);

        return ExecutionResult::Ran;
    }
}
