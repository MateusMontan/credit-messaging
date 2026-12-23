<?php

namespace Tests\Unit;

use App\Messaging\RetryPolicy;
use PHPUnit\Framework\TestCase;

class RetryPolicyTest extends TestCase
{
    public function test_delays_grow_exponentially(): void
    {
        $this->assertSame([2000, 4000, 8000, 16000], RetryPolicy::DELAYS_MS);
    }

    public function test_the_first_four_failures_have_a_retry_queue(): void
    {
        $this->assertSame('contract.q.retry.1', RetryPolicy::retryQueueFor('contract.q', 1, 100));
        $this->assertSame('contract.q.retry.4', RetryPolicy::retryQueueFor('contract.q', 4, 100));
    }

    public function test_the_fifth_failure_has_no_retry_queue(): void
    {
        $this->assertNull(RetryPolicy::retryQueueFor('contract.q', 5));
    }

    public function test_each_attempt_has_a_queue_per_jitter_step(): void
    {
        $queues = RetryPolicy::retryQueuesFor('contract.q');

        $this->assertCount(12, $queues);
        $this->assertSame(2000, $queues['contract.q.retry.1']);
        $this->assertSame(1500, $queues['contract.q.retry.1.75']);
        $this->assertSame(1000, $queues['contract.q.retry.1.50']);
        $this->assertSame(8000, $queues['contract.q.retry.4.50']);
    }

    public function test_without_a_chosen_step_the_retries_spread_over_the_three_queues(): void
    {
        $chosen = [];

        for ($i = 0; $i < 200; $i++) {
            $chosen[RetryPolicy::retryQueueFor('contract.q', 2)] = true;
        }

        ksort($chosen);
        $this->assertSame(['contract.q.retry.2', 'contract.q.retry.2.50', 'contract.q.retry.2.75'], array_keys($chosen));
    }

    public function test_jittered_delay_stays_between_half_and_the_full_delay(): void
    {
        $delays = array_map(fn () => RetryPolicy::jitteredSeconds(8), range(1, 200));

        $this->assertGreaterThanOrEqual(4, min($delays));
        $this->assertLessThanOrEqual(8, max($delays));
        $this->assertGreaterThan(1, count(array_unique($delays)));
        $this->assertSame(1, RetryPolicy::jitteredSeconds(1));
    }
}
