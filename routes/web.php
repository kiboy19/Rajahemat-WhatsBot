<?php

use App\Domains\Inbox\Http\Controllers\InboxController;
use App\Domains\Media\Http\Controllers\MediaController;
use App\Domains\Waha\Http\Controllers\WhatsappAccountController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\UserManagementController;
use Illuminate\Support\Facades\Route;

Route::get('/', function (\Illuminate\Http\Request $request) {
    return $request->user()
        ? redirect()->route('inbox.index')
        : redirect()->route('login');
});

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1')->name('login.attempt');
});

Route::middleware(['auth', 'active'])->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/users', [UserManagementController::class, 'index'])->name('users.index');
    Route::post('/users', [UserManagementController::class, 'store'])->name('users.store');
    Route::patch('/users/{user}', [UserManagementController::class, 'update'])->name('users.update');
    Route::put('/users/{user}/accounts', [UserManagementController::class, 'syncAccounts'])->name('users.accounts.sync');

    Route::get('/media/{mediaAsset}', [MediaController::class, 'show'])->name('media.show');

    Route::get('/accounts', [WhatsappAccountController::class, 'index'])->name('accounts.index');
    Route::post('/accounts', [WhatsappAccountController::class, 'store'])->name('accounts.store');
    Route::get('/accounts/{account}/qr', [WhatsappAccountController::class, 'qr'])->name('accounts.qr');
    Route::post('/accounts/{account}/sync', [WhatsappAccountController::class, 'sync'])->name('accounts.sync');
    Route::post('/accounts/{account}/start', [WhatsappAccountController::class, 'start'])->name('accounts.start');
    Route::post('/accounts/{account}/verify', [WhatsappAccountController::class, 'verify'])->name('accounts.verify');
    Route::post('/accounts/{account}/logout', [WhatsappAccountController::class, 'logout'])->name('accounts.logout');
    Route::put('/accounts/{account}/admins', [WhatsappAccountController::class, 'syncAdmins'])->name('accounts.admins.sync');

    Route::get('/inbox', [InboxController::class, 'index'])->name('inbox.index');
    Route::get('/inbox/{conversation}', [InboxController::class, 'index'])->name('inbox.show');
    Route::post('/inbox/{conversation}/takeover', [InboxController::class, 'takeover'])->name('inbox.takeover');
    Route::post('/inbox/{conversation}/release', [InboxController::class, 'release'])->name('inbox.release');
    Route::post('/inbox/{conversation}/messages', [InboxController::class, 'sendMessage'])->name('inbox.messages.store');
});
