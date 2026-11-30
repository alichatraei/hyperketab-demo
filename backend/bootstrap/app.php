<?php

use App\Exceptions\ApiException;
use App\Exceptions\InsufficientBalance;
use App\Http\Middleware\ApiRequest;
use App\Support\Digits;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // app API: JSON + Persian messages
        $middleware->api(prepend: [ApiRequest::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([ApiException::class, InsufficientBalance::class]);

        // /api/*: every error is {message} in Persian with a proper status code
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }
            $json = fn (string $message, int $status, array $extra = []) => response()->json(['message' => $message] + $extra, $status);

            return match (true) {
                $e instanceof ApiException => $json($e->getMessage(), $e->status, $e->extra),
                $e instanceof InsufficientBalance => $json(
                    'موجودی کیف پول کافی نیست. موجودی: '.Digits::persian(number_format($e->balance, 0, '', '٬')).' تومان، مبلغ سفارش: '.Digits::persian(number_format($e->needed, 0, '', '٬')).' تومان.',
                    422,
                    ['code' => 'insufficient_balance', 'balance' => $e->balance, 'needed' => $e->needed],
                ),
                $e instanceof ValidationException => $json(collect($e->errors())->flatten()->first() ?? 'اطلاعات ارسال‌شده معتبر نیست.', 422, ['errors' => $e->errors()]),
                $e instanceof AuthenticationException => $json('ابتدا وارد حساب کاربری خود شوید.', 401),
                $e instanceof AuthorizationException => $json('اجازه این کار را ندارید.', 403),
                $e instanceof ThrottleRequestsException => $json('تعداد درخواست‌ها زیاد است. کمی بعد دوباره تلاش کنید.', 429, [])->withHeaders($e->getHeaders()),
                $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => $json('موردی پیدا نشد.', 404),
                $e instanceof InvalidSignatureException => $json('لینک فایل منقضی شده یا نامعتبر است. دوباره تلاش کنید.', 403, ['code' => 'link_expired']),
                $e instanceof HttpExceptionInterface => $json(match ($e->getStatusCode()) {
                    403 => 'اجازه این کار را ندارید.',
                    405 => 'این درخواست پشتیبانی نمی‌شود.',
                    default => 'درخواست قابل انجام نیست.',
                }, $e->getStatusCode()),
                config('app.debug') => null, // let Laravel show the trace while developing
                default => $json('خطایی رخ داد. کمی بعد دوباره تلاش کنید.', 500),
            };
        });
    })->create();
