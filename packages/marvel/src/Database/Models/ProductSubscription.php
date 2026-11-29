<?php

namespace Marvel\Database\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductSubscription extends Model
{
    protected $table = 'subscriptions';

    public const STATUS_PENDING_ACTIVATION = 'pending_activation';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_REVOKED = 'revoked';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'user_id',
        'product_id',
        'product_key_id',
        'order_id',
        'order_item_id',
        'buyer_email_snapshot',
        'public_token',
        'public_token_hash',
        'starts_at',
        'activated_at',
        'expires_at',
        'expiry_warning_sent_at',
        'status',
        'activation_source',
        'claim_type',
    ];

    protected $casts = [
        'public_token' => 'encrypted',
        'starts_at' => 'datetime',
        'activated_at' => 'datetime',
        'expires_at' => 'datetime',
        'expiry_warning_sent_at' => 'datetime',
    ];

    protected $hidden = [
        'public_token',
        'public_token_hash',
    ];

    public function scopeActive($query)
    {
        return $query->where('status', self::STATUS_ACTIVE)
            ->where('expires_at', '>', now());
    }

    public function isActive(): bool
    {
        if ($this->status === self::STATUS_CANCELLED || $this->status === self::STATUS_EXPIRED) {
            return false;
        }

        return $this->expires_at !== null && $this->expires_at->isFuture();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productKey(): BelongsTo
    {
        return $this->belongsTo(ProductKey::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function reissues(): HasMany
    {
        return $this->hasMany(DigitalKeyReissue::class, 'subscription_id');
    }
}
