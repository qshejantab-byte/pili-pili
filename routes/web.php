<?php

use App\Http\Controllers\ProviderWebhookController;
use Illuminate\Support\Facades\Route;

// Where Pesapal sends the customer's browser after paying (proves nothing; triggers a status check).
Route::get('/payments/return/pesapal', [ProviderWebhookController::class, 'pesapalReturn'])->middleware('throttle:60,1');

// The print station installer (built by agent/installer/build-installer.ps1). It holds no key: pairing gives it one.
Route::get('/downloads/pili-print-station-setup.exe', function () {
    $file = storage_path('app/downloads/PILI-Print-Station-Setup.exe');
    abort_unless(is_file($file), 404);

    return response()->download($file, 'PILI-Print-Station-Setup.exe', ['Content-Type' => 'application/vnd.microsoft.portable-executable']);
})->middleware('throttle:30,1');

// The Vue PWA handles every non-API path.
Route::view('/{any?}', 'app')->where('any', '^(?!api|up|sanctum|build|payments/return|downloads/).*$');
