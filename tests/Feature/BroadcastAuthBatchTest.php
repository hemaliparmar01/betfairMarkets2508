<?php

namespace Tests\Feature;

use App\Services\CustomerAuthService;
use Database\Factories\CustomerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BroadcastAuthBatchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(CustomerAuthService::class);
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => 'test-app']);
        require base_path('routes/channels.php');
    }

    public function test_twenty_races_authorize_in_one_request_with_the_same_per_channel_signatures(): void
    {
        $customer = CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]);
        $channels = array_map(static fn (int $id): string => 'private-sports.horseracing.odds.'.$id, range(1, 20));
        $response = $this->actingAs($customer, 'customers')->postJson('/broadcasting/auth/batch', ['socket_id' => '123.456', 'channels' => $channels])->assertOk();
        $this->assertCount(20, $response->json('authorizations'));
        foreach ($channels as $channel) {
            $this->assertSame('test-key:'.hash_hmac('sha256', '123.456:'.$channel, 'test-secret'), $response->json('authorizations')[$channel]['auth']);
        }
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_one_forbidden_channel_cannot_borrow_another_customers_permission(): void
    {
        $customer = CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]);
        $own = 'private-customers.'.$customer->id.'.alerts';
        $other = 'private-customers.'.($customer->id + 1).'.alerts';
        $race = 'private-sports.horseracing.odds.456';
        $response = $this->actingAs($customer, 'customers')->postJson('/broadcasting/auth/batch', ['socket_id' => '123.456', 'channels' => [$own, $other, $race]])->assertOk();
        $this->assertArrayHasKey($own, $response->json('authorizations'));
        $this->assertArrayHasKey($race, $response->json('authorizations'));
        $this->assertArrayNotHasKey($other, $response->json('authorizations'));
        $this->assertSame(403, $response->json('errors')[$other]['status']);
    }

    public function test_expired_blocked_suspended_or_unverified_customers_cannot_authorize_race_channels(): void
    {
        foreach ([['trial_ends_at' => now()->subDay(), 'subscription_ends_at' => now()->subDays(2)], ['is_verified' => false], ['is_blocked' => true], ['is_suspended' => true]] as $changes) {
            $customer = CustomerFactory::new()->create(array_replace(['trial_ends_at' => now()->addDay()], $changes));
            $channel = 'private-sports.horseracing.odds.456';
            $response = $this->actingAs($customer, 'customers')->postJson('/broadcasting/auth/batch', ['socket_id' => '123.456', 'channels' => [$channel]])->assertOk();
            $this->assertSame([], $response->json('authorizations'));
            $this->assertSame(403, $response->json('errors')[$channel]['status']);
        }
    }

    public function test_guests_and_malformed_or_oversized_batches_are_rejected(): void
    {
        $payload = ['socket_id' => '123.456', 'channels' => ['private-sports.horseracing.odds.456']];
        $this->postJson('/broadcasting/auth/batch', $payload)->assertUnauthorized();
        $this->actingAs(CustomerFactory::new()->create(), 'customers');
        $this->postJson('/broadcasting/auth/batch', array_replace($payload, ['socket_id' => 'malformed']))->assertUnprocessable();
        $this->postJson('/broadcasting/auth/batch', array_replace($payload, ['channels' => []]))->assertUnprocessable();
        $this->postJson('/broadcasting/auth/batch', array_replace($payload, ['channels' => array_fill(0, 51, $payload['channels'][0])]))->assertUnprocessable();
        $this->postJson('/broadcasting/auth/batch', array_replace($payload, ['channels' => ['private-admin.secrets']]))->assertUnprocessable();
    }
}
