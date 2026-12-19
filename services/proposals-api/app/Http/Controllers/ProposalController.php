<?php

namespace App\Http\Controllers;

use App\Models\Proposal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProposalController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $proposal = Proposal::create($request->only([
            'customer_name',
            'customer_document',
            'amount_cents',
            'term_months',
        ]));

        return response()->json(['data' => $proposal->fresh()], 201);
    }
}
