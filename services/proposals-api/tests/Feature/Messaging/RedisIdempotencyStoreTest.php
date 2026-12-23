<?php

namespace Tests\Feature\Messaging;

use App\Messaging\RedisIdempotencyStore;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Precisa do Redis no ar: docker compose run --rm proposals-api php artisan test --group=integration
 */
#[Group('integration')]
class RedisIdempotencyStoreTest extends TestCase
{
    private RedisIdempotencyStore $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new RedisIdempotencyStore();
        $this->store->release('test:msg-1');
    }

    protected function tearDown(): void
    {
        $this->store->release('test:msg-1');

        parent::tearDown();
    }

    public function test_only_the_first_claim_wins(): void
    {
        $this->assertTrue($this->store->claim('test:msg-1', 60));
        $this->assertFalse($this->store->claim('test:msg-1', 60));
    }

    public function test_release_allows_a_new_claim(): void
    {
        $this->store->claim('test:msg-1', 60);
        $this->store->release('test:msg-1');

        $this->assertTrue($this->store->claim('test:msg-1', 60));
    }

    public function test_a_claim_is_not_done_until_completed_and_completing_extends_it(): void
    {
        $this->store->claim('test:msg-1', 10);
        $this->assertFalse($this->store->isDone('test:msg-1'));

        $this->store->complete('test:msg-1', 600);

        $this->assertTrue($this->store->isDone('test:msg-1'));
        $this->assertGreaterThan(10, Redis::ttl('idempotency:test:msg-1'));
    }

    public function test_the_claim_expires(): void
    {
        $this->store->claim('test:msg-1', 60);

        $ttl = Redis::ttl('idempotency:test:msg-1');

        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual(60, $ttl);
    }
}
