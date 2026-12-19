<?php

namespace Tests\Unit;

use App\Messaging\IdempotentExecutor;
use App\Messaging\InMemoryIdempotencyStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class IdempotentExecutorTest extends TestCase
{
    private IdempotentExecutor $executor;

    protected function setUp(): void
    {
        $this->executor = new IdempotentExecutor(new InMemoryIdempotencyStore());
    }

    public function test_runs_the_effect_the_first_time(): void
    {
        $calls = 0;

        $ran = $this->executor->run('contract', 'msg-1', function () use (&$calls) {
            $calls++;
        });

        $this->assertTrue($ran);
        $this->assertSame(1, $calls);
    }

    public function test_skips_the_effect_for_a_duplicate_message(): void
    {
        $calls = 0;
        $effect = function () use (&$calls) {
            $calls++;
        };

        $this->executor->run('contract', 'msg-1', $effect);
        $ranAgain = $this->executor->run('contract', 'msg-1', $effect);

        $this->assertFalse($ranAgain);
        $this->assertSame(1, $calls);
    }

    public function test_the_same_message_runs_once_per_consumer(): void
    {
        $calls = [];

        foreach (['contract', 'notification'] as $consumer) {
            $this->executor->run($consumer, 'msg-1', function () use (&$calls, $consumer) {
                $calls[] = $consumer;
            });
        }

        $this->assertSame(['contract', 'notification'], $calls);
    }

    public function test_a_failed_effect_releases_the_key_so_a_retry_can_run(): void
    {
        $attempts = 0;
        $effect = function () use (&$attempts) {
            $attempts++;

            if ($attempts === 1) {
                throw new RuntimeException('parceiro fora do ar');
            }
        };

        try {
            $this->executor->run('signature', 'msg-1', $effect);
            $this->fail('A falha do efeito deveria subir.');
        } catch (RuntimeException) {
            // esperado
        }

        $ranOnRetry = $this->executor->run('signature', 'msg-1', $effect);

        $this->assertTrue($ranOnRetry);
        $this->assertSame(2, $attempts);
    }
}
