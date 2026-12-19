<?php

namespace App\Messaging\Handlers;

use App\Contracts\MessageHandler;
use App\Models\Proposal;
use Illuminate\Support\Facades\Http;

/**
 * Consumer do signature.q: pede ao parceiro a assinatura digital do contrato.
 * O parceiro e instavel de proposito: qualquer erro HTTP ou de conexao sobe como
 * excecao e o runner faz o retry com backoff. A message_id viaja como chave de
 * idempotencia, entao repetir o pedido nao cria duas assinaturas no parceiro.
 */
class RequestSignatureHandler implements MessageHandler
{
    public function handle(array $payload, string $messageId): void
    {
        $proposal = Proposal::findOrFail($payload['proposal_id']);

        $response = Http::timeout((int) config('services.partner.timeout', 3))
            ->acceptJson()
            ->post(rtrim(config('services.partner.url'), '/').'/signatures', [
                'proposal_id' => $proposal->id,
                'idempotency_key' => $messageId,
            ])
            ->throw();

        // O webhook pode ja ter chegado e marcado como assinada: nao regride o status.
        $proposal->forceFill([
            'signature_id' => $response->json('signature_id'),
            'signature_status' => $proposal->signature_status ?? 'pending',
        ])->save();
    }
}
