<?php

namespace App\Messaging;

use App\Contracts\IdempotencyStore;

class InMemoryIdempotencyStore implements IdempotencyStore
{
    /** @var array<string, bool> chave => concluida */
    private array $claimed = [];

    public function claim(string $key, int $ttlSeconds): bool
    {
        if (isset($this->claimed[$key])) {
            return false;
        }

        $this->claimed[$key] = false;

        return true;
    }

    public function complete(string $key, int $ttlSeconds): void
    {
        $this->claimed[$key] = true;
    }

    public function isDone(string $key): bool
    {
        return $this->claimed[$key] ?? false;
    }

    /** Simula o fim do prazo de uma reserva que nao foi concluida (nao ha relogio aqui). */
    public function expireProcessing(string $key): void
    {
        if (! $this->isDone($key)) {
            unset($this->claimed[$key]);
        }
    }

    public function release(string $key): void
    {
        unset($this->claimed[$key]);
    }
}
