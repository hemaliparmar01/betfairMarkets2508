<?php

namespace App\Console\Commands;

use App\Http\Middleware\ProtectPublicForm;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class CheckPublicFormProtection extends Command
{
    protected $signature = 'security:forms-check';

    protected $description = 'Check CAPTCHA configuration and public form coverage without sending email or provider requests';

    public function handle(): int
    {
        $required = [
            'register.store' => ['registration-forms', 'register'],
            'contact-us.store' => ['contact-forms', 'contact'],
            'feature-request.store' => ['contact-forms', 'contact'],
            'login.store' => ['account-access', 'login'],
            'admin.login' => ['5,1', 'admin_login'],
            'customers.password.email' => ['account-messages', 'password_reset'],
            'login.mobile.send-code' => ['account-messages', 'login_otp'],
            'login.mobile.resend-code' => ['account-messages', 'resend'],
            'customers.verification.resend' => ['account-messages', 'resend'],
        ];
        $routes = app('router')->getRoutes();
        $routes->refreshNameLookups();
        $coverage = [];
        foreach ($required as $name => [$limiter, $action]) {
            $middleware = $routes->getByName($name)?->gatherMiddleware() ?? [];
            $coverage[$name] = in_array('throttle:'.$limiter, $middleware, true)
                && in_array(ProtectPublicForm::class.':'.$action, $middleware, true);
        }
        $store = (string) config('cache.default');
        $driver = config('cache.stores.'.$store.'.driver');
        $persistent = ! in_array($driver, [null, 'array', 'null'], true);
        $cacheReady = false;
        $key = 'security:form-probe:'.bin2hex(random_bytes(12));
        try {
            $cacheReady = Cache::add($key, 'probe', 30) && ! Cache::add($key, 'duplicate', 30) && Cache::get($key) === 'probe';
            Cache::forget($key);
        } catch (Throwable) {
            $cacheReady = false;
        }
        $site = (string) config('services.turnstile.site_key');
        $secret = (string) config('services.turnstile.secret_key');
        $checks = [
            'captcha_enabled' => (bool) config('services.turnstile.enabled'),
            'site_key_configured' => $site !== '',
            'secret_key_configured' => $secret !== '',
            'production_keys' => ! preg_match('/^[123]x0+/', $site) && ! preg_match('/^[123]x0+/', $secret),
            'hostnames_configured' => config('services.turnstile.hostnames', []) !== [],
            'persistent_cache' => $persistent,
            'cache_add_verified' => $cacheReady,
            'protected_routes' => $coverage,
        ];
        $this->line(json_encode($checks, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $healthy = ! in_array(false, array_diff_key($checks, ['protected_routes' => true]), true) && ! in_array(false, $coverage, true);

        return $healthy ? self::SUCCESS : self::FAILURE;
    }
}
