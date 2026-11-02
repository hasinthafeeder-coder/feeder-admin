<?php

namespace App\Services\LoadTest;

use Feeder\Core\Services\UuidService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Blocks outbound HTTP for the duration of a load-test process.
 *
 * Bank-transfer slips are accepted only as an in-process fake response.
 * Courier booking must use the local adapter; any other request fails.
 */
final class LoadTestNetworkGuard
{
    public function install(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($request->method() === 'POST' && is_string($path) && str_ends_with($path, '/api/files/upload')) {
                return Http::response([
                    'file' => [
                        'uuid' => UuidService::generate(),
                    ],
                ], 200);
            }

            throw new RuntimeException('Refusing unexpected HTTP '.$request->method().' '.$request->url());
        });
    }
}
