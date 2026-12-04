<?php

namespace App\Services\Ledger;

use App\Models\Donation;
use App\Models\OrganizationPayout;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Single entry point for writing the append-only transactions ledger.
 *
 * Nothing else should create Transaction rows directly: funnelling every money
 * event through here keeps the invariants in one place —
 *  - one row per event, immutable;
 *  - a reversal is a NEW offsetting row plus a status flip on the original,
 *    never an edit;
 *  - recording is idempotent per source, so a retried webhook or a re-run
 *    sweep cannot double-post.
 */
class LedgerService
{
    /**
     * Record a completed donation as money in.
     *
     * Idempotent: a re-delivered webhook for the same donation posts nothing
     * the second time (checked by donation_id + type).
     */
    public function recordDonation(Donation $donation): ?Transaction
    {
        if ($this->alreadyRecorded(Transaction::TYPE_DONATION, donationId: $donation->id)) {
            return null;
        }

        $formula = $donation->formula;

        return $this->post([
            'type' => Transaction::TYPE_DONATION,
            'direction' => Transaction::DIRECTION_IN,
            'amount' => $donation->amount,
            'currency' => strtoupper((string) $donation->currency),
            'donation_id' => $donation->id,
            'donation_formula_id' => $donation->donation_formula_id,
            'article_id' => $formula?->article_id,
            'user_id' => $donation->user_id,
            'donor_name' => $donation->donor_name,
            'donor_email' => $donation->donor_email,
            'occurred_at' => $donation->completed_at ?? $donation->created_at ?? now(),
        ]);
    }

    /**
     * Record an organization payout as money out.
     *
     * Idempotent per payout row.
     */
    public function recordPayout(OrganizationPayout $payout): ?Transaction
    {
        if ($this->alreadyRecorded(Transaction::TYPE_PAYOUT, payoutId: $payout->id)) {
            return null;
        }

        return $this->post([
            'type' => Transaction::TYPE_PAYOUT,
            'direction' => Transaction::DIRECTION_OUT,
            'amount' => $payout->amount,
            'currency' => strtoupper((string) $payout->currency),
            'organization_payout_id' => $payout->id,
            'donation_formula_id' => $payout->donation_formula_id,
            'organization_key' => $payout->organization_key,
            'organization_name' => $payout->organization_name,
            'actor_id' => $payout->actor_id,
            'actor_role' => 'Admin',
            'note' => $payout->note,
            'occurred_at' => $payout->paid_at ?? $payout->submitted_at ?? $payout->created_at ?? now(),
        ]);
    }

    /**
     * Record a donor refund as money out, offsetting the original donation.
     *
     * A donation may be refunded in multiple org-share slices; each slice posts
     * its own immutable refund row. The original donation row is marked
     * `reversed` only when the donation is fully refunded.
     */
    public function recordRefund(
        Donation $donation,
        float $amount,
        string $reason,
        int $actorId = 0,
        ?string $organizationKey = null,
        ?string $reference = null
    ): ?Transaction {
        $query = Transaction::query()
            ->where('type', Transaction::TYPE_REFUND)
            ->where('donation_id', $donation->id);

        if ($organizationKey !== null) {
            $query->where('organization_key', $organizationKey);
        }

        // The provider reference identifies a single slice: a donation can be
        // refunded more than once for the SAME organization (an initial share,
        // then a top-up), and each slice has its own reference. Deduping on the
        // reference keeps each slice's row while still refusing to double-post a
        // retried call. Without a reference, fall back to the per-(donation,org)
        // guard so an ambiguous retry cannot duplicate.
        if ($reference !== null && $reference !== '') {
            $query->where('reference', $reference);
        }

        if ($query->exists()) {
            return null;
        }

        return DB::transaction(function () use ($donation, $amount, $reason, $actorId, $organizationKey, $reference) {
            $original = Transaction::query()
                ->where('type', Transaction::TYPE_DONATION)
                ->where('donation_id', $donation->id)
                ->first();

            $refund = $this->post([
                'type' => Transaction::TYPE_REFUND,
                'direction' => Transaction::DIRECTION_OUT,
                'amount' => $amount,
                'currency' => strtoupper((string) $donation->currency),
                'donation_id' => $donation->id,
                'donation_formula_id' => $donation->donation_formula_id,
                'organization_key' => $organizationKey,
                'donor_name' => $donation->donor_name,
                'donor_email' => $donation->donor_email,
                'reason' => $reason,
                'reference' => $reference,
                'reverses_transaction_id' => $original?->id,
                'actor_id' => $actorId ?: null,
                'actor_role' => $actorId ? 'Admin' : 'System',
                'occurred_at' => now(),
            ]);

            // Only mark the original donation reversed once it is fully refunded.
            if ($original && $donation->isRefunded()) {
                $original->status = Transaction::STATUS_REVERSED;
                $original->save();
            }

            return $refund;
        });
    }

    /**
     * Mark an on-ledger payout reversed (money came back) without deleting it.
     */
    public function reversePayout(OrganizationPayout $payout, string $reason, int $actorId = 0): void
    {
        $original = Transaction::query()
            ->where('type', Transaction::TYPE_PAYOUT)
            ->where('organization_payout_id', $payout->id)
            ->first();

        if (! $original || $original->status === Transaction::STATUS_REVERSED) {
            return;
        }

        DB::transaction(function () use ($original, $payout, $reason, $actorId) {
            // The reversal of an outflow is money back in — a new row.
            $this->post([
                'type' => Transaction::TYPE_PAYOUT,
                'direction' => Transaction::DIRECTION_IN,
                'amount' => $payout->amount,
                'currency' => strtoupper((string) $payout->currency),
                'organization_payout_id' => $payout->id,
                'donation_formula_id' => $payout->donation_formula_id,
                'organization_key' => $payout->organization_key,
                'organization_name' => $payout->organization_name,
                'reason' => $reason,
                'reverses_transaction_id' => $original->id,
                'actor_id' => $actorId ?: null,
                'actor_role' => $actorId ? 'Admin' : 'System',
                'occurred_at' => now(),
            ]);

            $original->status = Transaction::STATUS_REVERSED;
            $original->save();
        });
    }

    /**
     * Insert one immutable ledger row. The only writer of `transactions`.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function post(array $attributes): Transaction
    {
        return Transaction::create($attributes);
    }

    /**
     * Whether a settled row already exists for this source event.
     */
    private function alreadyRecorded(string $type, ?int $donationId = null, ?int $payoutId = null): bool
    {
        $query = Transaction::query()->where('type', $type);

        if ($donationId !== null) {
            $query->where('donation_id', $donationId);
        }

        if ($payoutId !== null) {
            $query->where('organization_payout_id', $payoutId);
        }

        try {
            return $query->exists();
        } catch (Throwable) {
            // Ledger must never break the primary write it accompanies.
            return false;
        }
    }
}
