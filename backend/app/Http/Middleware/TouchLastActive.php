<?php

namespace App\Http\Middleware;

use App\Models\Customer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** customers.last_active_at = the customer's last API call (at most one write an hour), for «مدتی به اپ سر نزده‌اند». */
class TouchLastActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $customer = $request->user();
        if ($customer instanceof Customer && (! $customer->last_active_at || $customer->last_active_at->lt(now()->subHour()))) {
            Customer::query()->whereKey($customer->id)->toBase()->update(['last_active_at' => now()]);
        }

        return $response;
    }
}
