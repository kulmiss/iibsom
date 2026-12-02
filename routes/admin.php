<?php

use App\Http\Controllers\Admin\ActivityController;
use App\Http\Controllers\Admin\AdController;
use App\Http\Controllers\Admin\AppearanceController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\BannerController;
use App\Http\Controllers\Admin\BlockedPhoneController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\ContactMessageController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\FeatureController;
use App\Http\Controllers\Admin\GuideController;
use App\Http\Controllers\Admin\HomePageController;
use App\Http\Controllers\Admin\LocationController;
use App\Http\Controllers\Admin\PageAdminController;
use App\Http\Controllers\Admin\PaymentController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\ReviewController;
use App\Http\Controllers\Admin\ScamNumberController;
use App\Http\Controllers\Admin\SearchController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\SetupController;
use App\Http\Controllers\Admin\ShopController;
use App\Http\Controllers\Admin\SiteColorController;
use App\Http\Controllers\Admin\SpaController;
use App\Http\Controllers\Admin\StaffController;
use App\Http\Controllers\Admin\SystemController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\VerificationController;
use App\Http\Controllers\Admin\WatchdogController;
use Illuminate\Support\Facades\Route;

/*
| Super Admin. JSON API under /admin/api, the React app for every other /admin/* URL.
| Loaded with the "web" middleware (session + CSRF) in bootstrap/app.php.
*/

Route::prefix('admin/api')->group(function () {
    // Sign-in steps (not signed in yet).
    Route::middleware('throttle:20,1')->group(function () {
        Route::post('/login', [AuthController::class, 'login'])->name('admin.api.login');
        Route::get('/2fa/setup', [AuthController::class, 'setup'])->name('admin.api.2fa.setup');
        Route::post('/2fa/confirm', [AuthController::class, 'confirm'])->name('admin.api.2fa.confirm');
        Route::post('/2fa/verify', [AuthController::class, 'verify'])->name('admin.api.2fa.verify');
    });

    Route::get('/session', [AuthController::class, 'session'])->middleware('throttle:60,1')->name('admin.api.session');

    Route::middleware('admin')->group(function () {
        Route::get('/me', [AuthController::class, 'me'])->name('admin.api.me');

        // First-time setup wizard (Super Admin).
        Route::middleware(['feature:admin.setup_wizard', 'admin.can:settings.manage'])->group(function () {
            Route::get('/setup', [SetupController::class, 'show'])->name('admin.api.setup');
            Route::post('/setup', [SetupController::class, 'store'])->middleware('throttle:10,1')->name('admin.api.setup.store');
            Route::post('/setup/skip', [SetupController::class, 'skip'])->name('admin.api.setup.skip');
        });

        // Super Admin guide ("?" buttons, Guide page, print and PDF): every staff member.
        Route::middleware('feature:help.admin_guide')->group(function () {
            Route::get('/guide', [GuideController::class, 'index'])->name('admin.api.guide');
            Route::get('/guide/print', [GuideController::class, 'print'])->name('admin.api.guide.print');
            Route::get('/guide/pdf', [GuideController::class, 'pdf'])->name('admin.api.guide.pdf');
        });
        Route::post('/logout', [AuthController::class, 'logout'])->name('admin.api.logout');

        // Global search (PR 102): each group checks its own permission.
        Route::get('/search', SearchController::class)->middleware('throttle:120,1')->name('admin.api.search');
        Route::get('/dashboard', DashboardController::class)->middleware('admin.can:dashboard.view')->name('admin.api.dashboard');
        Route::get('/activity', ActivityController::class)->middleware('admin.can:activity.view')->name('admin.api.activity');

        // Ads
        Route::get('/ads', [AdController::class, 'index'])->middleware('admin.can:ads.view');
        Route::post('/ads/bulk', [AdController::class, 'bulk']); // checks its own permission
        Route::get('/ads/{ad}', [AdController::class, 'show'])->middleware('admin.can:ads.view')->withTrashed();
        Route::post('/ads/{ad}/approve', [AdController::class, 'approve'])->middleware('admin.can:ads.moderate');
        Route::post('/ads/{ad}/reject', [AdController::class, 'reject'])->middleware('admin.can:ads.moderate');
        Route::put('/ads/{ad}', [AdController::class, 'update'])->middleware('admin.can:ads.edit');
        Route::delete('/ads/{ad}', [AdController::class, 'destroy'])->middleware('admin.can:ads.delete');

        // Users (customers) + blocked phone numbers
        Route::get('/users', [UserController::class, 'index'])->middleware('admin.can:users.view');
        Route::get('/users/{user}', [UserController::class, 'show'])->middleware('admin.can:users.view');
        Route::post('/users/{user}/ban', [UserController::class, 'ban'])->middleware('admin.can:users.ban');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->middleware(['feature:admin.delete_account', 'admin.can:users.delete']);
        Route::post('/users/{user}/unban', [UserController::class, 'unban'])->middleware('admin.can:users.ban');
        Route::post('/users/{user}/clear-flag', [UserController::class, 'clearFlag'])->middleware('admin.can:users.ban');
        // Paid boosts (Phase 2): receipt payments + ledger.
        Route::middleware(['feature:boosts', 'admin.can:payments.manage'])->group(function () {
            Route::get('/payments', [PaymentController::class, 'index']);
            Route::get('/payments/summary', [PaymentController::class, 'summary']);
            Route::get('/payments/{payment}/receipt', [PaymentController::class, 'receipt'])->middleware('throttle:60,1');
            Route::post('/payments/{payment}/approve', [PaymentController::class, 'approve']);
            Route::post('/payments/{payment}/reject', [PaymentController::class, 'reject']);
        });

        // Business shop pages (Phase 2): monthly plans turned on by an admin.
        Route::middleware(['feature:shops', 'admin.can:shops.manage'])->group(function () {
            Route::get('/shops', [ShopController::class, 'index']);
            Route::post('/shops/{shop}/activate', [ShopController::class, 'activate']);
        });

        // Contact form messages (PR 69).
        Route::middleware(['feature:site.contact_form', 'admin.can:messages.manage'])->group(function () {
            Route::get('/messages', [ContactMessageController::class, 'index']);
            Route::post('/messages/{message}/done', [ContactMessageController::class, 'done']);
            Route::post('/messages/{message}/reopen', [ContactMessageController::class, 'reopen']);
        });

        // Seller ratings (Phase 3): hide ratings that break the rules.
        Route::middleware(['feature:seller_ratings', 'admin.can:reviews.manage'])->group(function () {
            Route::get('/reviews', [ReviewController::class, 'index']);
            Route::post('/reviews/{review}/hide', [ReviewController::class, 'hide']);
            Route::post('/reviews/{review}/unhide', [ReviewController::class, 'unhide']);
        });

        // Verified badge (Phase 2): check ID photos.
        Route::middleware(['feature:verified_badge', 'admin.can:users.verify'])->group(function () {
            Route::get('/verifications', [VerificationController::class, 'index']);
            Route::get('/verifications/{verification}/photo', [VerificationController::class, 'photo'])->middleware('throttle:60,1');
            Route::post('/verifications/{verification}/approve', [VerificationController::class, 'approve']);
            Route::post('/verifications/{verification}/reject', [VerificationController::class, 'reject']);
            Route::post('/users/{user}/unverify', [VerificationController::class, 'revoke']);
        });
        // Scam number list (PR 109): staff who can ban users.
        Route::middleware(['feature:safety.scam_numbers', 'admin.can:users.ban'])->group(function () {
            Route::get('/scam-numbers', [ScamNumberController::class, 'index']);
            Route::post('/scam-numbers', [ScamNumberController::class, 'store'])->middleware('throttle:60,1');
            Route::post('/scam-numbers/{number}/remove', [ScamNumberController::class, 'remove']);
            Route::get('/scam-appeals', [ScamNumberController::class, 'appeals']);
            Route::post('/scam-appeals/{appeal}/decide', [ScamNumberController::class, 'decide']);
        });
        // "Phone confirmed" tick (PR 108): same permission as the ID checks.
        Route::middleware(['feature:sellers.phone_confirmed', 'admin.can:users.verify'])->group(function () {
            Route::post('/users/{user}/phone-confirmed', [UserController::class, 'confirmPhone']);
            Route::delete('/users/{user}/phone-confirmed', [UserController::class, 'unconfirmPhone']);
        });
        Route::get('/blocked-phones', [BlockedPhoneController::class, 'index'])->middleware('admin.can:users.view');
        Route::post('/blocked-phones', [BlockedPhoneController::class, 'store'])->middleware('admin.can:users.ban');
        Route::delete('/blocked-phones/{blockedPhone}', [BlockedPhoneController::class, 'destroy'])->middleware('admin.can:users.ban');

        // Reports
        Route::get('/reports', [ReportController::class, 'index'])->middleware('admin.can:reports.view');
        Route::post('/reports/{report}/handle', [ReportController::class, 'handle'])->middleware('admin.can:reports.handle');

        // Categories + custom fields
        Route::middleware('admin.can:categories.manage')->group(function () {
            Route::get('/categories', [CategoryController::class, 'index']);
            Route::post('/categories', [CategoryController::class, 'store']);
            Route::post('/categories/reorder', [CategoryController::class, 'reorder']);
            Route::put('/categories/{category}', [CategoryController::class, 'update']);
            Route::delete('/categories/{category}', [CategoryController::class, 'destroy']);
            Route::get('/categories/{category}/fields', [CategoryController::class, 'fields']);
            Route::post('/categories/{category}/fields', [CategoryController::class, 'storeField']);
            Route::put('/categories/{category}/fields/{field}', [CategoryController::class, 'updateField']);
            Route::delete('/categories/{category}/fields/{field}', [CategoryController::class, 'destroyField']);
        });

        // Regions, cities, areas
        Route::middleware('admin.can:locations.manage')->group(function () {
            Route::get('/locations', [LocationController::class, 'index']);
            Route::put('/regions/{region}', [LocationController::class, 'updateRegion']);
            Route::post('/cities', [LocationController::class, 'storeCity']);
            Route::put('/cities/{city}', [LocationController::class, 'updateCity']);
            Route::get('/cities/{city}/areas', [LocationController::class, 'areas']);
            Route::post('/cities/{city}/areas', [LocationController::class, 'storeArea']);
            Route::put('/areas/{area}', [LocationController::class, 'updateArea']);
            Route::post('/areas/{area}/move', [LocationController::class, 'moveArea']);
            Route::delete('/areas/{area}', [LocationController::class, 'destroyArea']);
        });

        // Feature switches
        Route::middleware('admin.can:features.manage')->group(function () {
            Route::get('/features', [FeatureController::class, 'index']);
            Route::get('/home-page', [HomePageController::class, 'index'])->middleware('feature:admin.home_page');
            Route::get('/features/launch', [FeatureController::class, 'launchPreview'])->name('admin.api.features.launch');
            Route::post('/features/launch', [FeatureController::class, 'launchApply'])->name('admin.api.features.launch.apply');
            Route::put('/features/{key}', [FeatureController::class, 'update'])->where('key', '[a-z0-9._]+');
            Route::delete('/features/{key}', [FeatureController::class, 'reset'])->where('key', '[a-z0-9._]+');
        });

        // Settings → General
        Route::get('/settings/general', [SettingsController::class, 'show'])->middleware('admin.can:settings.manage');
        Route::put('/settings/general', [SettingsController::class, 'update'])->middleware('admin.can:settings.manage');
        Route::post('/settings/weekly-summary/test', [SettingsController::class, 'testWeeklySummary'])
            ->middleware(['admin.can:settings.manage', 'throttle:5,10'])->name('admin.api.settings.weekly-test');

        // Pages + banners
        Route::middleware('admin.can:pages.manage')->group(function () {
            Route::get('/pages', [PageAdminController::class, 'index'])->name('admin.api.pages');
            Route::put('/pages/{page}', [PageAdminController::class, 'update'])->name('admin.api.pages.update');
            Route::post('/pages/preview', [PageAdminController::class, 'preview'])->name('admin.api.pages.preview');
        });
        Route::middleware('admin.can:banners.manage')->group(function () {
            Route::get('/banners', [BannerController::class, 'index'])->name('admin.api.banners');
            Route::get('/banners/options', [BannerController::class, 'options'])->name('admin.api.banners.options');
            Route::post('/banners', [BannerController::class, 'store'])->name('admin.api.banners.store');
            Route::post('/banners/{banner}', [BannerController::class, 'update'])->name('admin.api.banners.update');
            Route::delete('/banners/{banner}', [BannerController::class, 'destroy'])->name('admin.api.banners.destroy');
        });

        // Staff
        Route::middleware('admin.can:staff.manage')->group(function () {
            Route::get('/staff', [StaffController::class, 'index'])->name('admin.api.staff');
            Route::post('/staff', [StaffController::class, 'store'])->name('admin.api.staff.store');
            Route::put('/staff/{user}', [StaffController::class, 'update'])->name('admin.api.staff.update');
            Route::post('/staff/{user}/reset-2fa', [StaffController::class, 'resetTwoFactor'])->name('admin.api.staff.reset2fa');
            Route::post('/staff/{user}/reset-password', [StaffController::class, 'resetPassword'])->name('admin.api.staff.resetPassword');
            Route::delete('/staff/{user}', [StaffController::class, 'destroy'])->name('admin.api.staff.destroy');
        });

        // Watchdog (PR 96): status, problems, history, settings, test alerts.
        Route::middleware(['feature:watchdog', 'admin.can:watchdog.manage'])->group(function () {
            Route::get('/watchdog', [WatchdogController::class, 'index'])->name('admin.api.watchdog');
            Route::get('/watchdog/history', [WatchdogController::class, 'history'])->name('admin.api.watchdog.history');
            Route::post('/watchdog/problems/{problem}/fix', [WatchdogController::class, 'fix'])->name('admin.api.watchdog.fix');
            Route::post('/watchdog/problems/{problem}/mute', [WatchdogController::class, 'mute'])->name('admin.api.watchdog.mute');
            Route::get('/watchdog/settings', [WatchdogController::class, 'settings'])->name('admin.api.watchdog.settings');
            Route::put('/watchdog/settings', [WatchdogController::class, 'updateSettings'])->name('admin.api.watchdog.settings.update');
            Route::post('/watchdog/test', [WatchdogController::class, 'test'])->middleware('throttle:6,1')->name('admin.api.watchdog.test');
        });

        // System health + demo data
        Route::get('/health', [SystemController::class, 'health'])->middleware('admin.can:health.view')->name('admin.api.health');
        Route::get('/demo', [SystemController::class, 'demo'])->middleware('admin.can:demo.manage')->name('admin.api.demo');
        Route::post('/demo/delete', [SystemController::class, 'deleteDemo'])->middleware(['admin.can:demo.manage', 'throttle:3,1'])->name('admin.api.demo.delete');

        Route::get('/settings/appearance', [AppearanceController::class, 'show'])->name('admin.api.appearance');
        Route::put('/settings/appearance', [AppearanceController::class, 'update'])->middleware('admin.can:settings.manage')->name('admin.api.appearance.update');
        // Website colour (PR 88)
        Route::middleware(['admin.can:settings.manage', 'feature:site.custom_color'])->group(function () {
            Route::get('/settings/site-color', [SiteColorController::class, 'show']);
            Route::post('/settings/site-color/check', [SiteColorController::class, 'check'])->middleware('throttle:120,1');
            Route::put('/settings/site-color', [SiteColorController::class, 'update']);
        });
    });

    Route::any('/{any}', fn () => response()->json(['message' => 'Not found.'], 404))->where('any', '.*');
});

Route::get('/admin/{path?}', SpaController::class)->where('path', '.*')->name('admin.app');
