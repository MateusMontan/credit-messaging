<?php

namespace App\Messaging\Handlers;

use App\Contracts\MessageHandler;
use App\Mail\ProposalApprovedMail;
use App\Models\Proposal;
use Illuminate\Support\Facades\Mail;

/** Consumer do notification.q: avisa o cliente por e-mail que a proposta foi aprovada. */
class SendApprovalEmailHandler implements MessageHandler
{
    public function handle(array $payload, string $messageId): void
    {
        $proposal = Proposal::findOrFail($payload['proposal_id']);

        Mail::to($proposal->customer_email)->send(new ProposalApprovedMail($proposal));
    }
}
