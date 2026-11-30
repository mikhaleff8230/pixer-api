<?php

namespace App\Services\DigitalProducts;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Marvel\Database\Models\DigitalKeyReissue;
use Marvel\Database\Models\ProductKey;
use Marvel\Database\Models\ProductSubscription;
use Marvel\Notifications\DigitalSubscriptionReissuedNotification;

class DigitalKeyReissueService
{
    public function prepare(ProductSubscription $subscription, int $actorId, string $reason, ?string $notes): DigitalKeyReissue
    {
        return DB::transaction(function () use ($subscription, $actorId, $reason, $notes) {
            $lockedSubscription = ProductSubscription::query()->lockForUpdate()->findOrFail($subscription->id);
            if ($lockedSubscription->claim_type === DigitalFreeTrialService::CLAIM_TYPE) {
                throw ValidationException::withMessages(['subscription' => 'Перевыпуск пробного тарифа недоступен.']);
            }
            if (in_array($lockedSubscription->status, [
                ProductSubscription::STATUS_REVOKED,
                ProductSubscription::STATUS_CANCELLED,
            ], true)) {
                throw ValidationException::withMessages(['subscription' => 'Отозванную или отменённую подписку нельзя перевыпустить.']);
            }

            $pendingExists = DigitalKeyReissue::query()
                ->where('subscription_id', $lockedSubscription->id)
                ->where('status', DigitalKeyReissue::STATUS_PENDING_REVOCATION)
                ->lockForUpdate()
                ->exists();
            if ($pendingExists) {
                throw ValidationException::withMessages(['subscription' => 'Для подписки уже ожидается подтверждение отзыва.']);
            }

            $oldKey = ProductKey::query()->lockForUpdate()->findOrFail($lockedSubscription->product_key_id);
            if ($oldKey->sync_status === 'url_only') {
                throw ValidationException::withMessages(['key' => 'Для перевыпуска требуется UID исходного клиента.']);
            }
            $newKey = ProductKey::query()
                ->where('product_id', $lockedSubscription->product_id)
                ->where('status', ProductKey::STATUS_AVAILABLE)
                ->whereNull('order_id')
                ->where('sync_status', '!=', 'url_only')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();
            if (!$newKey) {
                throw ValidationException::withMessages(['pool' => 'Нет свободного ключа того же тарифа.']);
            }

            $newKey->forceFill([
                'status' => ProductKey::STATUS_ASSIGNED,
                'order_id' => $lockedSubscription->order_id,
                'buyer_user_id' => $lockedSubscription->user_id,
                'buyer_email_snapshot' => $lockedSubscription->buyer_email_snapshot,
                'assigned_at' => now(),
                'used_by' => $lockedSubscription->user_id,
                'used_at' => now(),
                'sync_status' => 'reissue_reserved',
            ])->save();

            return DigitalKeyReissue::create([
                'subscription_id' => $lockedSubscription->id,
                'old_product_key_id' => $oldKey->id,
                'new_product_key_id' => $newKey->id,
                'requested_by' => $actorId,
                'status' => DigitalKeyReissue::STATUS_PENDING_REVOCATION,
                'reason' => $reason,
                'notes' => $notes,
            ])->fresh(['oldKey', 'newKey']);
        }, 3);
    }

    public function confirm(DigitalKeyReissue $reissue, int $actorId, ?string $notes): DigitalKeyReissue
    {
        $completed = DB::transaction(function () use ($reissue, $actorId, $notes) {
            $locked = DigitalKeyReissue::query()->lockForUpdate()->findOrFail($reissue->id);
            if ($locked->status !== DigitalKeyReissue::STATUS_PENDING_REVOCATION) {
                throw ValidationException::withMessages(['reissue' => 'Перевыпуск уже завершён или отменён.']);
            }

            $subscription = ProductSubscription::query()->lockForUpdate()->findOrFail($locked->subscription_id);
            $oldKey = ProductKey::query()->lockForUpdate()->findOrFail($locked->old_product_key_id);
            $newKey = ProductKey::query()->lockForUpdate()->findOrFail($locked->new_product_key_id);
            if ($newKey->status !== ProductKey::STATUS_ASSIGNED || $newKey->sync_status !== 'reissue_reserved') {
                throw ValidationException::withMessages(['key' => 'Зарезервированный ключ недоступен. Текущая подписка не изменена.']);
            }

            $oldOrderItemId = $oldKey->order_item_id;
            $oldUnitIndex = $oldKey->unit_index;
            $oldKey->forceFill([
                'status' => ProductKey::STATUS_REVOKED,
                'revoked_at' => now(),
                'sync_status' => 'manual_revocation_confirmed',
                'order_item_id' => null,
                'unit_index' => null,
            ])->save();

            $newKey->forceFill([
                'order_item_id' => $oldOrderItemId,
                'unit_index' => $oldUnitIndex,
                'activated_at' => null,
                'expires_at' => null,
                'sync_status' => 'manual_reissue_confirmed',
            ])->save();

            $subscription->forceFill([
                'product_key_id' => $newKey->id,
                'activation_source' => 'manual_reissue_confirmed',
            ]);
            if (in_array($subscription->status, [
                ProductSubscription::STATUS_ACTIVE, ProductSubscription::STATUS_PENDING_ACTIVATION,
            ], true) && !$subscription->expires_at?->isPast()) {
                $subscription->forceFill([
                    'status' => ProductSubscription::STATUS_PENDING_ACTIVATION,
                    'starts_at' => null,
                    'activated_at' => null,
                    'expires_at' => null,
                    'expiry_warning_sent_at' => null,
                ]);
            }
            $subscription->save();

            $locked->forceFill([
                'status' => DigitalKeyReissue::STATUS_COMPLETED,
                'completed_by' => $actorId,
                'revocation_confirmed_by' => $actorId,
                'revocation_confirmed_at' => now(),
                'completed_at' => now(),
                'notes' => $notes ?: $locked->notes,
            ])->save();

            return $locked->fresh(['subscription.user', 'subscription.product', 'oldKey', 'newKey', 'requestedBy']);
        }, 3);

        $completed->subscription?->user?->notify(
            new DigitalSubscriptionReissuedNotification(
                (string) ($completed->subscription?->product?->name ?: 'Цифровая подписка')
            )
        );

        return $completed;
    }

    public function cancel(DigitalKeyReissue $reissue, int $actorId, ?string $notes): DigitalKeyReissue
    {
        return DB::transaction(function () use ($reissue, $actorId, $notes) {
            $locked = DigitalKeyReissue::query()->lockForUpdate()->findOrFail($reissue->id);
            if ($locked->status !== DigitalKeyReissue::STATUS_PENDING_REVOCATION) {
                throw ValidationException::withMessages(['reissue' => 'Перевыпуск уже завершён или отменён.']);
            }

            $newKey = ProductKey::query()->lockForUpdate()->findOrFail($locked->new_product_key_id);
            if ($newKey->sync_status === 'reissue_reserved') {
                $newKey->forceFill([
                    'status' => ProductKey::STATUS_AVAILABLE,
                    'order_id' => null,
                    'buyer_user_id' => null,
                    'buyer_email_snapshot' => null,
                    'assigned_at' => null,
                    'used_by' => null,
                    'used_at' => null,
                    'sync_status' => 'manual',
                ])->save();
            }

            $locked->forceFill([
                'status' => DigitalKeyReissue::STATUS_CANCELLED,
                'completed_by' => $actorId,
                'notes' => $notes ?: $locked->notes,
                'completed_at' => now(),
            ])->save();

            return $locked->fresh(['subscription', 'oldKey', 'newKey', 'requestedBy']);
        }, 3);
    }
}
