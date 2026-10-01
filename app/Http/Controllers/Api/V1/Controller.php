<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller as BaseController;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;

abstract class Controller extends BaseController
{
    protected function ok(mixed $data = null, string $message = ''): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $data,
            'message' => $message,
        ]);
    }

    protected function fail(string $message, int $code = 400): JsonResponse
    {
        return response()->json([
            'success' => false,
            'data' => null,
            'message' => $message,
        ], $code);
    }

    protected function envelope(JsonResponse $response, string $message = ''): JsonResponse
    {
        $payload = $response->getData(true);
        $payload = is_array($payload) ? $payload : [];

        $extra = Arr::except($payload, ['success', 'data', 'message']);

        $data = $payload['data'] ?? ($extra !== [] ? $extra : null);
        $givenMessage = $payload['message'] ?? null;

        return response()->json([
            'success' => (bool) ($payload['success'] ?? ($response->getStatusCode() < 400)),
            'data' => $data,
            'message' => is_string($givenMessage) && $givenMessage !== '' ? $givenMessage : $message,
        ], $response->getStatusCode());
    }
}
