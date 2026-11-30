<?php

use Illuminate\Support\Facades\Route;

// The Vue PWA handles every non-API path.
Route::view('/{any?}', 'app')->where('any', '^(?!api|up|sanctum|build).*$');
