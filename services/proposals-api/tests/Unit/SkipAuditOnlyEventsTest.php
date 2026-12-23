<?php

namespace Tests\Unit;

use App\Contracts\EventPublisher;
use App\Messaging\Kafka\SkipAuditOnlyEvents;
use PHPUnit\Framework\TestCase;

class SkipAuditOnlyEventsTest extends TestCase
{
    public function test_only_proposal_events_reach_the_broker(): void
    {
        $broker = new class implements EventPublisher
        {
            public array $keys = [];

            public function publish(string $routingKey, array $payload, string $messageId): void
            {
                $this->keys[] = $routingKey;
            }
        };
        $publisher = new SkipAuditOnlyEvents($broker);

        $publisher->publish('proposta.aprovada', [], '1');
        $publisher->publish('burnbox.segredo.criado', [], '2');

        $this->assertSame(['proposta.aprovada'], $broker->keys);
    }
}
