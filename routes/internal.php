<?php

use App\Domains\Waha\Http\Controllers\WahaWebhookController;
use App\Domains\Waha\Http\Middleware\VerifyWahaHmacMiddleware;
use Illuminate\Support\Facades\Route;

Route::post('/internal/webhooks/waha', WahaWebhookController::class)
    ->middleware([VerifyWahaHmacMiddleware::class])
    ->name('internal.webhooks.waha');
