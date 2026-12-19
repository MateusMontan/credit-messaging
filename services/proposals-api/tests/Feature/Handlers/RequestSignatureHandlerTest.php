<?php

namespace Tests\Feature\Handlers;

use App\Messaging\Handlers\RequestSignatureHandler;
use App\Models\Proposal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RequestSignatureHandlerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.partner.url' => 'http://partner.test']);
    }

    public function test_requests_the_signature_and_stores_the_partner_id(): void
    {
        Http::fake(['partner.test/signatures' => Http::response(
            ['signature_id' => 'sig-123', 'status' => 'pending'],
            202,
        )]);
        $proposal = Proposal::factory()->approved()->create();

        $this->app->make(RequestSignatureHandler::class)
            ->handle(['proposal_id' => $proposal->id], 'msg-1');

        Http::assertSent(function (Request $request) use ($proposal) {
            return $request->url() === 'http://partner.test/signatures'
                && $request['proposal_id'] === $proposal->id
                && $request['idempotency_key'] === 'msg-1';
        });

        $proposal->refresh();
        $this->assertSame('sig-123', $proposal->signature_id);
        $this->assertSame('pending', $proposal->signature_status);
    }

    public function test_fails_when_the_partner_returns_an_error(): void
    {
        Http::fake(['partner.test/*' => Http::response(['error' => 'parceiro indisponivel'], 500)]);
        $proposal = Proposal::factory()->approved()->create();

        $this->expectException(RequestException::class);

        try {
            $this->app->make(RequestSignatureHandler::class)
                ->handle(['proposal_id' => $proposal->id], 'msg-1');
        } finally {
            $this->assertNull($proposal->fresh()->signature_id);
        }
    }

    public function test_fails_when_the_partner_cannot_be_reached(): void
    {
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $proposal = Proposal::factory()->approved()->create();

        $this->expectException(ConnectionException::class);

        $this->app->make(RequestSignatureHandler::class)
            ->handle(['proposal_id' => $proposal->id], 'msg-1');
    }

    public function test_fails_when_the_proposal_does_not_exist(): void
    {
        Http::fake();

        $this->expectException(ModelNotFoundException::class);

        $this->app->make(RequestSignatureHandler::class)
            ->handle(['proposal_id' => 999999], 'msg-1');

        Http::assertNothingSent();
    }
}
