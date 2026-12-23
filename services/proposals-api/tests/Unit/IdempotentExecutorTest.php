<?php

namespace Tests\Unit;

use App\Messaging\ExecutionResult;
use App\Messaging\IdempotentExecutor;
use App\Messaging\InMemoryIdempotencyStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class IdempotentExecutorTest extends TestCase
{
    private InMemoryIdempotencyStore $store;

    private IdempotentExecutor $executor;

    protected function setUp(): void
    {
        $this->store = new InMemoryIdempotencyStore();
        $this->executor = new IdempotentExecutor($this->store);
    }

    public function test_a_message_another_consumer_is_handling_is_reported_as_in_progress(): void
    {
        $this->store->claim('notification:msg-1', 10);

        $result = $this->executor->run('notification', 'msg-1', fn () => $this->fail('nao pode rodar'));

        $this->assertSame(ExecutionResult::InProgress, $result);
    }

    public function test_a_consumer_that_died_midway_does_not_block_the_message_forever(): void
    {
        // o processo morreu entre reservar e concluir: ninguem chamou release
        $this->store->claim('notification:msg-1', 10);
        $this->store->expireProcessing('notification:msg-1');
        $calls = 0;

        $result = $this->executor->run('notification', 'msg-1', function () use (&$calls) {
            $calls++;
        });

        $this->assertSame(ExecutionResult::Ran, $result);
        $this->assertSame(1, $calls);
    }

    public function test_a_finished_message_stays_a_duplicate_after_the_processing_window(): void
    {
        $this->executor->run('notification', 'msg-1', fn () => null);
        $this->store->expireProcessing('notification:msg-1');

        $result = $this->executor->run('notification', 'msg-1', fn () => $this->fail('nao pode rodar'));

        $this->assertSame(ExecutionResult::Duplicate, $result);
    }

    public function test_runs_the_effect_the_first_time(): void
    {
        $calls = 0;

        $ran = $this->executor->run('contract', 'msg-1', function () use (&$calls) {
            $calls++;
        });

        $this->assertSame(ExecutionResult::Ran, $ran);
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

        $this->assertSame(ExecutionResult::Duplicate, $ranAgain);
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

        $this->assertSame(ExecutionResult::Ran, $ranOnRetry);
        $this->assertSame(2, $attempts);
    }
}
