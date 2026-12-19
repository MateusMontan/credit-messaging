<?php

namespace App\Http\Controllers;

use App\Models\Proposal;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SignatureWebhookController extends Controller
{
    public function __invoke(Request $request): Response
    {
        if (! $this->hasValidSignature($request)) {
            return response(status: 401);
        }

        $signatureId = (string) $request->input('signature_id');

        // O webhook pode chegar antes de o consumer gravar o signature_id:
        // nesse caso adota o id na proposta que ainda nao tem assinatura.
        $proposal = Proposal::where('signature_id', $signatureId)->first()
            ?? Proposal::whereKey($request->input('proposal_id'))->whereNull('signature_id')->first();

        if ($proposal === null) {
            return response(status: 404);
        }

        if ($request->input('status') === 'signed') {
            $proposal->forceFill([
                'signature_id' => $signatureId,
                'signature_status' => 'signed',
            ])->save();
        }

        return response()->noContent();
    }

    /** HMAC-SHA256 do corpo cru com o segredo compartilhado, no header X-Signature. */
    private function hasValidSignature(Request $request): bool
    {
        $received = (string) $request->header('X-Signature', '');
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), (string) config('services.partner.webhook_secret'));

        return $received !== '' && hash_equals($expected, $received);
    }
}
