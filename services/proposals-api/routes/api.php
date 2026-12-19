<?php

use App\Http\Controllers\ProposalController;
use Illuminate\Support\Facades\Route;

Route::post('/proposals', [ProposalController::class, 'store']);
