<?php

namespace Tests\Feature;

use App\Models\OutboxEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class BurnboxWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = '0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.burnbox.webhook_secret' => self::SECRET]);
    }

    /** @param array<string, mixed> $over */
    private function event(array $over = []): array
    {
        return array_merge([
            'event_id' => '3f6c2a1e-9b4d-4c7a-8e21-5d0f6a9b1c34',
            'type' => 'secret.consumed',
            'occurred_at' => '2026-12-19T12:00:00Z',
            'ref' => 'QfhMnEaxaAdS-UVdvn0BVw',
            'correlation_id' => 'proposta-1042',
            'views_remaining' => 0,
        ], $over);
    }

    private function send(string $body, ?string $signature): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if ($signature !== null) {
            $server['HTTP_X_BURNBOX_SIGNATURE'] = $signature;
        }

        return $this->call('POST', '/api/webhooks/burnbox', [], [], [], $server, $body);
    }

    private function sign(string $body, ?int $at = null, string $secret = self::SECRET): string
    {
        $at ??= now()->timestamp;

        return "t={$at},v1=".hash_hmac('sha256', "{$at}.{$body}", $secret);
    }

    /** @param array<string, mixed> $event */
    private function deliver(array $event): TestResponse
    {
        $body = json_encode($event);

        return $this->send($body, $this->sign($body));
    }

    public function test_a_signed_event_goes_to_the_outbox_with_the_burnbox_routing_key(): void
    {
        $this->deliver($this->event())->assertNoContent();

        $row = OutboxEvent::sole();
        $this->assertSame('3f6c2a1e-9b4d-4c7a-8e21-5d0f6a9b1c34', $row->message_id);
        $this->assertSame('burnbox.segredo.consumido', $row->event_type);
        $this->assertNull($row->published_at);
        $this->assertEquals([
            'ref' => 'QfhMnEaxaAdS-UVdvn0BVw',
            'correlation_id' => 'proposta-1042',
            'views_remaining' => 0,
            'occurred_at' => '2026-12-19T12:00:00Z',
        ], $row->payload);
    }

    public function test_each_type_has_its_routing_key(): void
    {
        foreach (['created' => 'criado', 'exhausted' => 'esgotado', 'expired' => 'expirado'] as $type => $name) {
            $id = sprintf('00000000-0000-4000-8000-%012d', crc32($type));
            $this->deliver($this->event(['type' => "secret.{$type}", 'event_id' => $id]))->assertNoContent();

            $this->assertSame("burnbox.segredo.{$name}", OutboxEvent::where('message_id', $id)->sole()->event_type);
        }
    }

    public function test_the_same_event_twice_is_stored_once(): void
    {
        $this->deliver($this->event())->assertNoContent();
        $this->deliver($this->event())->assertNoContent();

        $this->assertSame(1, OutboxEvent::count());
    }

    /**
     * O mesmo vetor do teste em Go (internal/webhook). O corpo nao e um evento,
     * entao a resposta 422 mostra que a assinatura foi aceita.
     */
    public function test_accepts_the_signature_produced_by_burnbox(): void
    {
        Carbon::setTestNow(Carbon::createFromTimestamp(1766156645));

        $this->send('{"a":1}', 't=1766156645,v1=955a6a145b5378227baf90f2fbda5cbd642ffce2889f3d34da5eb857a75bd842')
            ->assertStatus(422);
    }

    public function test_rejects_bad_or_missing_signatures(): void
    {
        $body = json_encode($this->event());
        $now = now()->timestamp;

        foreach ([
            'sem cabecalho' => null,
            'vazio' => '',
            'sem t' => 'v1=abc',
            'segredo errado' => $this->sign($body, $now, str_repeat('x', 32)),
            'corpo alterado' => $this->sign($body.' '),
            'antiga' => $this->sign($body, $now - 301),
            'no futuro' => $this->sign($body, $now + 301),
            't nao numerico' => 't=agora,v1=abc',
        ] as $case => $signature) {
            $this->send($body, $signature)->assertStatus(401, $case);
        }

        $this->assertSame(0, OutboxEvent::count());
    }

    public function test_rejects_a_malformed_event(): void
    {
        foreach ([
            $this->event(['event_id' => 'nao-e-uuid']),
            $this->event(['type' => 'secret.outro']),
            $this->event(['ref' => '']),
            $this->event(['correlation_id' => 'com espaco']),
            $this->event(['views_remaining' => 'muitas']),
        ] as $event) {
            $this->deliver($event)->assertStatus(422);
        }

        $this->assertSame(0, OutboxEvent::count());
    }

    public function test_correlation_id_is_optional(): void
    {
        $event = $this->event();
        unset($event['correlation_id']);

        $this->deliver($event)->assertNoContent();

        $this->assertNull(OutboxEvent::sole()->payload['correlation_id']);
    }

    public function test_the_endpoint_does_not_exist_without_a_secret(): void
    {
        config(['services.burnbox.webhook_secret' => null]);

        $this->deliver($this->event())->assertNotFound();
    }
}
