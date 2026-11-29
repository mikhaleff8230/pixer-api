<?php

namespace Marvel\Database\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ProductKey extends Model
{
    public const STATUS_AVAILABLE = 'available';
    public const STATUS_ASSIGNED = 'assigned';
    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'product_id',
        'product_variant_id',
        'key',
        'sku_snapshot',
        'provider',
        'panel_id',
        'server_id',
        'traffic_limit_bytes',
        'device_limit',
        'server_limits_verified_at',
        'server_limits_verified_by',
        'client_uid',
        'identity_hash',
        'subscription_url',
        'subscription_url_hash',
        'public_token_hash',
        'status',
        'order_id',
        'order_item_id',
        'unit_index',
        'buyer_user_id',
        'buyer_email_snapshot',
        'assigned_at',
        'activated_at',
        'expires_at',
        'revoked_at',
        'sync_status',
        'used_by',
        'used_at',
    ];

    protected $hidden = [
        'key',
        'subscription_url',
        'subscription_url_hash',
        'identity_hash',
        'public_token_hash',
    ];

    protected $casts = [
        'subscription_url' => 'encrypted',
        'assigned_at' => 'datetime',
        'activated_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'used_at' => 'datetime',
        'server_limits_verified_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function usedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'used_by');
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_user_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function subscription(): HasOne
    {
        return $this->hasOne(ProductSubscription::class, 'product_key_id');
    }

    public function limitsVerifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'server_limits_verified_by');
    }
}
