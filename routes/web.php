<?php

use App\Http\Controllers\ProviderWebhookController;
use Illuminate\Support\Facades\Route;

// Where Pesapal sends the customer's browser after paying (proves nothing; triggers a status check).
Route::get('/payments/return/pesapal', [ProviderWebhookController::class, 'pesapalReturn'])->middleware('throttle:60,1');

// The Vue PWA handles every non-API path.
Route::view('/{any?}', 'app')->where('any', '^(?!api|up|sanctum|build|payments/return).*$');
