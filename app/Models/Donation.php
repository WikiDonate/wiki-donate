<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class Donation extends Model
{
    use HasFactory;

    public const METHOD_PAYPAL = 'paypal';

    public const METHOD_STRIPE = 'stripe';

    public const STATUS_PENDING = 'pending';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_REFUNDED = 'refunded';

    protected $fillable = [
        'uuid',
        'user_id',
        'donation_formula_id',
        'payment_method',
        'gateway_reference',
        'donor_name',
        'donor_email',
        'amount',
        'currency',
        'status',
        'metadata',
        'refunded_at',
        'refund_reference',
        'refund_amount',
        'completed_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'metadata' => 'array',
        'refunded_at' => 'datetime',
        'refund_amount' => 'decimal:2',
        'completed_at' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            if (empty($model->uuid)) {
                $model->uuid = Str::uuid()->toString();
            }
        });
    }

    /**
     * Match a donation by its gateway identity — the generic pair that phase 3
     * migrated every webhook/capture lookup onto.
     */
    public function scopeGateway($query, string $method, string $reference)
    {
        return $query->where('payment_method', $method)
            ->where('gateway_reference', $reference);
    }

    /**
     * Generic gateway reference for this donation (PayPal order id, Stripe
     * session id, ...). Replaces the dropped per-gateway id columns.
     */
    public function gatewayReference(): ?string
    {
        return $this->gateway_reference;
    }

    /**
     * Generic payment method code ('paypal', 'stripe', ...).
     */
    public function paymentMethodCode(): ?string
    {
        return $this->payment_method;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function formula()
    {
        return $this->belongsTo(DonationFormula::class, 'donation_formula_id');
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }

    public function isRefunded(): bool
    {
        return $this->status === self::STATUS_REFUNDED;
    }

    /**
     * Timestamp the deadline auto-refund clock counts from.
     *
     * Prefers `completed_at`; falls back to `created_at` for legacy rows that
     * completed before the column existed.
     */
    public function ageAnchor(): ?Carbon
    {
        return $this->completed_at ?? $this->created_at;
    }

    /**
     * Provider capture / payment-intent id a refund must target.
     *
     * PayPal refunds a capture (metadata.payment_id); Stripe refunds a payment
     * intent (metadata.payment_intent_id). Legacy rows may carry neither, in
     * which case a refund cannot be issued automatically.
     */
    public function refundableReference(): ?string
    {
        $metadata = $this->metadata ?? [];

        return $metadata['payment_id']
            ?? $metadata['payment_intent_id']
            ?? null;
    }
}
