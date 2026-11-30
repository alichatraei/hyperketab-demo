<?php

use App\Http\Controllers\PaymentCallbackController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Zibal sends the customer's browser here after paying; we verify and bounce back into the app.
Route::get('/payments/zibal/callback', [PaymentCallbackController::class, 'zibal'])->name('payments.zibal.callback');
