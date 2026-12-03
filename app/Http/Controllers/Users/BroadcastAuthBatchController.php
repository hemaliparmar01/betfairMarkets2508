<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class BroadcastAuthBatchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'socket_id' => ['required', 'string', 'max:100', 'regex:/^[0-9]+\.[0-9]+$/'],
            'channels' => ['required', 'array', 'min:1', 'max:50'],
            'channels.*' => ['required', 'string', 'distinct', 'max:200', 'regex:/^private-(?:customers\.[0-9]+\.alerts|sports\.[a-z]+\.market-activity|sports\.horseracing\.odds\.[0-9_]{1,40})$/'],
        ]);
        $authorizations = [];
        $errors = [];
        foreach ($data['channels'] as $channel) {
            $authorization = Request::createFrom($request);
            $authorization->setJson(new InputBag(['socket_id' => $data['socket_id'], 'channel_name' => $channel]));
            $authorization->replace(['socket_id' => $data['socket_id'], 'channel_name' => $channel]);
            try {
                $authorizations[$channel] = Broadcast::auth($authorization);
            } catch (AccessDeniedHttpException) {
                $errors[$channel] = ['status' => 403];
            }
        }

        return response()->json(['authorizations' => $authorizations, 'errors' => $errors])
            ->header('Cache-Control', 'private, no-store');
    }
}
