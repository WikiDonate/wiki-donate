<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Append-only transactions ledger.
 *
 * One immutable row per money movement. Originals are never edited or
 * deleted; a correction (refund, payout reversal) is a NEW row that points at
 * the original through `reverses_transaction_id` and marks the original
 * `reversed`. Balances and reports read from here, so a refund is always an
 * explicit offsetting line rather than a vanished income row.
 *
 * Mutating an existing row is refused at the model level: the guarantee is
 * only worth something if nothing can quietly rewrite history.
 */
class Transaction extends Model
{
    public const TYPE_DONATION = 'donation';

    public const TYPE_PAYOUT = 'payout';

    public const TYPE_REFUND = 'refund';

    public const DIRECTION_IN = 'in';

    public const DIRECTION_OUT = 'out';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_REVERSED = 'reversed';

    protected $fillable = [
        'uuid',
        'type',
        'direction',
        'amount',
        'currency',
        'status',
        'donation_id',
        'organization_payout_id',
        'donation_formula_id',
        'article_id',
        'user_id',
        'organization_key',
        'organization_name',
        'donor_name',
        'donor_email',
        'reason',
        'reverses_transaction_id',
        'actor_id',
        'actor_role',
        'note',
        'reference',
        'occurred_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'occurred_at' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
            if (empty($model->status)) {
                $model->status = self::STATUS_SETTLED;
            }
            if (empty($model->occurred_at)) {
                $model->occurred_at = now();
            }
        });

        static::updating(function (Transaction $transaction) {
            // The only permitted change is flipping `settled` → `reversed`
            // (recording that an offsetting row exists). Money fields are
            // frozen forever.
            $dirty = array_keys($transaction->getDirty());

            if ($dirty !== ['status']) {
                throw new \RuntimeException(
                    'Transactions are append-only; only the status may change to mark a reversal.'
                );
            }
        });

        static::deleting(function () {
            throw new \RuntimeException('Transactions are append-only and cannot be deleted.');
        });
    }

    public function donation()
    {
        return $this->belongsTo(Donation::class);
    }

    public function payout()
    {
        return $this->belongsTo(OrganizationPayout::class, 'organization_payout_id');
    }

    public function formula()
    {
        return $this->belongsTo(DonationFormula::class, 'donation_formula_id');
    }

    public function reverses()
    {
        return $this->belongsTo(self::class, 'reverses_transaction_id');
    }
}
