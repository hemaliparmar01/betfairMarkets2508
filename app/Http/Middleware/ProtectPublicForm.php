<?php

namespace App\Http\Middleware;

use App\Services\TurnstileVerifier;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ProtectPublicForm
{
    public function __construct(private TurnstileVerifier $turnstile) {}

    public function handle(Request $request, Closure $next, string $action): Response
    {
        $token = $request->input('cf-turnstile-response');
        $request->request->remove('cf-turnstile-response');
        if ($request->isJson()) {
            $request->json()->remove('cf-turnstile-response');
        }
        $honeypot = $request->input('company_website');
        if ($honeypot !== null && $honeypot !== '') {
            throw ValidationException::withMessages(['form_protection' => __('Unable to submit this form. Please try again.')]);
        }
        if (config('services.turnstile.enabled')) {
            if (! is_string($token) || $token === '' || strlen($token) > 2048
                || Cache::has('turnstile:used:'.hash('sha256', $token))
                || ! $this->turnstile->verify($token, $action, (string) $request->ip())
                || ! Cache::add('turnstile:used:'.hash('sha256', $token), true, 300)) {
                throw ValidationException::withMessages(['form_protection' => __('Please complete the security check and try again.')]);
            }
        }

        return $next($request);
    }
}
