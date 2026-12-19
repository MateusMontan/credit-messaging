<?php

namespace App\Messaging\Handlers;

use App\Contracts\MessageHandler;
use App\Models\Proposal;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\Storage;

/**
 * Consumer do contract.q: gera o contrato em PDF da proposta aprovada.
 * O nome do arquivo depende so da proposta, entao rodar de novo sobrescreve
 * o mesmo arquivo em vez de criar outro.
 */
class GenerateContractHandler implements MessageHandler
{
    public function handle(array $payload, string $messageId): void
    {
        $proposal = Proposal::findOrFail($payload['proposal_id']);

        $pdf = new Dompdf();
        $pdf->loadHtml($this->html($proposal));
        $pdf->render();

        Storage::disk('local')->put("contracts/proposal-{$proposal->id}.pdf", $pdf->output());
    }

    private function html(Proposal $proposal): string
    {
        $name = e($proposal->customer_name);
        $document = e($proposal->customer_document);
        $amount = number_format($proposal->amount_cents / 100, 2, ',', '.');

        return <<<HTML
            <h1>Contrato de crédito nº {$proposal->id}</h1>
            <p>Cliente: <strong>{$name}</strong> (documento {$document})</p>
            <p>Valor: R$ {$amount} em {$proposal->term_months} meses.</p>
            <p>Status da proposta: {$proposal->status}.</p>
            HTML;
    }
}
