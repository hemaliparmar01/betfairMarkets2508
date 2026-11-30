<?php

namespace Tests\Feature\Subscriptions;

use App\Models\CustomerSubscriptions;
use App\Models\SubscriptionPayment;
use App\Repositories\CustomerRepository;
use App\Services\CustomerAuthService;
use App\Services\Payments\FittService;
use App\Services\SubscriptionService;
use Database\Factories\CustomerFactory;
use Database\Factories\CustomerSubscriptionsFactory;
use Database\Factories\SubscriptionsFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class FlittMerchantsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'services.flitt.base_url' => 'https://flitt.example',
            'services.flitt.merchant_id' => 'legacy-id', 'services.flitt.key' => 'legacy-key', 'services.flitt.currency' => 'EUR',
            'services.flitt.merchants.GEL' => ['merchant_id' => 'gel-id', 'key' => 'gel-only-secret'],
            'services.flitt.merchants.EUR' => ['merchant_id' => '4056527', 'key' => 'eur-only-secret'],
            'services.flitt.recurring_enabled' => true,
        ]);
    }

    public function test_signature_matches_the_documented_algorithm_for_reference_parameters(): void
    {
        config(['services.flitt.merchants.GEL' => ['merchant_id' => '1549901', 'key' => 'test']]);
        $provider = app(FittService::class)->forCurrency('GEL');
        $this->assertSame('cd0edb710cbbdb6c2a4d965cdb91fdfabc343215', $provider->generateSignature([
            'server_callback_url' => 'http://myshop/callback/', 'order_id' => 'TestOrder2',
            'currency' => 'GEL', 'merchant_id' => 1549901, 'order_desc' => 'Test payment', 'amount' => 1000,
        ]));
    }

    #[TestWith(['GEL', 'gel-id', 'gel-only-secret'])]
    #[TestWith(['EUR', '4056527', 'eur-only-secret'])]
    public function test_currency_selects_independent_credentials_and_signatures(string $currency, string $merchantId, string $secret): void
    {
        $provider = app(FittService::class)->forCurrency($currency);
        $request = ['order_id' => 'test', 'currency' => $currency, 'merchant_id' => $merchantId, 'amount' => 100];
        $this->assertSame($currency, $provider->currency());
        $this->assertSame(sha1($secret.'|100|'.$currency.'|'.$merchantId.'|test'), $provider->generateSignature($request));
        $this->assertTrue($provider->matchesMerchant($request));
        $other = app(FittService::class)->forCurrency($currency === 'EUR' ? 'GEL' : 'EUR');
        $this->assertFalse($other->verifySignature($request + ['signature' => $provider->generateSignature($request)]));
    }

    #[TestWith(['GE', 'GEL', 'gel-id', 'gel-only-secret', 2000])]
    #[TestWith(['DE', 'EUR', '4056527', 'eur-only-secret', 1000])]
    public function test_checkout_binds_currency_merchant_and_preserves_hosted_wallet_and_autopay_flow(string $country, string $currency, string $merchantId, string $secret, int $amount): void
    {
        Http::preventStrayRequests();
        $auth = \Mockery::mock(CustomerAuthService::class, [app(CustomerRepository::class)])->makePartial();
        $auth->shouldReceive('handle')->andReturnUsing(fn ($request, $next) => $next($request));
        $this->app->instance(CustomerAuthService::class, $auth);
        $customer = CustomerFactory::new()->create(['country_code' => $country]);
        $plan = SubscriptionsFactory::new()->create();
        $body = base64_encode(json_encode(['order' => ['checkout_url' => 'https://pay.flitt.com/approve', 'response_status' => 'success']]));
        Http::fake(['flitt.example/*' => Http::response(['response' => ['version' => '2.0', 'data' => $body, 'signature' => sha1($secret.'|'.$body)]])]);

        $this->actingAs($customer, 'customers')->post('/subscriptions/'.$plan->id.'/checkout',
            ['gateway' => 'tbc_flitt', 'checkout_key' => (string) Str::uuid(), 'auto_renew' => 1])->assertRedirect('https://pay.flitt.com/approve');

        $record = CustomerSubscriptions::query()->sole();
        $this->assertSame($merchantId, SubscriptionPayment::query()->where('kind', 'merchant_binding')->sole()->payload['merchant_id']);
        Http::assertSent(function ($request) use ($currency, $merchantId, $secret, $amount): bool {
            $envelope = $request['request'];
            $this->assertSame(sha1($secret.'|'.$envelope['data']), $envelope['signature']);
            $order = json_decode(base64_decode($envelope['data']), true)['order'];
            $this->assertSame($currency, $order['currency']);
            $this->assertSame($merchantId, $order['merchant_id']);
            $this->assertSame($amount, $order['amount']);
            $this->assertSame('Y', $order['subscription']);
            $this->assertSame($order['amount'], $order['recurring_data']['amount']);
            $this->assertSame($order['server_callback_url'], $order['subscription_callback_url']);
            $this->assertArrayNotHasKey('payment_system', $order);
            $this->assertArrayNotHasKey('payment_systems', $order);

            return true;
        });
        $this->assertNull($record->last_payment_at);
        $this->assertNull($customer->fresh()->subscription_ends_at);
        $this->assertStringNotContainsString($secret, $record->toJson().SubscriptionPayment::query()->get()->toJson());
    }

    #[TestWith(['GEL', false])]
    #[TestWith(['EUR', false])]
    #[TestWith(['GEL', true])]
    #[TestWith(['EUR', true])]
    public function test_callbacks_and_google_pay_receipts_use_the_bound_merchant_and_are_idempotent(string $currency, bool $versionTwo): void
    {
        $record = $this->bound($currency);
        $provider = app(FittService::class)->forSubscription($record);
        $payload = $this->receipt($record);
        $payload['payment_system'] = 'googlepay';
        $payload['additional_info'] = json_encode(['payment_method' => 'googlepay']);
        if ($versionTwo) {
            $payload = ['version' => '2.0', 'data' => base64_encode(json_encode(['order' => $payload]))];
        }
        $payload['signature'] = $provider->generateSignature($payload);

        $this->postJson('/subscriptions/payments/webhooks/tbc_flitt', ['response' => $payload])->assertOk();
        $this->postJson('/subscriptions/payments/webhooks/tbc_flitt', ['response' => $payload])->assertOk();

        $this->assertSame(1, SubscriptionPayment::query()->where('kind', 'payment')->count());
        $this->assertSame('active', $record->fresh()->status);
        $this->assertTrue($record->customer->fresh()->hasActiveSubscription());
    }

    #[TestWith(['signature', 401])]
    #[TestWith(['merchant_id', 401])]
    #[TestWith(['currency', 422])]
    #[TestWith(['amount', 422])]
    public function test_invalid_callbacks_cannot_activate_a_subscription(string $field, int $status): void
    {
        $record = $this->bound('EUR');
        $payload = $this->receipt($record);
        $payload[$field] = match ($field) {
            'merchant_id' => 'gel-id', 'currency' => 'GEL', 'amount' => 1, default => '',
        };
        $payload['signature'] = app(FittService::class)->forSubscription($record)->generateSignature($payload);
        if ($field === 'signature') {
            $payload['signature'] = app(FittService::class)->forCurrency('GEL')->generateSignature($payload);
        }
        $this->postJson('/subscriptions/payments/webhooks/tbc_flitt', $payload)->assertStatus($status);
        $this->assertSame(0, SubscriptionPayment::query()->where('kind', 'payment')->count());
        $this->assertNull($record->fresh()->last_payment_at);
    }

    public function test_declines_allow_a_new_checkout_and_renewals_keep_original_merchant_after_country_changes(): void
    {
        $record = $this->bound('EUR');
        $provider = app(FittService::class)->forSubscription($record);
        $declined = $this->receipt($record);
        $declined['order_status'] = 'declined';
        $declined['signature'] = $provider->generateSignature($declined);
        $this->postJson('/subscriptions/payments/webhooks/tbc_flitt', $declined)->assertOk();
        $this->assertSame('failed', $record->fresh()->status);
        $this->assertFalse($record->fresh()->auto_renew);

        $record = $this->bound('EUR');
        $record->customer->update(['country_code' => 'GE']);
        $initial = $this->receipt($record);
        $initial['order_time'] = now('Asia/Tbilisi')->subDays(30)->format('d.m.Y H:i:s');
        $initial['signature'] = $provider->generateSignature($initial);
        $this->postJson('/subscriptions/payments/webhooks/tbc_flitt', $initial)->assertOk();
        $renewal = $this->receipt($record);
        $renewal['parent_order_id'] = $record->checkout_key;
        $renewal['order_id'] = 'renewal-generated-by-provider';
        $renewal['payment_id'] = 'new-renewal-id';
        $renewal['signature'] = $provider->generateSignature($renewal);
        $this->postJson('/subscriptions/payments/webhooks/tbc_flitt', $renewal)->assertOk();
        $this->postJson('/subscriptions/payments/webhooks/tbc_flitt', $renewal)->assertOk();
        $this->assertSame(2, SubscriptionPayment::query()->where('customer_subscription_id', $record->id)->where('kind', 'payment')->count());
        $this->assertTrue($record->customer->fresh()->hasActiveSubscription());
    }

    #[TestWith(['status', 'EUR'])]
    #[TestWith(['cancel', 'EUR'])]
    #[TestWith(['recurring', 'EUR'])]
    #[TestWith(['status', 'GEL'])]
    #[TestWith(['cancel', 'GEL'])]
    #[TestWith(['recurring', 'GEL'])]
    public function test_operations_use_the_original_merchant(string $operation, string $currency): void
    {
        Http::preventStrayRequests();
        $record = $this->bound($currency);
        $record->customer->update(['country_code' => 'GE']);
        $provider = app(FittService::class)->forSubscription($record);
        Http::fake(['flitt.example/*' => function ($request) use ($provider, $currency) {
            $envelope = $request['request'];
            $order = isset($envelope['data']) ? json_decode(base64_decode($envelope['data']), true)['order'] : $envelope;
            $this->assertSame($currency === 'EUR' ? '4056527' : 'gel-id', $order['merchant_id']);
            $this->assertTrue($provider->verifySignature($envelope));
            $response = ['merchant_id' => $currency === 'EUR' ? '4056527' : 'gel-id', 'order_id' => $order['order_id'], 'response_status' => 'success', 'status' => 'disabled'];
            $response['signature'] = $provider->generateSignature($response);

            return Http::response(['response' => $response]);
        }]);
        match ($operation) {
            'status' => $provider->getOrderStatus($record->checkout_key),
            'cancel' => app(SubscriptionService::class)->cancel($record->customer, $record),
            'recurring' => $provider->chargeRecurring(['order_id' => 'renewal', 'currency' => $currency, 'amount' => 1000, 'rectoken' => 'fake-sensitive-token']),
        };
        Http::assertSentCount(1);
    }

    public function test_binding_cannot_silently_migrate_to_a_replacement_merchant(): void
    {
        Http::preventStrayRequests();
        $record = $this->bound('EUR');
        config(['services.flitt.merchants.EUR.merchant_id' => 'replacement']);
        try {
            app(FittService::class)->forSubscription($record)->getOrderStatus($record->checkout_key);
            $this->fail('The replacement merchant must not receive an old order.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('original Flitt merchant', $exception->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_legacy_records_keep_original_credentials_even_when_new_profiles_are_configured(): void
    {
        $record = CustomerSubscriptionsFactory::new()->create(['gateway' => 'tbc_flitt', 'currency' => 'GEL',
            'checkout_key' => (string) Str::uuid(), 'gateway_subscription_id' => 'old-order']);
        $provider = app(FittService::class)->forSubscription($record);
        $this->assertTrue($provider->matchesMerchant(['merchant_id' => 'legacy-id']));
        $this->assertSame(sha1('legacy-key|GEL'), $provider->generateSignature(['currency' => 'GEL']));
        $this->assertSame(0, SubscriptionPayment::query()->count());
    }

    #[TestWith(['EUR', 'DE'])]
    #[TestWith(['GEL', 'GE'])]
    public function test_incomplete_currency_profile_never_falls_back_to_another_merchants_key(string $currency, string $country): void
    {
        Http::preventStrayRequests();
        config(['services.flitt.merchants.'.$currency.'.key' => null]);
        $this->assertArrayNotHasKey('tbc_flitt', app(SubscriptionService::class)->gateways($country));
        Http::assertNothingSent();
    }

    #[TestWith(['merchant_id', 'wrong-merchant'])]
    #[TestWith(['currency', 'GEL'])]
    #[TestWith(['order_id', 'another-order'])]
    public function test_even_signed_responses_must_match_the_selected_merchant_currency_and_order(string $field, string $value): void
    {
        Http::preventStrayRequests();
        $provider = app(FittService::class)->forCurrency('EUR');
        $response = array_replace(['merchant_id' => '4056527', 'currency' => 'EUR', 'order_id' => 'requested-order',
            'response_status' => 'success', 'checkout_url' => 'https://pay.flitt.com/approve'], [$field => $value]);
        $response['signature'] = $provider->generateSignature($response);
        Http::fake(['flitt.example/*' => Http::response(['response' => $response])]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Flitt response does not match');
        $provider->createCheckout(['order_id' => 'requested-order', 'currency' => 'EUR', 'amount' => 1000]);
    }

    public function test_mixed_request_currency_is_rejected_before_contacting_the_provider(): void
    {
        Http::preventStrayRequests();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('currency does not match');
        try {
            app(FittService::class)->forCurrency('EUR')->createCheckout(['currency' => 'GEL', 'amount' => 1000]);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_unsupported_currency_is_rejected_before_any_http_request(): void
    {
        Http::preventStrayRequests();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported Flitt currency');
        try {
            app(FittService::class)->forCurrency('USD')->createCheckout(['currency' => 'USD']);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_diagnostic_logs_exclude_keys_tokens_and_card_data(): void
    {
        Http::preventStrayRequests();
        Log::spy();
        $provider = app(FittService::class)->forCurrency('EUR');
        $response = ['response_status' => 'success', 'merchant_id' => '4056527', 'order_id' => 'safe-order',
            'checkout_url' => 'https://pay.flitt.com/approve', 'rectoken' => 'sensitive-token', 'masked_card' => 'sensitive-card'];
        $response['signature'] = $provider->generateSignature($response);
        Http::fake(['flitt.example/*' => Http::response(['response' => $response])]);
        $provider->createCheckout(['order_id' => 'safe-order', 'currency' => 'EUR', 'amount' => 1000, 'rectoken' => 'sensitive-token']);
        Log::shouldHaveReceived('info')->twice()->withArgs(function (string $message, array $context): bool {
            $this->assertSame('4056527', $context['merchant_id']);
            $encoded = json_encode($context);
            foreach (['eur-only-secret', 'sensitive-token', 'sensitive-card', 'signature'] as $sensitive) {
                $this->assertStringNotContainsString($sensitive, $encoded);
            }

            return true;
        });
    }

    private function bound(string $currency): CustomerSubscriptions
    {
        $record = CustomerSubscriptionsFactory::new()->create(['gateway' => 'tbc_flitt', 'currency' => $currency,
            'amount' => $currency === 'GEL' ? '20.00' : '10.00', 'auto_renew' => true,
            'checkout_key' => (string) Str::uuid(), 'gateway_subscription_id' => null]);
        app(FittService::class)->forCurrency($currency)->bindSubscription($record);
        $record->update(['gateway_subscription_id' => $record->checkout_key]);

        return $record;
    }

    /** @return array<string, mixed> */
    private function receipt(CustomerSubscriptions $record): array
    {
        return ['order_id' => $record->checkout_key, 'payment_id' => 'payment-'.$record->id,
            'merchant_id' => $record->currency === 'GEL' ? 'gel-id' : '4056527', 'currency' => $record->currency,
            'amount' => (int) round((float) $record->amount * 100), 'order_status' => 'approved', 'response_status' => 'success',
            'order_time' => now('Asia/Tbilisi')->format('d.m.Y H:i:s')];
    }
}
