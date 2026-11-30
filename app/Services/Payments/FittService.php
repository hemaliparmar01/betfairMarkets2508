<?php

namespace App\Services\Payments;

use App\Models\CustomerSubscriptions;
use App\Models\SubscriptionPayment;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FittService
{
    private string $baseUrl;

    private string $merchantId;

    private string $paymentKey;

    private string $currency;

    private string $profile = 'legacy';

    public function __construct()
    {
        $this->baseUrl = (string) config('services.flitt.base_url');
        $this->merchantId = (string) config('services.flitt.merchant_id');
        $this->paymentKey = (string) config('services.flitt.key');
        $this->currency = (string) config('services.flitt.currency');

    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function forCurrency(string $currency): self
    {
        $currency = strtoupper(trim($currency));
        if (! in_array($currency, ['GEL', 'EUR'], true)) {
            throw new RuntimeException('Unsupported Flitt currency. Only GEL and EUR are supported.');
        }
        $merchant = config('services.flitt.merchants.'.$currency, []);
        if (filled($merchant['merchant_id'] ?? null) || filled($merchant['key'] ?? null)) {
            return $this->configured($currency, $currency, $merchant);
        }
        if ($currency === strtoupper((string) config('services.flitt.currency'))) {
            return $this->configured($currency, 'legacy', [
                'merchant_id' => config('services.flitt.merchant_id'), 'key' => config('services.flitt.key'),
            ]);
        }

        throw new RuntimeException('Flitt '.$currency.' merchant credentials are missing.');
    }

    public function forSubscription(CustomerSubscriptions $subscription): self
    {
        if ($subscription->gateway !== 'tbc_flitt') {
            throw new RuntimeException('This subscription does not use Flitt.');
        }
        $binding = SubscriptionPayment::query()->where('event_id', 'flitt:merchant:'.$subscription->checkout_key)->first();
        if ($binding !== null) {
            $profile = (string) data_get($binding->payload, 'profile', '');
            $merchant = $profile === 'legacy'
                ? ['merchant_id' => config('services.flitt.merchant_id'), 'key' => config('services.flitt.key')]
                : config('services.flitt.merchants.'.$profile, []);
            if ($binding->customer_subscription_id !== $subscription->id
                || data_get($binding->payload, 'currency') !== $subscription->currency
                || (string) ($merchant['merchant_id'] ?? '') !== (string) data_get($binding->payload, 'merchant_id')) {
                throw new RuntimeException('The original Flitt merchant configuration has changed. Restore its credentials before retrying.');
            }

            return $this->configured($subscription->currency, $profile, $merchant);
        }
        if ($subscription->provider_request_started_at === null && $subscription->gateway_subscription_id === null && $subscription->checkout_url === null) {
            return $this->forCurrency($subscription->currency);
        }

        // Legacy records predate merchant binding; keep their original global credentials.
        return $this->configured($subscription->currency, 'legacy', [
            'merchant_id' => config('services.flitt.merchant_id'), 'key' => config('services.flitt.key'),
        ]);
    }

    public function bindSubscription(CustomerSubscriptions $subscription): void
    {
        if ($subscription->gateway !== 'tbc_flitt' || $subscription->currency !== $this->currency || blank($subscription->checkout_key)) {
            throw new RuntimeException('Flitt merchant binding does not match this subscription.');
        }
        $binding = SubscriptionPayment::query()->firstOrCreate(['event_id' => 'flitt:merchant:'.$subscription->checkout_key], [
            'customer_subscription_id' => $subscription->id, 'gateway' => 'tbc_flitt',
            'kind' => 'merchant_binding', 'status' => 'bound', 'currency' => $this->currency,
            'payload' => ['merchant_id' => $this->merchantId, 'currency' => $this->currency, 'profile' => $this->profile],
        ]);
        if ($subscription->gateway !== 'tbc_flitt' || $subscription->currency !== $this->currency
            || $binding->customer_subscription_id !== $subscription->id || $binding->payload !== [
                'merchant_id' => $this->merchantId, 'currency' => $this->currency, 'profile' => $this->profile,
            ]) {
            throw new RuntimeException('Flitt merchant binding does not match this subscription.');
        }
    }

    public function matchesMerchant(array $payload): bool
    {
        return (string) ($payload['merchant_id'] ?? '') === $this->merchantId;
    }

    public function decodeResponse(array $payload): array
    {
        if (($payload['version'] ?? null) !== '2.0') {
            return $payload;
        }
        $decoded = is_string($payload['data'] ?? null) ? base64_decode($payload['data'], true) : false;
        $order = $decoded === false ? null : json_decode($decoded, true)['order'] ?? null;
        if (! is_array($order)) {
            throw new RuntimeException('Invalid Flitt API 2.0 response.');
        }

        return $order;
    }

    private function configured(string $currency, string $profile, array $merchant): self
    {
        if (! in_array($currency, ['GEL', 'EUR'], true)) {
            throw new RuntimeException('Unsupported Flitt currency. Only GEL and EUR are supported.');
        }
        if (blank($merchant['merchant_id'] ?? null) || blank($merchant['key'] ?? null)) {
            throw new RuntimeException('Flitt '.$currency.' merchant credentials are missing.');
        }
        $provider = clone $this;
        $provider->currency = $currency;
        $provider->profile = $profile;
        $provider->merchantId = (string) $merchant['merchant_id'];
        $provider->paymentKey = (string) $merchant['key'];

        return $provider;
    }

    public function createCheckout(array $parameters): array
    {
        return $this->request('/api/checkout/url', $parameters);
    }

    public function stopSubscription(string $orderId): void
    {
        $response = $this->request('/api/subscription', ['order_id' => $orderId, 'action' => 'stop']);
        if (($response['status'] ?? '') !== 'disabled') {
            throw new RuntimeException('Flitt has not confirmed cancellation.');
        }
    }

    public function chargeRecurring(array $parameters): array
    {
        return $this->request('/api/recurring', $parameters);
    }

    public function getOrderStatus(string $orderId): array
    {
        return $this->request('/api/status/order_id', [
            'version' => '1.0.1',
            'order_id' => $orderId,
        ]);
    }

    public function toMinorUnits(mixed $amount): int
    {
        if (! is_numeric($amount)) {
            throw new RuntimeException('Invalid fitt amount.');
        }

        $minor = (int) round(((float) $amount) * 100);

        if ($minor <= 0) {
            throw new RuntimeException('fitt amount must be greater than zero.');
        }

        return $minor;
    }

    public function fromMinorUnits(mixed $amount): string
    {
        if (! is_numeric($amount)) {
            throw new RuntimeException('Invalid fitt minor-unit amount.');
        }

        return number_format(((int) $amount) / 100, 2, '.', '');
    }

    public function generateSignature(array $parameters): string
    {
        if ($this->paymentKey === '') {
            throw new RuntimeException('Flitt payment key is missing.');
        }
        if (($parameters['version'] ?? null) === '2.0') {
            if (! is_string($parameters['data'] ?? null)) {
                throw new RuntimeException('Invalid Flitt API 2.0 data.');
            }

            return sha1($this->paymentKey.'|'.$parameters['data']);
        }

        unset(
            $parameters['signature'],
            $parameters['response_signature_string']
        );

        $parameters = array_filter(
            $parameters,
            static fn (mixed $value): bool => $value !== null && $value !== ''
        );

        ksort($parameters, SORT_STRING);

        $values = [$this->paymentKey];

        foreach ($parameters as $value) {
            if (is_bool($value)) {
                $values[] = $value ? '1' : '0';

                continue;
            }

            $values[] = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : (string) $value;
        }

        return sha1(implode('|', $values));
    }

    public function verifySignature(array $payload): bool
    {
        $received = (string) ($payload['signature'] ?? '');

        if ($received === '') {
            return false;
        }

        return hash_equals(
            $this->generateSignature($payload),
            $received
        );
    }

    public function additionalInfo(array $payload): array
    {
        $value = $payload['additional_info'] ?? [];

        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function issuerCountry(array $payload): ?string
    {
        $country = strtoupper(trim((string) data_get(
            $this->additionalInfo($payload),
            'bank_country',
            ''
        )));

        return $country !== '' ? $country : null;
    }

    public function isGeorgianIssuer(?string $country): bool
    {
        return in_array(
            strtoupper(trim((string) $country)),
            ['GE', 'GEO', 'GEORGIA'],
            true
        );
    }

    public function isCardPayment(array $payload): bool
    {
        $method = strtolower(trim((string) (
            $payload['payment_system']
            ?? data_get($this->additionalInfo($payload), 'payment_method', '')
        )));

        return $method === 'card';
    }

    private function request(string $endpoint, array $parameters): array
    {
        if ($this->merchantId === '' || $this->paymentKey === '') {
            throw new RuntimeException('Flitt merchant credentials are missing.');
        }
        if (isset($parameters['currency']) && $parameters['currency'] !== $this->currency) {
            throw new RuntimeException('Flitt request currency does not match the selected merchant.');
        }
        $diagnostics = ['currency' => $this->currency] + array_intersect_key($parameters, array_flip(['order_id', 'currency']));
        Log::info('Flitt request', $diagnostics + ['merchant_id' => $this->merchantId, 'endpoint' => $endpoint]);
        foreach ($parameters as $key => $value) {
            if (is_array($value) && $key !== 'recurring_data') {
                $parameters[$key] = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
        }
        $parameters['merchant_id'] = $this->merchantId;
        $subscriptionRequest = $endpoint === '/api/subscription' ? $parameters : null;
        if (isset($parameters['recurring_data']) || $endpoint === '/api/subscription') {
            $parameters = [
                'version' => '2.0',
                'data' => base64_encode(json_encode(['order' => $parameters], JSON_THROW_ON_ERROR)),
            ];
        }
        $parameters['signature'] = $this->generateSignature($parameters);

        $response = Http::acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(30)
            ->post($this->baseUrl.$endpoint, [
                'request' => $parameters,
            ]);

        $this->assertHttpSuccess($response);

        $data = $response->json('response');

        if (! is_array($data)) {
            throw new RuntimeException('Invalid response received from fitt.');
        }

        if (($data['response_status'] ?? null) === 'failure') {
            Log::warning('Flitt request rejected', ['merchant_id' => $this->merchantId] + $diagnostics
                + array_intersect_key($data, array_flip(['payment_id', 'order_status', 'response_status', 'response_code', 'error_code'])));
            throw new RuntimeException(
                (string) ($data['error_message']
                    ?? $data['response_description']
                    ?? 'fitt request failed.')
            );
        }

        // The subscription endpoint can return the action signature shown in Flitt's cancellation reference.
        $subscriptionSignatureMatches = $subscriptionRequest !== null
            && ($subscriptionRequest['action'] ?? null) === 'stop'
            && ($data['response_status'] ?? null) === 'success'
            && ($data['status'] ?? null) === 'disabled'
            && (string) ($data['merchant_id'] ?? '') === $this->merchantId
            && ($data['order_id'] ?? null) === $subscriptionRequest['order_id']
            && is_string($data['signature'] ?? null)
            && (hash_equals($parameters['signature'], $data['signature'])
                || hash_equals($this->generateSignature($subscriptionRequest), $data['signature']));

        if (! $this->verifySignature($data) && ! $subscriptionSignatureMatches) {
            throw new RuntimeException('Invalid fitt response signature.');
        }

        if (($data['version'] ?? null) === '2.0') {
            $data = $this->decodeResponse($data);
            if (($data['response_status'] ?? null) === 'failure') {
                Log::warning('Flitt request rejected', ['merchant_id' => $this->merchantId] + $diagnostics
                    + array_intersect_key($data, array_flip(['payment_id', 'order_status', 'response_status', 'response_code', 'error_code'])));
                throw new RuntimeException((string) ($data['error_message'] ?? 'fitt request failed.'));
            }
        }

        if ((isset($data['merchant_id']) && ! $this->matchesMerchant($data))
            || (isset($data['currency']) && $data['currency'] !== $this->currency)
            || (isset($data['order_id'], $diagnostics['order_id']) && $data['order_id'] !== $diagnostics['order_id'])) {
            throw new RuntimeException('Flitt response does not match the requested merchant, currency or order.');
        }
        Log::info('Flitt response', ['merchant_id' => $this->merchantId, 'http_status' => $response->status()] + $diagnostics
            + array_intersect_key($data, array_flip(['payment_id', 'order_status', 'response_status', 'response_code', 'error_code'])));

        return $data;
    }

    private function assertHttpSuccess(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        throw new RuntimeException(sprintf(
            'Flitt HTTP request failed with status %d',
            $response->status()
        ));
    }
}
