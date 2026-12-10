<?php

namespace App\Services\Admin;

use App\Models\Customer;
use App\Models\CustomerSubscriptions;
use App\Repositories\CustomerRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;

class CustomerDeletionService
{
    public function __construct(private CustomerRepository $customers) {}

    /** @param list<int> $ids */
    public function delete(array $ids): int
    {
        sort($ids, SORT_NUMERIC);
        $locks = [];
        try {
            foreach ($ids as $id) {
                $lock = Cache::lock('subscription-customer:'.$id, 120);
                $lock->block(5);
                $locks[] = $lock;
            }

            return DB::transaction(function () use ($ids): int {
                $customers = Customer::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
                if ($customers->count() !== count($ids)) {
                    throw ValidationException::withMessages(['ids' => __('Some selected customers are no longer available. Refresh and try again.')]);
                }
                if (CustomerSubscriptions::query()->whereIn('customer_id', $ids)->where(function ($query): void {
                    $query->where('auto_renew', true)->orWhere('status', 'cancellation_pending');
                })->exists()) {
                    throw ValidationException::withMessages(['ids' => __('Cancel recurring subscriptions before deleting these customers.')]);
                }
                foreach ($customers as $customer) {
                    $sessions = $customer->loginSessions()->whereNull('logged_out_at')->pluck('session_id')->push($customer->active_session_id)->filter()->unique();
                    foreach ($sessions as $session) {
                        $this->customers->closeSession((int) $customer->id, (string) $session);
                        if ($session !== request()->session()->getId()) {
                            Session::getHandler()->destroy((string) $session);
                        }
                    }
                    $customer->forceFill(['is_blocked' => true, 'is_suspended' => true, 'active_session_id' => null,
                        'remember_token' => null, 'code' => null, 'login_otp' => null,
                        'telegram_chat_id' => null, 'telegram_username' => null, 'telegram_available' => false,
                        'telegram_token_hash' => null, 'telegram_token_expires_at' => null, 'popup_enabled' => false,
                        'tg_ht00' => false, 'tg_00_70' => false, 'tg_fav_losing' => false, 'tg_ltd' => false,
                        'tg_prematch_drops' => false, 'tg_market_shock' => false])->save();
                    Password::broker('customers')->deleteToken($customer);
                    $customer->delete();
                }

                return $customers->count();
            });
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }
}
