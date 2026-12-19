<?php

namespace App\Messaging;

use App\Contracts\IdempotencyStore;

class InMemoryIdempotencyStore implements IdempotencyStore
{
    /** @var array<string, true> */
    private array $claimed = [];

    public function claim(string $key, int $ttlSeconds): bool
    {
        if (isset($this->claimed[$key])) {
            return false;
        }

        $this->claimed[$key] = true;

        return true;
    }

    public function release(string $key): void
    {
        unset($this->claimed[$key]);
    }
}
