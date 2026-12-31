<?php

use App\Domains\Automation\Http\Controllers\BotConfigController;
use App\Domains\Campaigns\Http\Controllers\CampaignController;
use App\Domains\Catalog\Http\Controllers\CatalogController;
use App\Domains\ContactForwarding\Http\Controllers\ContactForwardController;
use App\Domains\ContactForwarding\Http\Controllers\ContactGroupController;
use App\Domains\Contacts\Http\Controllers\ContactController;
use App\Domains\GroupForwarding\Http\Controllers\GroupForwardController;
use App\Domains\GroupForwarding\Http\Controllers\GroupJoinController;
use App\Domains\GroupForwarding\Http\Controllers\PromoStudioController;
use App\Domains\Inbox\Http\Controllers\InboxController;
use App\Domains\Media\Http\Controllers\MediaController;
use App\Domains\System\Http\Controllers\AuditLogController;
use App\Domains\System\Http\Controllers\SystemHealthController;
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
    Route::post('/accounts/{account}/reset', [WhatsappAccountController::class, 'reset'])->name('accounts.reset');
    Route::post('/accounts/{account}/verify', [WhatsappAccountController::class, 'verify'])->name('accounts.verify');
    Route::post('/accounts/{account}/logout', [WhatsappAccountController::class, 'logout'])->name('accounts.logout');
    Route::put('/accounts/{account}/admins', [WhatsappAccountController::class, 'syncAdmins'])->name('accounts.admins.sync');
    Route::patch('/accounts/{account}/pacing', [WhatsappAccountController::class, 'updatePacing'])->name('accounts.pacing.update');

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

    Route::get('/contacts', [ContactController::class, 'index'])->name('contacts.index');
    Route::post('/contacts/import', [ContactController::class, 'import'])->name('contacts.import');
    Route::post('/contacts/waha-sync/preview', [ContactController::class, 'previewWahaSync'])
        ->middleware('throttle:10,1')
        ->name('contacts.waha-sync.preview');
    Route::post('/contacts/waha-sync/commit', [ContactController::class, 'commitWahaSync'])
        ->name('contacts.waha-sync.commit');
    Route::patch('/contacts/{contact}/tags', [ContactController::class, 'updateTags'])->name('contacts.tags.update');
    Route::post('/contacts/{contact}/consent', [ContactController::class, 'updateConsent'])->name('contacts.consent.update');
    Route::post('/contacts/{contact}/merge', [ContactController::class, 'merge'])->name('contacts.merge');
    Route::get('/contacts/{contact}/consent-history', [ContactController::class, 'consentHistory'])->name('contacts.consent.history');

    Route::get('/campaigns', [CampaignController::class, 'index'])->name('campaigns.index');
    Route::get('/campaigns/create', [CampaignController::class, 'create'])->name('campaigns.create');
    Route::get('/campaigns/audience-preview', [CampaignController::class, 'audiencePreview'])->name('campaigns.audience-preview');
    Route::post('/campaigns', [CampaignController::class, 'store'])->name('campaigns.store');
    Route::get('/campaigns/{campaign}', [CampaignController::class, 'show'])->name('campaigns.show');
    Route::post('/campaigns/{campaign}/confirm', [CampaignController::class, 'confirm'])->name('campaigns.confirm');
    Route::post('/campaigns/{campaign}/pause', [CampaignController::class, 'pause'])->name('campaigns.pause');
    Route::post('/campaigns/{campaign}/resume', [CampaignController::class, 'resume'])->name('campaigns.resume');
    Route::post('/campaigns/{campaign}/cancel', [CampaignController::class, 'cancel'])->name('campaigns.cancel');
    Route::post('/campaigns/{campaign}/retry-failed', [CampaignController::class, 'retryFailed'])->name('campaigns.retry-failed');
    Route::prefix('/campaigns/{campaign}')->scopeBindings()->group(function (): void {
        Route::post('/recipients/{recipient}/check-waha', [CampaignController::class, 'checkWahaRecipient'])->name('campaigns.recipients.check-waha');
        Route::post('/recipients/{recipient}/resolve', [CampaignController::class, 'resolveRecipient'])->name('campaigns.recipients.resolve');
    });

    Route::get('/health', [SystemHealthController::class, 'index'])->name('health.index');
    Route::post('/health/sync-sessions', [SystemHealthController::class, 'syncSessions'])->name('health.sync-sessions');
    Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');

    Route::get('/group-forwards', [GroupForwardController::class, 'index'])->name('group-forwards.index');
    Route::post('/group-forwards/sync-groups', [GroupForwardController::class, 'syncGroups'])
        ->middleware('throttle:10,1')
        ->name('group-forwards.sync-groups');
    Route::patch('/group-forwards/groups/{group}/tags', [GroupForwardController::class, 'updateGroupTags'])
        ->name('group-forwards.groups.tags');
    Route::get('/group-forwards/source-chats', [GroupForwardController::class, 'sourceChats'])
        ->name('group-forwards.source-chats');
    Route::get('/group-forwards/source-messages', [GroupForwardController::class, 'sourceMessages'])
        ->name('group-forwards.source-messages');
    Route::get('/group-forwards/promo-studio', [PromoStudioController::class, 'index'])->name('group-forwards.promo-studio.index');
    Route::post('/group-forwards/promo-studio/templates', [PromoStudioController::class, 'saveTemplate'])->name('group-forwards.promo-studio.templates.store');
    Route::delete('/group-forwards/promo-studio/templates/{template}', [PromoStudioController::class, 'destroyTemplate'])->name('group-forwards.promo-studio.templates.destroy');
    Route::post('/group-forwards/promo-studio/stage', [PromoStudioController::class, 'stage'])
        ->middleware('throttle:15,1')
        ->name('group-forwards.promo-studio.stage');
    Route::get('/group-forwards/join', [GroupJoinController::class, 'index'])->name('group-joins.index');
    Route::post('/group-forwards/join', [GroupJoinController::class, 'store'])->name('group-joins.store');
    Route::get('/group-forwards/join/{batch}', [GroupJoinController::class, 'show'])->name('group-joins.show');
    Route::post('/group-forwards/join/{batch}/pause', [GroupJoinController::class, 'pause'])->name('group-joins.pause');
    Route::post('/group-forwards/join/{batch}/resume', [GroupJoinController::class, 'resume'])->name('group-joins.resume');
    Route::post('/group-forwards/join/{batch}/cancel', [GroupJoinController::class, 'cancel'])->name('group-joins.cancel');
    Route::post('/group-forwards/join/{batch}/retry-failed', [GroupJoinController::class, 'retryFailed'])->name('group-joins.retry-failed');
    Route::get('/group-forwards/create', [GroupForwardController::class, 'create'])->name('group-forwards.create');
    Route::post('/group-forwards', [GroupForwardController::class, 'store'])->name('group-forwards.store');
    Route::get('/group-forwards/{job}', [GroupForwardController::class, 'show'])->name('group-forwards.show');
    Route::post('/group-forwards/{job}/pause', [GroupForwardController::class, 'pauseJob'])->name('group-forwards.pause');
    Route::post('/group-forwards/{job}/resume', [GroupForwardController::class, 'resumeJob'])->name('group-forwards.resume');
    Route::post('/group-forwards/{job}/cancel', [GroupForwardController::class, 'cancelJob'])->name('group-forwards.cancel');
    Route::post('/group-forwards/{job}/runs/{run}/pause', [GroupForwardController::class, 'pauseRun'])->name('group-forwards.runs.pause');
    Route::post('/group-forwards/{job}/runs/{run}/resume', [GroupForwardController::class, 'resumeRun'])->name('group-forwards.runs.resume');
    Route::post('/group-forwards/{job}/runs/{run}/cancel', [GroupForwardController::class, 'cancelRun'])->name('group-forwards.runs.cancel');
    Route::post('/group-forwards/{job}/runs/{run}/retry-failed', [GroupForwardController::class, 'retryFailedRun'])->name('group-forwards.runs.retry-failed');
    Route::post('/group-forwards/{job}/deliveries/{delivery}/resolve', [GroupForwardController::class, 'resolveDelivery'])->name('group-forwards.deliveries.resolve');

    // Contact Groups (Segmen Kontak Pelanggan) & Forward Kontak Distribusi Acak
    Route::post('/contact-groups', [ContactGroupController::class, 'store'])->name('contact-groups.store');
    Route::patch('/contact-groups/{contactGroup}', [ContactGroupController::class, 'update'])->name('contact-groups.update');
    Route::post('/contact-groups/{contactGroup}/members', [ContactGroupController::class, 'syncMembers'])->name('contact-groups.members.sync');
    Route::delete('/contact-groups/{contactGroup}', [ContactGroupController::class, 'destroy'])->name('contact-groups.destroy');

    Route::get('/contact-forwards', [ContactForwardController::class, 'index'])->name('contact-forwards.index');
    Route::post('/contact-forwards/preview-schedule', [ContactForwardController::class, 'previewSchedule'])
        ->middleware('throttle:30,1')
        ->name('contact-forwards.preview-schedule');
    Route::post('/contact-forwards', [ContactForwardController::class, 'store'])->name('contact-forwards.store');
    Route::get('/contact-forwards/{contactForwardJob}', [ContactForwardController::class, 'show'])->name('contact-forwards.show');
    Route::post('/contact-forwards/{contactForwardJob}/pause', [ContactForwardController::class, 'pause'])->name('contact-forwards.pause');
    Route::post('/contact-forwards/{contactForwardJob}/resume', [ContactForwardController::class, 'resume'])->name('contact-forwards.resume');
    Route::post('/contact-forwards/{contactForwardJob}/cancel', [ContactForwardController::class, 'cancel'])->name('contact-forwards.cancel');
    Route::post('/contact-forwards/runs/{run}/pause', [ContactForwardController::class, 'pauseRun'])->name('contact-forwards.runs.pause');
    Route::post('/contact-forwards/runs/{run}/resume', [ContactForwardController::class, 'resumeRun'])->name('contact-forwards.runs.resume');
    Route::post('/contact-forwards/runs/{run}/cancel', [ContactForwardController::class, 'cancelRun'])->name('contact-forwards.runs.cancel');
    Route::post('/contact-forwards/runs/{run}/retry-failed', [ContactForwardController::class, 'retryFailedRun'])->name('contact-forwards.runs.retry-failed');
    Route::post('/contact-forwards/deliveries/{delivery}/resolve', [ContactForwardController::class, 'resolveDelivery'])->name('contact-forwards.deliveries.resolve');
});
