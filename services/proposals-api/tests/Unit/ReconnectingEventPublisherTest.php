<?php

namespace Tests\Unit;

use App\Contracts\EventPublisher;
use App\Messaging\InMemoryEventPublisher;
use App\Messaging\ReconnectingEventPublisher;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ReconnectingEventPublisherTest extends TestCase
{
    /** @var array<int, InMemoryEventPublisher> */
    private array $connections = [];

    public function test_connects_only_on_the_first_publish_and_reuses_the_connection(): void
    {
        $publisher = $this->publisher();
        $this->assertCount(0, $this->connections);

        $publisher->publish('proposta.aprovada', [], 'm-1');
        $publisher->publish('proposta.aprovada', [], 'm-2');

        $this->assertCount(1, $this->connections);
        $this->assertCount(2, $this->connections[0]->published);
    }

    public function test_a_failure_is_reported_and_the_next_publish_opens_a_new_connection(): void
    {
        $publisher = $this->publisher();
        $publisher->publish('proposta.aprovada', [], 'm-1');
        $this->connections[0]->failWith(new RuntimeException('Channel connection is closed.'));

        try {
            $publisher->publish('proposta.aprovada', [], 'm-2');
            $this->fail('a falha precisa chegar ao relay, senao ele marca o evento como publicado');
        } catch (RuntimeException $e) {
            $this->assertSame('Channel connection is closed.', $e->getMessage());
        }

        $publisher->publish('proposta.aprovada', [], 'm-2');

        $this->assertCount(2, $this->connections);
        $this->assertSame('m-2', $this->connections[1]->published[0]['message_id']);
    }

    private function publisher(): EventPublisher
    {
        return new ReconnectingEventPublisher(function (): EventPublisher {
            return $this->connections[] = new InMemoryEventPublisher();
        });
    }
}
