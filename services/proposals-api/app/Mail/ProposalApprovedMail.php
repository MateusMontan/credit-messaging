<?php

namespace App\Mail;

use App\Models\Proposal;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class ProposalApprovedMail extends Mailable
{
    public function __construct(public readonly Proposal $proposal) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Sua proposta #{$this->proposal->id} foi aprovada");
    }

    public function content(): Content
    {
        $name = e($this->proposal->customer_name);
        $amount = number_format($this->proposal->amount_cents / 100, 2, ',', '.');

        return new Content(htmlString: "<p>Olá, {$name}!</p><p>Sua proposta de R$ {$amount} foi aprovada.</p>");
    }
}
