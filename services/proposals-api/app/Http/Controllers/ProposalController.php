<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProposalRequest;
use App\Models\Proposal;
use Illuminate\Http\JsonResponse;

class ProposalController extends Controller
{
    public function store(StoreProposalRequest $request): JsonResponse
    {
        $proposal = Proposal::create($request->validated());

        return response()->json(['data' => $proposal->fresh()], 201);
    }
}
