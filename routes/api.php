<?php

use App\Http\Controllers\Api\LovaAppController;
use Illuminate\Support\Facades\Route;

// Préfixe automatique « /api » ; CORS ouvert par défaut sur api/* (config cors de Laravel).
Route::get('/lova-apps', [LovaAppController::class, 'index'])->name('api.lova-apps');
