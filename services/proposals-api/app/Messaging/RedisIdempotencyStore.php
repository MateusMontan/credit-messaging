<?php

namespace App\Messaging;

use App\Contracts\IdempotencyStore;
use Illuminate\Support\Facades\Redis;

class RedisIdempotencyStore implements IdempotencyStore
{
    private const PREFIX = 'idempotency:';

    public function claim(string $key, int $ttlSeconds): bool
    {
        // SET key 1 EX ttl NX: cria so se nao existir, numa operacao atomica
        return (bool) Redis::set(self::PREFIX.$key, '1', 'EX', $ttlSeconds, 'NX');
    }

    public function release(string $key): void
    {
        Redis::del(self::PREFIX.$key);
    }
}
