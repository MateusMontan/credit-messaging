<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreateProposalTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_a_pending_proposal(): void
    {
        $payload = [
            'customer_name' => 'Maria Silva',
            'customer_document' => '12345678909',
            'customer_email' => 'maria@example.com',
            'amount_cents' => 500000,
            'term_months' => 24,
        ];

        $response = $this->postJson('/api/proposals', $payload);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.customer_name', 'Maria Silva')
            ->assertJsonPath('data.amount_cents', 500000);

        $this->assertDatabaseHas('proposals', [
            'customer_document' => '12345678909',
            'customer_email' => 'maria@example.com',
            'status' => 'pending',
        ]);
    }
}
