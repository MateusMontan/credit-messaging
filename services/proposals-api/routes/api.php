<?php

use App\Http\Controllers\ProposalController;
use App\Http\Controllers\SignatureWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/proposals', [ProposalController::class, 'store']);
Route::post('/proposals/{proposal}/approve', [ProposalController::class, 'approve']);
Route::post('/webhooks/signature', SignatureWebhookController::class);
