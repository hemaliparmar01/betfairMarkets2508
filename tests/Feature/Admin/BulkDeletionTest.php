<?php

namespace Tests\Feature\Admin;

use App\Models\ContactMessage;
use App\Models\Customer;
use App\Models\CustomerLoginSession;
use App\Models\User;
use App\Services\SubscriptionService;
use Database\Factories\CustomerFactory;
use Database\Factories\CustomerSubscriptionsFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class BulkDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['services.turnstile.enabled' => false, 'cache.default' => 'array']);
        Cache::flush();
        Http::preventStrayRequests();
    }

    public function test_guests_and_customers_cannot_delete_any_admin_records(): void
    {
        $message = ContactMessage::factory()->create();
        $customer = CustomerFactory::new()->create();
        foreach (['/admin/contact-messages/'.$message->id, '/admin/contact-messages/bulk', '/admin/contact-messages/robertbug', '/admin/users/'.$customer->id, '/admin/users/bulk'] as $path) {
            $this->deleteJson($path, ['confirm' => true, 'ids' => [$customer->id]])->assertUnauthorized();
        }
        $this->actingAs($customer, 'customers')->deleteJson('/admin/users/'.$customer->id, ['confirm' => true])->assertUnauthorized();
        $this->assertDatabaseCount('contact_messages', 1);
        $this->assertNotNull($customer->fresh());
    }

    public function test_admin_can_delete_a_single_message_and_selected_messages_only(): void
    {
        $this->actingAs(User::factory()->create(), 'web');
        $messages = ContactMessage::factory()->count(4)->create();
        $this->delete('/admin/contact-messages/'.$messages[0]->id, ['confirm' => true])->assertRedirect(route('admin.contact_messages.index'));
        $this->delete('/admin/contact-messages/bulk', ['confirm' => true, 'ids' => [$messages[1]->id, $messages[2]->id]])->assertRedirect();
        $this->assertDatabaseCount('contact_messages', 1);
        $this->assertModelExists($messages[3]);
    }

    public function test_robertbug_cleanup_covers_every_page_without_deleting_other_names(): void
    {
        $this->actingAs(User::factory()->create(), 'web');
        ContactMessage::factory()->count(35)->create(['name' => 'Robertbug']);
        ContactMessage::factory()->create(['name' => ' ROBERTBUG ']);
        $legitimate = ContactMessage::factory()->create(['name' => 'Robert', 'subject' => 'Question about prices']);
        $similar = ContactMessage::factory()->create(['name' => 'Robertbug Jr']);
        $this->get('/admin/contact-messages')->assertOk()->assertSee('Delete Robertbug spam (36)');
        $this->delete('/admin/contact-messages/robertbug', ['confirm' => true, 'expected_count' => 36])->assertRedirect();
        $this->assertDatabaseCount('contact_messages', 2);
        $this->assertModelExists($legitimate);
        $this->assertModelExists($similar);
    }

    public function test_changed_cleanup_count_missing_confirmation_and_invalid_bulk_selection_do_not_delete(): void
    {
        $this->actingAs(User::factory()->create(), 'web');
        $message = ContactMessage::factory()->create(['name' => 'Robertbug']);
        $this->deleteJson('/admin/contact-messages/robertbug', ['confirm' => true, 'expected_count' => 2])->assertUnprocessable();
        $this->deleteJson('/admin/contact-messages/'.$message->id)->assertUnprocessable();
        foreach ([[], [$message->id, $message->id], [$message->id, 999999]] as $ids) {
            $this->deleteJson('/admin/contact-messages/bulk', ['confirm' => true, 'ids' => $ids])->assertUnprocessable();
        }
        $this->assertDatabaseCount('contact_messages', 1);
    }

    public function test_customer_delete_closes_all_sessions_revokes_tokens_and_preserves_billing_records(): void
    {
        $customer = CustomerFactory::new()->create(['active_session_id' => 'active-customer-session', 'remember_token' => 'remember-me',
            'code' => 'verification-code', 'login_otp' => 'login-code', 'telegram_chat_id' => '123', 'telegram_available' => true,
            'telegram_token_hash' => 'link-token', 'tg_ltd' => true]);
        $other = CustomerFactory::new()->create();
        $subscription = CustomerSubscriptionsFactory::new()->create(['customer_id' => $customer->id, 'auto_renew' => false]);
        foreach (['active-customer-session', 'second-customer-session'] as $session) {
            CustomerLoginSession::query()->create(['customer_id' => $customer->id, 'session_id' => $session, 'device_type' => 'desktop', 'logged_in_at' => now()->subMinute()]);
            Session::getHandler()->write($session, 'private-session-data');
        }
        $resetToken = Password::broker('customers')->createToken($customer);
        $this->actingAs(User::factory()->create(), 'web')->delete('/admin/users/'.$customer->id, ['confirm' => true])->assertRedirect(route('admin.users'));
        $this->assertSoftDeleted($customer);
        $this->assertNull(Customer::query()->find($customer->id));
        $deleted = Customer::withTrashed()->findOrFail($customer->id);
        $this->assertTrue($deleted->is_blocked);
        $this->assertNull($deleted->remember_token);
        $this->assertNull($deleted->login_otp);
        $this->assertNull($deleted->code);
        $this->assertNull($deleted->active_session_id);
        $this->assertNull($deleted->telegram_chat_id);
        $this->assertFalse($deleted->tg_ltd);
        $this->assertFalse(Password::broker('customers')->tokenExists($customer, $resetToken));
        $this->assertSame(0, $deleted->loginSessions()->whereNull('logged_out_at')->count());
        $this->assertEmpty(Session::getHandler()->read('active-customer-session'));
        $this->assertEmpty(Session::getHandler()->read('second-customer-session'));
        $this->assertModelExists($subscription);
        $this->assertModelExists($other);
        $this->get('/admin/users')->assertOk()->assertDontSee($customer->email)->assertSee($other->email);
        $this->actingAs($customer, 'customers')->getJson('/auth/session-status')->assertUnauthorized();
        $this->assertGuest('customers');
        $this->getJson('/notifications/status')->assertUnauthorized();
        $this->postJson('/login', ['identity' => $customer->email, 'password' => 'password'])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_customer_bulk_delete_is_scoped_and_requires_explicit_confirmation(): void
    {
        $this->actingAs(User::factory()->create(), 'web');
        $customers = CustomerFactory::new()->count(3)->create();
        $this->deleteJson('/admin/users/bulk', ['ids' => [$customers[0]->id]])->assertUnprocessable();
        $this->delete('/admin/users/bulk', ['confirm' => true, 'ids' => [$customers[0]->id, $customers[1]->id]])->assertRedirect();
        $this->assertSoftDeleted($customers[0]);
        $this->assertSoftDeleted($customers[1]);
        $this->assertModelExists($customers[2]);
    }

    public function test_recurring_billing_prevents_partial_customer_deletion_until_cancelled(): void
    {
        $this->actingAs(User::factory()->create(), 'web');
        $first = CustomerFactory::new()->create();
        $paid = CustomerFactory::new()->create();
        CustomerSubscriptionsFactory::new()->create(['customer_id' => $paid->id, 'auto_renew' => true]);
        $this->deleteJson('/admin/users/bulk', ['confirm' => true, 'ids' => [$first->id, $paid->id]])->assertUnprocessable()->assertJsonValidationErrors('ids');
        $this->assertNull($first->fresh()->deleted_at);
        $this->assertNull($paid->fresh()->deleted_at);
        Http::assertNothingSent();
    }

    public function test_late_payment_record_does_not_restore_access_to_a_deleted_customer(): void
    {
        $this->actingAs(User::factory()->create(), 'web');
        $customer = CustomerFactory::new()->create();
        $subscription = CustomerSubscriptionsFactory::new()->create(['customer_id' => $customer->id, 'auto_renew' => false]);
        $this->delete('/admin/users/'.$customer->id, ['confirm' => true])->assertRedirect();
        app(SubscriptionService::class)->paid($subscription, 'event-after-delete', 'payment-after-delete', $subscription->amount, $subscription->currency, now());
        $this->assertDatabaseHas('subscription_payments', ['event_id' => 'event-after-delete', 'status' => 'paid']);
        $this->assertSoftDeleted($customer);
        $this->assertTrue(Customer::withTrashed()->findOrFail($customer->id)->is_blocked);
        $this->assertNull(Customer::query()->find($customer->id));
        Http::assertNothingSent();
    }
}
