<?php

namespace App\Messaging;

use App\Contracts\IdempotencyStore;
use Throwable;

/**
 * Garante que o efeito de uma mensagem rode no maximo uma vez por consumer,
 * mesmo que o broker entregue a mesma mensagem mais de uma vez (at-least-once).
 *
 * A chave e reservada ANTES do efeito. Se o efeito falha, a chave e liberada
 * para a nova tentativa poder rodar. Se o processo morrer no meio, a chave fica
 * ate o TTL expirar: e o limite conhecido desse padrao.
 */
class IdempotentExecutor
{
    public function __construct(
        private readonly IdempotencyStore $store,
        private readonly int $ttlSeconds = 86400,
    ) {}

    /**
     * @return bool true se o efeito rodou, false se a mensagem era duplicada
     */
    public function run(string $consumer, string $messageId, callable $effect): bool
    {
        $key = "{$consumer}:{$messageId}";

        if (! $this->store->claim($key, $this->ttlSeconds)) {
            return false;
        }

        try {
            $effect();
        } catch (Throwable $e) {
            $this->store->release($key);

            throw $e;
        }

        return true;
    }
}
