<?php

namespace App\Messaging;

use App\Contracts\IdempotencyStore;
use Illuminate\Support\Facades\Redis;

class RedisIdempotencyStore implements IdempotencyStore
{
    private const PREFIX = 'idempotency:';

    private const PROCESSING = 'processing';

    private const DONE = 'done';

    public function claim(string $key, int $ttlSeconds): bool
    {
        // SET key 1 EX ttl NX: cria so se nao existir, numa operacao atomica
        return (bool) Redis::set(self::PREFIX.$key, self::PROCESSING, 'EX', $ttlSeconds, 'NX');
    }

    public function complete(string $key, int $ttlSeconds): void
    {
        Redis::set(self::PREFIX.$key, self::DONE, 'EX', $ttlSeconds);
    }

    public function isDone(string $key): bool
    {
        // qualquer outro valor conta como feito, inclusive o "1" gravado por versoes anteriores
        $value = Redis::get(self::PREFIX.$key);

        return $value !== null && $value !== false && $value !== self::PROCESSING;
    }

    public function release(string $key): void
    {
        Redis::del(self::PREFIX.$key);
    }
}
