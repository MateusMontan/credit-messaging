<?php

namespace Tests\Feature\Handlers;

use App\Mail\ProposalApprovedMail;
use App\Messaging\Handlers\SendApprovalEmailHandler;
use App\Models\Proposal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SendApprovalEmailHandlerTest extends TestCase
{
    use RefreshDatabase;

    public function test_sends_the_approval_email_to_the_customer(): void
    {
        Mail::fake();
        $proposal = Proposal::factory()->approved()->create([
            'customer_name' => 'Maria Silva',
            'customer_email' => 'maria@example.com',
        ]);

        $this->app->make(SendApprovalEmailHandler::class)
            ->handle(['proposal_id' => $proposal->id], 'msg-1');

        Mail::assertSent(ProposalApprovedMail::class, function (ProposalApprovedMail $mail) {
            return $mail->hasTo('maria@example.com')
                && str_contains($mail->render(), 'Maria Silva');
        });
        Mail::assertSentCount(1);
    }

    public function test_fails_when_the_proposal_does_not_exist(): void
    {
        Mail::fake();

        $this->expectException(ModelNotFoundException::class);

        $this->app->make(SendApprovalEmailHandler::class)
            ->handle(['proposal_id' => 999999], 'msg-1');
    }
}
