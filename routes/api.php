<?php

use App\Http\Controllers\MiniApp\MiniAppController;
use App\Http\Middleware\EnsureMiniAppSection;
use App\Http\Middleware\VerifyTelegramInitData;
use Illuminate\Support\Facades\Route;

/**
 * Telegram Mini App API (user, 2026-10-21). Stateless: no session or cookies. Every request carries Telegram's signed
 * initData (VerifyTelegramInitData: HMAC with the assistant bot token + auth_date age) and is rate limited per
 * Telegram user. Section routes also need the section (EnsureMiniAppSection, from the approved company types).
 */
Route::prefix('mini-app')->name('mini-app.')->middleware([VerifyTelegramInitData::class, 'throttle:mini-app'])->group(function () {
    Route::get('state', [MiniAppController::class, 'state'])->name('state');
    Route::get('sections', [MiniAppController::class, 'sections'])->name('sections');

    Route::get('stir/{stir}', [MiniAppController::class, 'stir'])
        ->where('stir', '\d{9}')
        ->middleware('throttle:mini-app-stir')
        ->name('stir');

    Route::post('registration', [MiniAppController::class, 'register'])
        ->middleware('throttle:mini-app-submit')
        ->name('registration');

    Route::get('offers', [MiniAppController::class, 'offers'])->middleware(EnsureMiniAppSection::class.':offers')->name('offers');
    Route::get('orders', [MiniAppController::class, 'orders'])->middleware(EnsureMiniAppSection::class.':orders')->name('orders');
    Route::get('purchase-orders', [MiniAppController::class, 'purchaseOrders'])->middleware(EnsureMiniAppSection::class.':purchase_orders')->name('purchase-orders');
});
