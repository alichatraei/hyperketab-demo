<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

/**
 * Calls from the website (mu-plugin hyperketab-app.php, see DEPLOY.md): products whose content, price, stock,
 * status or BookFix editions just changed. Each is re-read from the website database by hk:import-woo, so a
 * call can only make the app match the shop; it needs no secret. The 10-minute import cron catches anything missed.
 */
class HooksController extends Controller
{
    /** POST /hooks/products {ids: [WooCommerce product id, …]} */
    public function products(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer', 'min:1'],
        ]);
        Artisan::call('hk:import-woo', ['--product' => array_values(array_unique(array_map('intval', $data['ids'])))]);

        return response()->json(['ok' => true, 'result' => trim(Artisan::output())]);
    }
}
