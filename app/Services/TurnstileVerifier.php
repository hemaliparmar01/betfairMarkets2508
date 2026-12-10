<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class TurnstileVerifier
{
    public function verify(string $token, string $action, string $ip): bool
    {
        if (! config('services.turnstile.site_key') || ! config('services.turnstile.secret_key')) {
            return false;
        }
        try {
            $response = Http::asForm()->acceptJson()->connectTimeout(3)->timeout(8)
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret' => config('services.turnstile.secret_key'), 'response' => $token, 'remoteip' => $ip,
                ]);
        } catch (ConnectionException) {
            return false;
        }
        $data = $response->json();

        return $response->successful() && is_array($data) && ($data['success'] ?? false) === true
            && ($data['action'] ?? null) === $action && is_string($data['hostname'] ?? null)
            && in_array(strtolower($data['hostname']), config('services.turnstile.hostnames', []), true);
    }
}
