<?php

use App\Http\Controllers\PaymentCallbackController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Zibal sends the customer's browser here after paying; we verify and bounce back into the app.
Route::get('/payments/zibal/callback', [PaymentCallbackController::class, 'zibal'])->name('payments.zibal.callback');

// Uploaded public files (book covers) when the host cannot symlink public/storage — see `hk:host-setup`.
// With the symlink in place the web server serves them directly and this route is never reached.
Route::get('storage/{path}', function (string $path) {
    $disk = \Illuminate\Support\Facades\Storage::disk('public');
    try {
        abort_unless($disk->exists($path), 404);
    } catch (\League\Flysystem\PathTraversalDetected) {
        abort(404);
    }

    return $disk->response($path, null, ['Cache-Control' => 'public, max-age=604800']);
})->where('path', '.*')->name('public.storage');
