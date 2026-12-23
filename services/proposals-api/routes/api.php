<?php

use App\Http\Controllers\BurnboxWebhookController;
use App\Http\Controllers\DeadLetterController;
use App\Http\Controllers\ProposalController;
use App\Http\Controllers\SignatureWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/proposals', [ProposalController::class, 'store']);
Route::post('/proposals/{proposal}/approve', [ProposalController::class, 'approve']);
Route::post('/dlq/{queue}/reprocess', [DeadLetterController::class, 'reprocess']);
Route::post('/webhooks/signature', SignatureWebhookController::class);
Route::post('/webhooks/burnbox', BurnboxWebhookController::class);
