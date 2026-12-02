<?php

use App\Domains\Automation\Http\Controllers\BotConfigController;
use App\Domains\Catalog\Http\Controllers\CatalogController;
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

    Route::prefix('/accounts/{account}')->scopeBindings()->group(function (): void {
        Route::get('/bot-config', [BotConfigController::class, 'edit'])->name('bot-config.edit');
        Route::put('/bot-config/schedule', [BotConfigController::class, 'updateSchedule'])->name('bot-config.schedule.update');
        Route::post('/bot-config/holidays', [BotConfigController::class, 'storeHoliday'])->name('bot-config.holidays.store');
        Route::delete('/bot-config/holidays/{holiday}', [BotConfigController::class, 'destroyHoliday'])->name('bot-config.holidays.destroy');
        Route::post('/bot-config/menus', [BotConfigController::class, 'storeMenu'])->name('bot-config.menus.store');
        Route::patch('/bot-config/menus/{menuNode}', [BotConfigController::class, 'updateMenu'])->name('bot-config.menus.update');
        Route::delete('/bot-config/menus/{menuNode}', [BotConfigController::class, 'destroyMenu'])->name('bot-config.menus.destroy');
        Route::post('/bot-config/keywords', [BotConfigController::class, 'storeKeyword'])->name('bot-config.keywords.store');
        Route::delete('/bot-config/keywords/{keywordRule}', [BotConfigController::class, 'destroyKeyword'])->name('bot-config.keywords.destroy');
        Route::post('/bot-config/publish', [BotConfigController::class, 'publish'])->name('bot-config.publish');

        Route::get('/catalog', [CatalogController::class, 'index'])->name('catalog.index');
        Route::post('/catalog', [CatalogController::class, 'store'])->name('catalog.store');
        Route::patch('/catalog/{catalogItem}', [CatalogController::class, 'update'])->name('catalog.update');
        Route::delete('/catalog/{catalogItem}', [CatalogController::class, 'destroy'])->name('catalog.destroy');
    });

    Route::get('/inbox', [InboxController::class, 'index'])->name('inbox.index');
    Route::get('/inbox/{conversation}', [InboxController::class, 'index'])->name('inbox.show');
    Route::post('/inbox/{conversation}/takeover', [InboxController::class, 'takeover'])->name('inbox.takeover');
    Route::post('/inbox/{conversation}/release', [InboxController::class, 'release'])->name('inbox.release');
    Route::post('/inbox/{conversation}/messages', [InboxController::class, 'sendMessage'])->name('inbox.messages.store');
});
