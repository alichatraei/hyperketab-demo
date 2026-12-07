<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/** Device headers sent by the app: X-Device-Id, X-Device-Name (URL-encoded, so Persian names survive), X-Platform. */
trait ReadsDeviceHeaders
{
    /** @return array{0: ?string, 1: ?string, 2: ?string} id, name, platform */
    protected function deviceHeaders(Request $request): array
    {
        return [
            $this->header($request, 'X-Device-Id', 100),
            $this->header($request, 'X-Device-Name', 100),
            $this->header($request, 'X-Platform', 20),
        ];
    }

    /**
     * A request from the web app (PWA): it says so in X-Platform, a browser sends Origin with its cross-site requests,
     * or the bearer token was issued to the web app (CustomerAccounts::token). The web app never gets a book's key
     * or whole file, only stamped pages.
     */
    protected function isWeb(Request $request): bool
    {
        $token = $request->user()?->currentAccessToken();

        return strtolower((string) $request->header('X-Platform')) === 'web'
            || $request->headers->has('Origin')
            || ($token instanceof PersonalAccessToken && $token->exists && in_array('web', (array) $token->abilities, true));
    }

    protected function header(Request $request, string $name, int $max): ?string
    {
        $v = $request->header($name);

        return $v === null || trim($v) === '' ? null : mb_substr(trim(rawurldecode($v)), 0, $max);
    }
}
