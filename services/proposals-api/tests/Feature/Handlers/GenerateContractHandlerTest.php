<?php

namespace Tests\Feature\Handlers;

use App\Messaging\Handlers\GenerateContractHandler;
use App\Models\Proposal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GenerateContractHandlerTest extends TestCase
{
    use RefreshDatabase;

    public function test_generates_a_pdf_contract_for_the_proposal(): void
    {
        Storage::fake('local');
        $proposal = Proposal::factory()->approved()->create(['customer_name' => 'Maria Silva']);

        $this->app->make(GenerateContractHandler::class)
            ->handle(['proposal_id' => $proposal->id], 'msg-1');

        $path = "contracts/proposal-{$proposal->id}.pdf";
        Storage::disk('local')->assertExists($path);
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get($path));
    }

    public function test_running_twice_keeps_a_single_contract_file(): void
    {
        Storage::fake('local');
        $proposal = Proposal::factory()->approved()->create();
        $handler = $this->app->make(GenerateContractHandler::class);

        $handler->handle(['proposal_id' => $proposal->id], 'msg-1');
        $handler->handle(['proposal_id' => $proposal->id], 'msg-1');

        $this->assertCount(1, Storage::disk('local')->allFiles('contracts'));
    }

    public function test_fails_when_the_proposal_does_not_exist(): void
    {
        Storage::fake('local');

        $this->expectException(ModelNotFoundException::class);

        $this->app->make(GenerateContractHandler::class)
            ->handle(['proposal_id' => 999999], 'msg-1');
    }
}
