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
        $this->assertSame('contract.q.retry.1', RetryPolicy::retryQueueFor('contract.q', 1));
        $this->assertSame('contract.q.retry.4', RetryPolicy::retryQueueFor('contract.q', 4));
    }

    public function test_the_fifth_failure_has_no_retry_queue(): void
    {
        $this->assertNull(RetryPolicy::retryQueueFor('contract.q', 5));
    }

    public function test_lists_the_retry_queues_with_their_delay(): void
    {
        $this->assertSame(
            ['contract.q.retry.1' => 2000, 'contract.q.retry.2' => 4000, 'contract.q.retry.3' => 8000, 'contract.q.retry.4' => 16000],
            RetryPolicy::retryQueuesFor('contract.q'),
        );
    }
}
