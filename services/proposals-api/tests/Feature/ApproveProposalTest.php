<?php

namespace Tests\Feature;

use App\Models\OutboxEvent;
use App\Models\Proposal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class ApproveProposalTest extends TestCase
{
    use RefreshDatabase;

    public function test_approving_a_proposal_changes_its_status_and_records_an_outbox_event(): void
    {
        $proposal = Proposal::factory()->create();

        $this->postJson("/api/proposals/{$proposal->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseHas('proposals', [
            'id' => $proposal->id,
            'status' => 'approved',
        ]);

        $this->assertDatabaseCount('outbox', 1);

        $event = DB::table('outbox')->first();

        $this->assertSame('proposta.aprovada', $event->event_type);
        $this->assertNull($event->published_at);
        $this->assertNotEmpty($event->message_id);
        $this->assertSame(
            $proposal->id,
            json_decode($event->payload, true)['proposal_id'],
        );
    }

    public function test_approving_twice_returns_conflict_and_does_not_duplicate_the_event(): void
    {
        $proposal = Proposal::factory()->create();

        $this->postJson("/api/proposals/{$proposal->id}/approve")->assertOk();
        $this->postJson("/api/proposals/{$proposal->id}/approve")->assertStatus(409);

        $this->assertDatabaseCount('outbox', 1);
    }

    public function test_an_already_approved_proposal_cannot_be_approved_again(): void
    {
        $proposal = Proposal::factory()->approved()->create();

        $this->postJson("/api/proposals/{$proposal->id}/approve")->assertStatus(409);

        $this->assertDatabaseCount('outbox', 0);
    }

    public function test_approving_an_unknown_proposal_returns_not_found(): void
    {
        $this->postJson('/api/proposals/999999/approve')->assertNotFound();

        $this->assertDatabaseCount('outbox', 0);
    }

    public function test_proposal_stays_pending_when_the_outbox_write_fails(): void
    {
        $proposal = Proposal::factory()->create();

        // Falha depois do UPDATE do status e antes do INSERT na outbox.
        OutboxEvent::creating(function () {
            throw new RuntimeException('outbox indisponivel');
        });

        $this->postJson("/api/proposals/{$proposal->id}/approve")
            ->assertServerError();

        $this->assertDatabaseHas('proposals', [
            'id' => $proposal->id,
            'status' => 'pending',
        ]);
        $this->assertDatabaseCount('outbox', 0);
    }
}
