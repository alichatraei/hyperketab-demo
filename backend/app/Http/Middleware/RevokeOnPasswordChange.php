<?php

namespace App\Http\Middleware;

use App\Models\Customer;
use App\Services\WordPress\UserDirectory;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * App sessions end when the website password changes (e.g. after "lost password" because someone else knew it).
 * At most every hyperketab.auth.password_check_every seconds per customer, the fingerprint remembered at sign-in
 * (customers.wp_pass_fingerprint) is compared with the current WordPress password: different → every app token of
 * the customer is deleted and the request gets 401 `session_revoked`. Accounts without a password of their own
 * (phone-only signups, empty passwords) are never signed out by this; an unreachable website never signs anyone out.
 */
class RevokeOnPasswordChange
{
    public function __construct(private readonly UserDirectory $users) {}

    public function handle(Request $request, Closure $next): Response
    {
        $customer = $request->user();
        if (! $customer instanceof Customer) {
            return $next($request);
        }
        $key = 'hk:password-check:'.$customer->id;
        if (! Cache::add($key, 1, (int) config('hyperketab.auth.password_check_every', 600))) {
            return $next($request);
        }

        try {
            $current = $this->users->passwordFingerprint((int) $customer->wp_user_id);
        } catch (Throwable $e) {
            Log::warning('Password check against the website failed', ['customer' => $customer->id, 'error' => $e->getMessage()]);
            Cache::forget($key);

            return $next($request);
        }
        if ($current === null) {
            return $next($request);
        }
        if ($customer->wp_pass_fingerprint === null) {
            // signed in before fingerprints were kept: start from the current password
            $customer->forceFill(['wp_pass_fingerprint' => $current])->save();

            return $next($request);
        }
        if (! hash_equals($customer->wp_pass_fingerprint, $current)) {
            $customer->tokens()->delete();
            Cache::forget($key);

            return response()->json([
                'message' => 'رمز حساب شما تغییر کرده است؛ دوباره وارد شوید.',
                'code' => 'session_revoked',
            ], 401);
        }

        return $next($request);
    }
}
