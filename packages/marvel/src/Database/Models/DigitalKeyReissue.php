<?php

namespace Marvel\Database\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DigitalKeyReissue extends Model
{
    public const STATUS_PENDING_REVOCATION = 'pending_revocation';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'subscription_id',
        'old_product_key_id',
        'new_product_key_id',
        'requested_by',
        'completed_by',
        'revocation_confirmed_by',
        'status',
        'reason',
        'notes',
        'revocation_confirmed_at',
        'completed_at',
    ];

    protected $casts = [
        'revocation_confirmed_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(ProductSubscription::class, 'subscription_id');
    }

    public function oldKey(): BelongsTo
    {
        return $this->belongsTo(ProductKey::class, 'old_product_key_id');
    }

    public function newKey(): BelongsTo
    {
        return $this->belongsTo(ProductKey::class, 'new_product_key_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }
}
