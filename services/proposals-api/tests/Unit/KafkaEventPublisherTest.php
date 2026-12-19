<?php

namespace Tests\Unit;

use App\Contracts\EventPublisher;
use App\Messaging\Kafka\CompositeEventPublisher;
use App\Messaging\Kafka\KafkaEventPublisher;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class KafkaEventPublisherTest extends TestCase
{
    private function publisher(): KafkaEventPublisher
    {
        return new KafkaEventPublisher(Http::getFacadeRoot(), 'http://proxy:8082', 'proposals.audit');
    }

    public function test_posts_an_envelope_keyed_by_the_proposal_to_the_topic(): void
    {
        Http::fake(['proxy:8082/*' => Http::response(['offsets' => [['partition' => 0, 'offset' => 0]]], 200)]);

        $this->publisher()->publish('proposta.aprovada', ['proposal_id' => 42], 'msg-1');

        Http::assertSent(function (Request $request) {
            return $request->url() === 'http://proxy:8082/topics/proposals.audit'
                && $request->hasHeader('Content-Type', 'application/vnd.kafka.json.v2+json')
                && $request->data() === ['records' => [[
                    'key' => '42',
                    'value' => [
                        'message_id' => 'msg-1',
                        'event_type' => 'proposta.aprovada',
                        'payload' => ['proposal_id' => 42],
                    ],
                ]]];
        });
    }

    public function test_falls_back_to_the_message_id_as_key_when_there_is_no_proposal(): void
    {
        Http::fake(['proxy:8082/*' => Http::response(['offsets' => []], 200)]);

        $this->publisher()->publish('proposta.x', ['foo' => 'bar'], 'msg-9');

        Http::assertSent(fn (Request $r) => $r->data()['records'][0]['key'] === 'msg-9');
    }

    public function test_lets_the_error_rise_when_redpanda_refuses_so_the_relay_does_not_mark_it_published(): void
    {
        Http::fake(['proxy:8082/*' => Http::response(['message' => 'boom'], 500)]);

        $this->expectException(RequestException::class);

        $this->publisher()->publish('proposta.aprovada', ['proposal_id' => 1], 'msg-1');
    }

    public function test_composite_publishes_to_every_target_in_order(): void
    {
        $calls = [];
        $a = new class($calls) implements EventPublisher {
            public function __construct(private array &$calls) {}
            public function publish(string $routingKey, array $payload, string $messageId): void { $this->calls[] = "a:$messageId"; }
        };
        $b = new class($calls) implements EventPublisher {
            public function __construct(private array &$calls) {}
            public function publish(string $routingKey, array $payload, string $messageId): void { $this->calls[] = "b:$messageId"; }
        };

        (new CompositeEventPublisher($a, $b))->publish('k', [], 'm1');

        $this->assertSame(['a:m1', 'b:m1'], $calls);
    }

    public function test_composite_lets_a_failure_rise_so_the_whole_event_is_retried(): void
    {
        $ok = new class implements EventPublisher {
            public function publish(string $routingKey, array $payload, string $messageId): void {}
        };
        $bad = new class implements EventPublisher {
            public function publish(string $routingKey, array $payload, string $messageId): void { throw new RuntimeException('kafka fora'); }
        };

        $this->expectException(RuntimeException::class);

        (new CompositeEventPublisher($ok, $bad))->publish('k', [], 'm1');
    }
}
