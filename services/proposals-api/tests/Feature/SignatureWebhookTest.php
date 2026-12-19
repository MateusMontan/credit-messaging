<?php

namespace Tests\Feature;

use App\Models\Proposal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SignatureWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.partner.webhook_secret' => 'segredo-de-teste']);
    }

    /** @return array{0: string, 1: array<string, string>} corpo cru e headers */
    private function signed(array $payload, string $secret = 'segredo-de-teste'): array
    {
        $body = json_encode($payload);

        return [$body, [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, $secret),
            'HTTP_ACCEPT' => 'application/json',
        ]];
    }

    public function test_a_valid_webhook_marks_the_proposal_as_signed(): void
    {
        $proposal = Proposal::factory()->approved()->create([
            'signature_id' => 'sig-1',
            'signature_status' => 'pending',
        ]);
        [$body, $server] = $this->signed([
            'signature_id' => 'sig-1',
            'proposal_id' => $proposal->id,
            'status' => 'signed',
        ]);

        $this->call('POST', '/api/webhooks/signature', [], [], [], $server, $body)->assertNoContent();

        $this->assertSame('signed', $proposal->fresh()->signature_status);
    }

    public function test_a_webhook_that_arrives_before_the_consumer_stored_the_id_is_adopted(): void
    {
        $proposal = Proposal::factory()->approved()->create(); // sem signature_id ainda
        [$body, $server] = $this->signed([
            'signature_id' => 'sig-early',
            'proposal_id' => $proposal->id,
            'status' => 'signed',
        ]);

        $this->call('POST', '/api/webhooks/signature', [], [], [], $server, $body)->assertNoContent();

        $proposal->refresh();
        $this->assertSame('sig-early', $proposal->signature_id);
        $this->assertSame('signed', $proposal->signature_status);
    }

    public function test_receiving_the_same_webhook_twice_is_harmless(): void
    {
        $proposal = Proposal::factory()->approved()->create([
            'signature_id' => 'sig-1',
            'signature_status' => 'pending',
        ]);
        [$body, $server] = $this->signed([
            'signature_id' => 'sig-1',
            'proposal_id' => $proposal->id,
            'status' => 'signed',
        ]);

        $this->call('POST', '/api/webhooks/signature', [], [], [], $server, $body)->assertNoContent();
        $this->call('POST', '/api/webhooks/signature', [], [], [], $server, $body)->assertNoContent();

        $this->assertSame('signed', $proposal->fresh()->signature_status);
    }

    public function test_rejects_a_webhook_with_an_invalid_signature(): void
    {
        $proposal = Proposal::factory()->approved()->create(['signature_id' => 'sig-1', 'signature_status' => 'pending']);
        [$body, $server] = $this->signed(
            ['signature_id' => 'sig-1', 'proposal_id' => $proposal->id, 'status' => 'signed'],
            secret: 'segredo-errado',
        );

        $this->call('POST', '/api/webhooks/signature', [], [], [], $server, $body)->assertUnauthorized();

        $this->assertSame('pending', $proposal->fresh()->signature_status);
    }

    public function test_rejects_a_webhook_without_a_signature(): void
    {
        $this->postJson('/api/webhooks/signature', ['signature_id' => 'sig-1'])->assertUnauthorized();
    }

    public function test_an_unknown_signature_returns_not_found(): void
    {
        [$body, $server] = $this->signed(['signature_id' => 'nao-existe', 'proposal_id' => 1, 'status' => 'signed']);

        $this->call('POST', '/api/webhooks/signature', [], [], [], $server, $body)->assertNotFound();
    }
}
