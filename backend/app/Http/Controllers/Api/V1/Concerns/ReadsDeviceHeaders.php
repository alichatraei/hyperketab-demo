<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use Illuminate\Http\Request;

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

    protected function header(Request $request, string $name, int $max): ?string
    {
        $v = $request->header($name);

        return $v === null || trim($v) === '' ? null : mb_substr(trim(rawurldecode($v)), 0, $max);
    }
}
