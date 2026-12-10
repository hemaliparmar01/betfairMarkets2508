<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class SessionStatusController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['authenticated' => true])->header('Cache-Control', 'private, no-store');
    }
}
