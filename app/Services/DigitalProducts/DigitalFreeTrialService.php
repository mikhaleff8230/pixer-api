<?php

namespace App\Services\DigitalProducts;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Marvel\Database\Models\Product;
use Marvel\Database\Models\ProductKey;
use Marvel\Database\Models\ProductSubscription;
use Marvel\Database\Models\User;
use Marvel\Enums\ProductStatus;
use Marvel\Notifications\DigitalSubscriptionReadyNotification;

class DigitalFreeTrialService
{
    public const CLAIM_TYPE = 'free_trial';

    public function claim(Product $product, User $user): ProductSubscription
    {
        abort_unless(config('digital_products.free_trial_enabled'), 404);

        $settings = (array) $product->subscription_data;
        $durationDays = (int) ($product->duration_days ?: $product->subscription_days);
        $trafficLimitBytes = (int) ($settings['traffic_limit_bytes'] ?? 0);
        $deviceLimit = (int) ($settings['device_limit'] ?? 0);

        if (!(bool) $product->is_digital
            || $product->status !== ProductStatus::PUBLISH
            || $product->digital_product_type !== 'subscription'
            || (float) $product->price !== 0.0
            || ($settings['free_trial_enabled'] ?? false) !== true
            || $durationDays !== 1
            || $trafficLimitBytes !== 1073741824
            || $deviceLimit !== 1) {
            throw ValidationException::withMessages([
                'product' => 'Бесплатный тариф должен быть отдельной цифровой подпиской: 0 ₽, 1 день, 1 ГБ и 1 устройство.',
            ]);
        }

        try {
            $subscription = DB::transaction(function () use ($product, $user, $trafficLimitBytes, $deviceLimit) {
                User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

                if (ProductSubscription::query()
                    ->where('user_id', $user->id)
                    ->where('product_id', $product->id)
                    ->where('claim_type', self::CLAIM_TYPE)
                    ->exists()) {
                    throw ValidationException::withMessages(['trial' => 'Бесплатный тариф уже был получен.']);
                }

                $key = ProductKey::query()
                    ->where('product_id', $product->id)
                    ->where('status', ProductKey::STATUS_AVAILABLE)
                    ->whereNull('order_id')
                    ->where('traffic_limit_bytes', $trafficLimitBytes)
                    ->where('device_limit', $deviceLimit)
                    ->whereNotNull('server_limits_verified_at')
                    ->whereNotNull('server_limits_verified_by')
                    ->whereNotNull('subscription_url')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();

                if (!$key) {
                    throw ValidationException::withMessages([
                        'pool' => 'Нет свободного ключа с подтверждёнными на сервере лимитами 1 ГБ / 1 устройство.',
                    ]);
                }

                $key->forceFill([
                    'status' => ProductKey::STATUS_ASSIGNED,
                    'buyer_user_id' => $user->id,
                    'buyer_email_snapshot' => $user->email,
                    'assigned_at' => now(),
                    'used_by' => $user->id,
                    'used_at' => now(),
                    'sync_status' => 'free_trial_assigned',
                ])->save();

                $token = Str::random(64);
                return ProductSubscription::query()->create([
                    'user_id' => $user->id,
                    'product_id' => $product->id,
                    'product_key_id' => $key->id,
                    'buyer_email_snapshot' => $user->email,
                    'public_token' => $token,
                    'public_token_hash' => hash('sha256', $token),
                    'starts_at' => null,
                    'activated_at' => null,
                    'expires_at' => null,
                    'status' => ProductSubscription::STATUS_PENDING_ACTIVATION,
                    'activation_source' => null,
                    'claim_type' => self::CLAIM_TYPE,
                ]);
            }, 3);
        } catch (QueryException $exception) {
            if (in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                throw ValidationException::withMessages(['trial' => 'Бесплатный тариф уже был получен.']);
            }
            throw $exception;
        }

        app(DigitalInventoryService::class)->checkLowStock((int) $product->id);
        $user->notify(new DigitalSubscriptionReadyNotification((string) $product->name));

        return $subscription;
    }
}
