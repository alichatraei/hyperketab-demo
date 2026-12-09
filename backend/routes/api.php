<?php

use App\Http\Controllers\Api\V1\AppController;
use App\Http\Controllers\Api\V1\AudioController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CartController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\HomeController;
use App\Http\Controllers\Api\V1\HooksController;
use App\Http\Controllers\Api\V1\InboxController;
use App\Http\Controllers\Api\V1\LibraryController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\PushController;
use App\Http\Controllers\Api\V1\ReaderController;
use App\Http\Controllers\Api\V1\ReviewController;
use App\Http\Controllers\Api\V1\ShippingController;
use App\Http\Controllers\Api\V1\SupportController;
use App\Http\Controllers\Api\V1\WalletController;
use App\Http\Middleware\RevokeOnPasswordChange;
use App\Http\Middleware\TouchLastActive;
use Illuminate\Support\Facades\Route;

// Mobile app API (Hyper Ketab). JSON only; errors are {message} in Persian. Customers authenticate with
// Sanctum bearer tokens (Authorization: Bearer …) from /auth/verify, /auth/login or /auth/register.
Route::prefix('v1')->name('api.')->middleware('throttle:api')->group(function () {
    // public
    Route::get('shipping/rules', [ShippingController::class, 'rules'])->name('shipping.rules');
    Route::post('shipping/quote', [ShippingController::class, 'quote'])->name('shipping.quote');
    Route::get('categories', [CatalogController::class, 'categories'])->name('categories');
    Route::get('catalog', [CatalogController::class, 'index'])->name('catalog');
    Route::get('books/{id}', [CatalogController::class, 'show'])->whereNumber('id')->name('books.show');
    // with a customer token the customer's own review is included too (also while pending)
    Route::get('books/{book}/reviews', [ReviewController::class, 'index'])->whereNumber('book')->name('books.reviews');
    Route::get('app/config', [AppController::class, 'config'])->name('app.config');
    Route::get('home', [HomeController::class, 'index'])->name('home');
    // the website reports changed products (re-imported from its database; no secret needed)
    Route::post('hooks/products', [HooksController::class, 'products'])->middleware('throttle:30,1')->name('hooks.products');

    // auth (throttled)
    Route::prefix('auth')->name('auth.')->group(function () {
        Route::post('otp', [AuthController::class, 'otp'])->middleware('throttle:otp')->name('otp');
        Route::middleware('throttle:auth')->group(function () {
            Route::post('verify', [AuthController::class, 'verify'])->name('verify');
            Route::post('login', [AuthController::class, 'login'])->name('login');
            Route::post('register', [AuthController::class, 'register'])->name('register');
            Route::post('forgot', [AuthController::class, 'forgot'])->name('forgot');
        });
    });

    // RevokeOnPasswordChange: changing the website password signs the app out (401 code=session_revoked)
    // TouchLastActive: customers.last_active_at for the «inactive» campaign segment
    Route::middleware(['auth:sanctum', RevokeOnPasswordChange::class, TouchLastActive::class])->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::get('me', [MeController::class, 'show'])->name('me');
        Route::patch('me', [MeController::class, 'update'])->name('me.update');
        Route::post('me/phone/otp', [MeController::class, 'phoneOtp'])->middleware('throttle:otp')->name('me.phone.otp');
        Route::post('me/phone/verify', [MeController::class, 'phoneVerify'])->middleware('throttle:auth')->name('me.phone.verify');

        Route::get('library', [LibraryController::class, 'index'])->name('library');
        Route::post('progress/{book}', [LibraryController::class, 'progress'])->whereNumber('book')->name('progress');
        Route::get('annotations/{book}', [LibraryController::class, 'annotations'])->whereNumber('book')->name('annotations');
        Route::put('annotations/{book}', [LibraryController::class, 'syncAnnotations'])->whereNumber('book')->name('annotations.sync');

        Route::post('license/{book}', [ReaderController::class, 'licence'])->whereNumber('book')->middleware('throttle:licence')->name('license');
        Route::get('files/{book}', [ReaderController::class, 'file'])->whereNumber('book')->name('files');
        Route::get('pages/{book}/{page}', [ReaderController::class, 'page'])->whereNumber(['book', 'page'])->middleware('throttle:reader-pages')->name('pages');
        Route::get('audio/{book}', [AudioController::class, 'show'])->whereNumber('book')->middleware('throttle:licence')->name('audio');
        Route::get('devices', [ReaderController::class, 'devices'])->name('devices');
        Route::delete('devices/{id}', [ReaderController::class, 'removeDevice'])->whereNumber('id')->name('devices.destroy');

        Route::post('cart/coupon', [CartController::class, 'coupon'])->middleware('throttle:coupon')->name('cart.coupon');
        Route::post('orders', [OrderController::class, 'store'])->name('orders.store');
        Route::get('orders', [OrderController::class, 'index'])->name('orders');
        Route::get('orders/{number}', [OrderController::class, 'show'])->name('orders.show');

        Route::get('wallet', [WalletController::class, 'show'])->name('wallet');
        Route::post('wallet/topup', [WalletController::class, 'topup'])->name('wallet.topup');

        // «تیکت‌های پشتیبانی» (answered in both panels); a message may carry one image or PDF (multipart)
        Route::get('support/tickets', [SupportController::class, 'index'])->name('support.tickets.index');
        Route::post('support/tickets', [SupportController::class, 'store'])->middleware('throttle:ticket-open')->name('support.tickets');
        Route::get('support/summary', [SupportController::class, 'summary'])->name('support.summary');
        Route::get('support/tickets/{ticket}', [SupportController::class, 'show'])->whereNumber('ticket')->name('support.tickets.show');
        Route::post('support/tickets/{ticket}/messages', [SupportController::class, 'reply'])->whereNumber('ticket')->middleware('throttle:ticket-reply')->name('support.tickets.reply');
        Route::post('support/tickets/{ticket}/close', [SupportController::class, 'close'])->whereNumber('ticket')->name('support.tickets.close');

        // push notifications and the bell («پیام‌های گروهی» in /admin)
        Route::put('push/token', [PushController::class, 'store'])->middleware('throttle:30,1')->name('push.token');
        Route::delete('push/token', [PushController::class, 'destroy'])->name('push.token.destroy');
        Route::get('me/notifications', [InboxController::class, 'index'])->name('me.notifications');
        Route::post('me/notifications/{campaign}/opened', [InboxController::class, 'opened'])->whereNumber('campaign')->name('me.notifications.opened');
        Route::put('me/cart', [CartController::class, 'sync'])->middleware('throttle:60,1')->name('me.cart');

        Route::post('books/{book}/reviews', [ReviewController::class, 'store'])->whereNumber('book')->middleware('throttle:review')->name('books.reviews.store');
    });
});

// Audiobook files for the app's player. No bearer token (audio players cannot always send headers): the URL is the
// permission — signed over the path, valid 6 hours, handed out by GET /audio/{book}. Range requests → 206.
Route::prefix('v1')->middleware(['signed:relative', 'throttle:audio-file'])->group(function () {
    Route::get('audio-files/{chapter}', [AudioController::class, 'chapter'])->whereNumber('chapter')->name('audio.chapter');
    Route::get('audio-sample/{format}', [AudioController::class, 'sample'])->whereNumber('format')->name('audio.sample');
});

// Ticket attachments (images in the app's thread and the panels, PDFs opened in the browser): signed, short-lived URLs
// handed only to the ticket's owner (GET /support/tickets/{id}) and to staff (the panels' ticket page).
Route::prefix('v1')->name('api.')->middleware(['signed:relative', 'throttle:ticket-file'])->group(function () {
    Route::get('support-files/{message}', [SupportController::class, 'attachment'])->whereNumber('message')->name('support.file');
});
