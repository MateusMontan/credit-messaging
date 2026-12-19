<?php

namespace Tests\Unit;

use App\Models\Proposal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProposalFactoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_factory_creates_a_pending_proposal(): void
    {
        $proposal = Proposal::factory()->create();

        $this->assertSame('pending', $proposal->status);
        $this->assertMatchesRegularExpression('/^\d{11}$/', $proposal->customer_document);
    }

    public function test_factory_can_create_an_approved_proposal(): void
    {
        $proposal = Proposal::factory()->approved()->create();

        $this->assertSame('approved', $proposal->status);
    }
}
