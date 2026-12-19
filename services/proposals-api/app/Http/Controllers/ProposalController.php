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
        DB::transaction(function () use ($proposal) {
            // status nao e fillable de proposito: so o servidor decide aprovar
            $proposal->forceFill(['status' => 'approved'])->save();

            OutboxEvent::create([
                'message_id' => (string) Str::uuid(),
                'event_type' => 'proposta.aprovada',
                'payload' => ['proposal_id' => $proposal->id],
            ]);
        });

        return response()->json(['data' => $proposal->fresh()]);
    }
}
