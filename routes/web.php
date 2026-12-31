<?php

use App\Modules\Auth\Controllers\SocialLoginController;
use App\Modules\CliAuth\Controllers\Web\PairingApprovalController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function () {
    Route::get('/cli/pair', [PairingApprovalController::class, 'create'])
        ->name('cli.pair');
});

Route::prefix('auth/{provider}')->middleware('throttle:30,1')->group(function () {
    Route::get('redirect', [SocialLoginController::class, 'redirect'])->name('social-login.redirect');
    Route::get('callback', [SocialLoginController::class, 'callback'])->name('social-login.callback');
});
