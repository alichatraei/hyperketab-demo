<?php

namespace App\Http\Controllers;

use App\Services\PaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class PaymentCallbackController extends Controller
{
    /**
     * GET /payments/zibal/callback?trackId=&success=&status=&orderId=
     * Verifies (once), fulfils, then sends the browser back to the app:
     * APP_RETURN_URL?ok=1|0&kind=order|topup&order=&amount=&ref=  (WEB_RETURN_URL for payments started on the web app)
     */
    public function zibal(Request $request, PaymentService $payments): RedirectResponse
    {
        $trackId = (string) $request->query('trackId', '');
        $result = ['ok' => false, 'kind' => null, 'order' => null, 'amount' => 0, 'ref' => null, 'return_to' => null];
        if ($trackId !== '' && strlen($trackId) <= 40) {
            try {
                $result = $payments->handleCallback($trackId, (string) $request->query('success') === '1');
            } catch (Throwable $e) {
                Log::error('Zibal callback failed', ['trackId' => $trackId, 'error' => $e->getMessage()]);
            }
        }
        $query = http_build_query(array_filter([
            'ok' => $result['ok'] ? 1 : 0,
            'kind' => $result['kind'],
            'order' => $result['order'],
            'amount' => $result['amount'] ?: null,
            'ref' => $result['ref'],
        ], fn ($v) => $v !== null));
        // only our two configured addresses — never a URL from the request (no open redirect)
        $web = (string) config('hyperketab.web_return_url');
        $base = $result['return_to'] === 'web' && $web !== '' ? $web : (string) config('hyperketab.app_return_url');

        return redirect()->away($base.(str_contains($base, '?') ? '&' : '?').$query);
    }
}
