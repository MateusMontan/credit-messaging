<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProposalRequest;
use App\Models\OutboxEvent;
use App\Models\Proposal;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProposalController extends Controller
{
    public function store(StoreProposalRequest $request): JsonResponse
    {
        $proposal = Proposal::create($request->validated());

        return response()->json(['data' => $proposal->fresh()], 201);
    }

    public function approve(Proposal $proposal): JsonResponse
    {
        // Status e evento na mesma transacao: ou grava os dois, ou nenhum.
        $approved = DB::transaction(function () use ($proposal) {
            // Relê a proposta com lock: duas aprovações simultâneas esperam uma pela outra,
            // e a segunda já enxerga o status approved.
            $locked = Proposal::whereKey($proposal->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'pending') {
                return null;
            }

            // status nao e fillable de proposito: so o servidor decide aprovar
            $locked->forceFill(['status' => 'approved'])->save();

            OutboxEvent::create([
                'message_id' => (string) Str::uuid(),
                'event_type' => 'proposta.aprovada',
                'payload' => ['proposal_id' => $locked->id],
            ]);

            return $locked;
        });

        if ($approved === null) {
            return response()->json(['message' => 'Proposta já foi aprovada.'], 409);
        }

        return response()->json(['data' => $approved->fresh()]);
    }
}
