<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class HealthController extends Controller
{
    /** Minimal liveness probe. Deliberately reveals nothing else. */
    public function __invoke(): JsonResponse
    {
        return response()->json(['status' => 'ok']);
    }
}
