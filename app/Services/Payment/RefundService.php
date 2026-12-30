<?php

namespace App\Services\Payment;

use App\Models\Donation;
use App\Models\DonationFormula;
use App\Models\Organization;
use App\Models\OrganizationPayout;
use App\Models\TransactionLog;
use App\Rules\SupportedCurrency;
use App\Services\Ledger\LedgerService;
use App\Services\Payout\OrganizationPayoutService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Refunds donors whose allocation to an organization can never be paid out.
 *
 * When a payout to an organization is blocked (unverified / no receiving
 * email / rail not enabled) or is reversed by the provider, the money that was
 * collected for that organization's share but never delivered is returned to
 * the donors — automatically.
 *
 * Safety rules (each is load-bearing):
 *  - Only the blocked organization's SHARE of each donation is refunded, never
 *    the whole donation (other allocations stay payable).
 *  - Only the UNPAID portion is refunded. If some of the allocation was already
 *    paid out, only the remainder is returned, so a refund can never drive the
 *    organization's ledger balance negative.
 *  - Ambiguous provider errors leave the donation completed (a "refund will be
 *    retried" trace is logged) — the donation is only marked refunded once the
 *    provider confirms. Mirrors the payout rule that an ambiguous submit stays
 *    pending, never failed.
 *  - Idempotent: a donation already carrying a refund_reference is skipped.
 */
class RefundService
{
    /** Tolerance for float comparisons, matching the payout overpay guard. */
    private const EPSILON = 0.009;

    public function __construct(
        private OrganizationPayoutService $payouts,
        private LedgerService $ledger,
    ) {}

    /**
     * Refund every donor whose share of $organizationKey on $formulaId was
     * collected but never (fully) paid out. The percentage comes from each
     * donation's FROZEN snapshot, never the live formula, matching the sweep.
     *
     * @return array{refunded:int, skipped:int, failed:int, amount:float}
     */
    public function refundBlockedAllocation(int $formulaId, string $organizationKey, int $actorId = 0, string $reason = 'payout_blocked'): array
    {
        $key = OrganizationPayout::makeKey($organizationKey);

        $donations = Donation::query()
            ->where('donation_formula_id', $formulaId)
            ->where('status', Donation::STATUS_COMPLETED)
            ->whereRaw('UPPER(currency) = ?', [SupportedCurrency::code()])
            ->orderBy('id')
            ->get();

        // Per-donation FIFO attribution caps each refund at what THIS donation
        // was not yet paid for; the pooled unpaid balance is an aggregate cap so
        // refunds can never exceed what was collected-but-undelivered.
        $attributionByOrg = $this->payouts->fifoPaidAttribution([$formulaId])[$formulaId] ?? [];
        $unpaidBudget = $this->unpaidPortion($formulaId, $key);

        $result = ['refunded' => 0, 'skipped' => 0, 'failed' => 0, 'amount' => 0.0];

        foreach ($donations as $donation) {
            if ($unpaidBudget <= self::EPSILON) {
                $result['skipped']++;

                continue;
            }

            // Allocation from the frozen snapshot (live formula only as legacy
            // fallback), so an org removed from the live formula is still found.
            $item = collect($this->snapshotItems($donation))->firstWhere('key', $key);

            if (! $item || (float) $item['percentage'] <= 0) {
                $result['skipped']++;

                continue;
            }

            $percentage = (float) $item['percentage'];

            $share = round((float) $donation->amount * ($percentage / 100), 2);
            $paidForThisDonation = round((float) ($attributionByOrg[$key][$donation->id] ?? 0.0), 2);
            // Subtract what was already refunded for this share so a partially
            // paid AND partially refunded donation is not refunded again.
            $refundedForOrg = $this->settledForOrg($donation, $key);
            $perDonationUnpaid = round(
                max($share - $paidForThisDonation - $refundedForOrg, 0.0),
                2
            );

            $outcome = $this->refundDonationShare(
                $donation,
                $key,
                $percentage,
                $actorId,
                $reason,
                min($perDonationUnpaid, $unpaidBudget)
            );

            $result[$outcome['status']]++;
            $result['amount'] += $outcome['amount'];
            $unpaidBudget = round($unpaidBudget - $outcome['amount'], 2);
        }

        $result['amount'] = round($result['amount'], 2);

        return $result;
    }

    /**
     * Refund one donation's share of a single organization.
     *
     * @param  float  $unpaidBudget  running unpaid remainder, so the sum of refunds cannot exceed what was collected-but-undelivered
     * @return array{status: 'refunded'|'skipped'|'failed', amount: float}
     */
    public function refundDonationShare(
        Donation $donation,
        string $organizationKey,
        float $percentage,
        int $actorId = 0,
        string $reason = 'payout_blocked',
        ?float $unpaidBudget = null
    ): array {
        // Already fully refunded.
        if ($donation->isRefunded()) {
            return ['status' => 'skipped', 'amount' => 0.0];
        }

        if (! $donation->isCompleted()) {
            return ['status' => 'skipped', 'amount' => 0.0];
        }

        $share = round((float) $donation->amount * ($percentage / 100), 2);

        if ($share <= self::EPSILON) {
            return ['status' => 'skipped', 'amount' => 0.0];
        }

        // Never refund more than is still unpaid. A supplied budget is the
        // running remainder; otherwise use this donation's share minus what it
        // was actually paid (FIFO). This is the guard keeping the ledger non-negative.
        $unpaid = $unpaidBudget ?? round(max(
            $share - $this->payouts->paidForDonation($donation, $organizationKey),
            0.0
        ), 2);

        if ($unpaid <= self::EPSILON) {
            return ['status' => 'skipped', 'amount' => 0.0];
        }

        // A donation may be split across multiple orgs. Only refund the amount
        // of this share not already refunded to the donor, and only flip the
        // donation to `refunded` once the full donation amount has been returned.
        $alreadyRefunded = round((float) ($donation->refund_amount ?? 0), 2);
        $donationRemaining = round(max((float) $donation->amount - $alreadyRefunded, 0.0), 2);

        // Policy A: never refund the non-refundable gateway fee, applied
        // proportionally to this share (provider-reported fee, else fallback %).
        $feePortion = $this->nonRefundableFeeForShare($donation, $share);
        $refundableShare = round(max($share - $feePortion, 0.0), 2);

        $refundAmount = round(min($refundableShare, $unpaid, $donationRemaining), 2);

        if ($refundAmount <= self::EPSILON) {
            return ['status' => 'skipped', 'amount' => 0.0];
        }

        $reference = $donation->refundableReference();
        if (! $reference) {
            Log::warning('Donation has no refundable gateway reference; skipping refund.', [
                'donation_id' => $donation->id,
                'payment_method' => $donation->payment_method,
            ]);

            return ['status' => 'skipped', 'amount' => 0.0];
        }

        // Distinct per slice, stable across retries; avoids deduping equal 50/50 amounts.
        $idempotencyKey = 'refund_'.sha1(
            $donation->id
            .'|'.OrganizationPayout::makeKey($organizationKey)
            .'|'.number_format($refundAmount, 2, '.', '')
        );

        try {
            $provider = app(PaymentProviderRegistry::class)
                ->forCode((string) $donation->payment_method);

            $refund = $provider->refund(
                $reference,
                $refundAmount,
                strtoupper((string) $donation->currency),
                $idempotencyKey
            );
        } catch (Throwable $e) {
            // Ambiguous/failed provider call: leave the donation completed so a
            // later run can retry; never mark refunded without confirmation.
            Log::warning('Donation refund failed; will retry.', [
                'donation_id' => $donation->id,
                'error' => $e->getMessage(),
            ]);

            $this->recordLog($donation, $reason, $actorId, 0.0, 'failed', $e->getMessage());

            return ['status' => 'failed', 'amount' => 0.0];
        }

        $duplicateReference = false;

        DB::transaction(function () use ($donation, $refund, $refundAmount, $reason, $organizationKey, $feePortion, &$duplicateReference) {
            $fresh = Donation::whereKey($donation->id)->lockForUpdate()->first() ?? $donation;

            // Ignore a deduped retry reference; never count the same refund twice.
            $referenceId = $refund['reference'] ?: null;
            if ($referenceId !== null && collect($fresh->metadata['refunds'] ?? [])->contains(
                fn ($r) => is_array($r) && ($r['reference'] ?? null) === $referenceId
            )) {
                $duplicateReference = true;

                return;
            }

            $alreadyRefunded = round((float) ($fresh->refund_amount ?? 0), 2);
            $totalRefunded = round($alreadyRefunded + $refundAmount, 2);
            $feeRetained = round((float) $feePortion, 2);

            $meta = $fresh->metadata ?? [];
            $meta['refunds'] = array_values(array_merge($meta['refunds'] ?? [], [[
                'reference' => $refund['reference'] ?: null,
                'amount' => $refundAmount,
                'fee_retained' => $feeRetained,
                'reason' => $reason,
                'organization_key' => OrganizationPayout::makeKey($organizationKey),
                'at' => now()->toISOString(),
            ]]));

            // Donation is fully settled when every cent is either refunded to the
            // donor or retained as non-refundable gateway fee / already paid out.
            $totalSettledByRefund = collect($meta['refunds'])->sum(
                fn ($r) => (float) ($r['amount'] ?? 0) + (float) ($r['fee_retained'] ?? 0)
            );
            $fullyRefunded = $totalSettledByRefund >= round((float) $fresh->amount, 2) - self::EPSILON;

            $fresh->forceFill([
                'status' => $fullyRefunded ? Donation::STATUS_REFUNDED : Donation::STATUS_COMPLETED,
                'refunded_at' => $fullyRefunded ? now() : $fresh->refunded_at,
                'refund_reference' => $refund['reference'] ?: $fresh->refund_reference,
                'refund_amount' => $totalRefunded,
                'metadata' => $meta,
            ])->save();

            $donation->forceFill($fresh->only([
                'status', 'refunded_at', 'refund_reference', 'refund_amount', 'metadata',
            ]));
        });

        if ($duplicateReference) {
            Log::warning('Provider returned a refund reference already recorded for this donation; not recording it again.', [
                'donation_id' => $donation->id,
                'payment_method' => $donation->payment_method,
                'organization_key' => OrganizationPayout::makeKey($organizationKey),
                'refund_reference' => $refund['reference'] ?: null,
                'amount' => $refundAmount,
            ]);

            return ['status' => 'skipped', 'amount' => 0.0];
        }

        $this->recordLog($donation, $reason, $actorId, $refundAmount, 'refunded', null);

        // Append-only ledger: the refund is an explicit offsetting row and the
        // original donation row is marked reversed (never edited away), so the
        // admin transaction feed reconciles.
        $this->ledger->recordRefund(
            $donation,
            $refundAmount,
            $reason,
            $actorId,
            OrganizationPayout::makeKey($organizationKey),
            $refund['reference'] ?: null
        );

        $key = OrganizationPayout::makeKey($organizationKey);
        $snapshotItem = collect($this->snapshotItems($donation))->firstWhere('key', $key);
        $organizationName = $snapshotItem['name'] ?? (Organization::where('normalized_name', $key)->value('name') ?: $organizationKey);
        $organization = Organization::where('normalized_name', $key)->first();
        $organizationUnverified = ! $organization || ! $organization->isVerified();

        DonationNotifier::notifyRefunded(
            $donation,
            $refundAmount,
            $reason,
            $organizationName,
            $organizationUnverified
        );

        return ['status' => 'refunded', 'amount' => $refundAmount];
    }

    /**
     * Refund donations whose org share is still unpaid after the configured
     * deadline (donations.refund_after_days), with the clock anchored per
     * donation (completed_at, else created_at for legacy rows).
     *
     * A multi-org donation is refunded as a whole — each share is capped by the
     * donation's own refundable remainder, so no share is starved because
     * another org on the formula was processed first.
     *
     * @return array{refunded:int, skipped:int, failed:int, amount:float}
     */
    public function sweepOverdueDonations(?int $days = null): array
    {
        $days = $days ?? (int) config('donations.refund_after_days');

        if ($days <= 0 || ! config('donations.auto_refunds', true)) {
            return ['refunded' => 0, 'skipped' => 0, 'failed' => 0, 'amount' => 0.0];
        }

        $cutoff = now()->subDays($days);

        // Completed, USD, past the deadline. A partially-refunded donation
        // (refund_amount below its amount) stays eligible so a later sweep can
        // top it up; only fully-settled rows are excluded. The exact settlement
        // test (refunded + retained fee >= amount) needs the JSON fee totals, so
        // it is applied in PHP below.
        $overdue = Donation::query()
            ->where('status', Donation::STATUS_COMPLETED)
            ->whereRaw('UPPER(currency) = ?', [SupportedCurrency::code()])
            ->where(function ($q) {
                $q->whereNull('refund_amount')
                    ->orWhereColumn('refund_amount', '<', 'amount');
            })
            ->where(function ($q) use ($cutoff) {
                $q->where('completed_at', '<=', $cutoff)
                    ->orWhere(fn ($q2) => $q2->whereNull('completed_at')
                        ->where('created_at', '<=', $cutoff));
            })
            ->orderBy('id')
            ->get()
            ->reject(fn (Donation $donation) => $this->isFullySettled($donation))
            ->values();

        $result = ['refunded' => 0, 'skipped' => 0, 'failed' => 0, 'amount' => 0.0];

        // Attribute payouts to donations once per formula (oldest-first), so the
        // per-share refund ceiling reflects what THIS donation was actually paid,
        // not the organization's pooled total. Built before the loop so the
        // sweep does not query per donation/share.
        $attribution = $this->payouts->fifoPaidAttribution(
            $overdue->pluck('donation_formula_id')->filter()->unique()->values()
        );

        foreach ($overdue as $donation) {
            $attributionForFormula = $attribution[(int) $donation->donation_formula_id] ?? [];

            if ($this->isFullyDistributed($donation, $attributionForFormula)) {
                $this->notifyDistributedOnce($donation);
                $result['skipped']++;

                continue;
            }

            $outcome = $this->refundOverdueDonation(
                $donation,
                $attributionForFormula
            );

            $result[$outcome['status']]++;
            $result['amount'] += $outcome['amount'];
        }

        $result['amount'] = round($result['amount'], 2);

        return $result;
    }

    /**
     * Refund one overdue donation's full refundable remainder across all shares.
     * The fee is apportioned per share, and shares already paid are excluded via
     * per-donation FIFO attribution.
     *
     * @param  array<string, array<int, float>>  $attributionByOrg  [organizationKey][donationId] => already paid, from fifoPaidAttribution()
     * @return array{status: 'refunded'|'skipped'|'failed', amount: float}
     */
    private function refundOverdueDonation(Donation $donation, array $attributionByOrg = []): array
    {
        $items = $this->snapshotItems($donation);

        if ($items === []) {
            return ['status' => 'skipped', 'amount' => 0.0];
        }

        $donationRemaining = round(max((float) $donation->amount - (float) ($donation->refund_amount ?? 0), 0.0), 2);

        if ($donationRemaining <= self::EPSILON) {
            return ['status' => 'skipped', 'amount' => 0.0];
        }

        $total = 0.0;
        $refunded = false;
        $failed = false;

        foreach ($items as $item) {
            $key = $item['key'];
            $percentage = (float) $item['percentage'];

            if ($percentage <= 0) {
                continue;
            }

            // Cap by the donation's refundable remainder and by what THIS
            // donation was not yet paid for, so a delivered share is not returned.
            $share = round((float) $donation->amount * ($percentage / 100), 2);
            $paidForThisDonation = round((float) ($attributionByOrg[$key][$donation->id] ?? 0.0), 2);
            // Also subtract prior refunds for this share, or a partially paid +
            // partially refunded donation would be refunded again by the sweep.
            $refundedForOrg = $this->settledForOrg($donation, $key);
            $unpaid = round(
                max($share - $paidForThisDonation - $refundedForOrg, 0.0),
                2
            );

            $outcome = $this->refundDonationShare(
                $donation,
                $key,
                $percentage,
                0,
                'deadline_exceeded',
                $unpaid,
            );

            if ($outcome['status'] === 'refunded') {
                $refunded = true;
            } elseif ($outcome['status'] === 'failed') {
                $failed = true;
            }

            $total = round($total + $outcome['amount'], 2);

            // Refresh the in-memory donation so the next share sees the
            // reduced remainder (refundDonationShare re-reads refund_amount
            // from the model instance it is handed).
            $donation = $donation->fresh() ?? $donation;
        }

        if ($total > self::EPSILON) {
            return ['status' => 'refunded', 'amount' => $total];
        }

        return ['status' => $failed ? 'failed' : 'skipped', 'amount' => 0.0];
    }

    /**
     * Whether every share of this donation was paid out (fully distributed),
     * with no refunded portion.
     *
     * @param  array<string, array<int, float>>  $attributionByOrg
     */
    private function isFullyDistributed(Donation $donation, array $attributionByOrg): bool
    {
        if ((float) ($donation->refund_amount ?? 0) > self::EPSILON) {
            return false;
        }

        $items = $this->snapshotItems($donation);
        if ($items === []) {
            return false;
        }

        $paid = 0.0;
        foreach ($items as $item) {
            $share = round((float) $donation->amount * ((float) $item['percentage'] / 100), 2);
            $paid += min($share, round((float) ($attributionByOrg[$item['key']][$donation->id] ?? 0.0), 2));
        }

        return $paid >= round((float) $donation->amount, 2) - self::EPSILON;
    }

    private function notifyDistributedOnce(Donation $donation): void
    {
        $meta = $donation->metadata ?? [];

        if (! empty($meta['distribution_notified_at'])) {
            return;
        }

        DonationNotifier::notifyDistributed($donation);

        $meta['distribution_notified_at'] = now()->toISOString();
        $donation->forceFill(['metadata' => $meta])->save();
    }

    /**
     * Whether the donation is fully settled: every cent is either refunded to
     * the donor or retained as a non-refundable fee. Mirrors the settlement
     * rule in refundDonationShare() so the sweep's candidate set matches what
     * that method would consider "nothing left to refund".
     */
    private function isFullySettled(Donation $donation): bool
    {
        $settled = 0.0;

        foreach ((array) ($donation->metadata['refunds'] ?? []) as $refund) {
            if (is_array($refund)) {
                $settled += (float) ($refund['amount'] ?? 0)
                    + (float) ($refund['fee_retained'] ?? 0);
            }
        }

        return $settled >= round((float) $donation->amount, 2) - self::EPSILON;
    }

    /**
     * The org allocation rows for a donation, from its frozen snapshot (falling
     * back to the live formula for legacy rows without one).
     *
     * @return array<int, array{key: string, percentage: float}>
     */
    private function snapshotItems(Donation $donation): array
    {
        $metadata = $donation->metadata ?? [];
        $snapshot = $metadata['formula_snapshot'] ?? null;

        if (! is_array($snapshot) || $snapshot === []) {
            $formula = DonationFormula::whereKey($donation->donation_formula_id)->first();
            $snapshot = $formula?->formula ?? [];
        }

        return collect($snapshot)
            ->filter(fn ($row) => is_array($row) && ! empty($row['organization']))
            ->map(fn ($row) => [
                'key' => OrganizationPayout::makeKey((string) $row['organization']),
                'name' => (string) $row['organization'],
                'percentage' => (float) ($row['percentage'] ?? 0),
            ])
            ->unique('key')
            ->values()
            ->all();
    }

    /**
     * Amount already settled to the donor for ONE org share (refunded amount +
     * retained fee), read from the donation's refund metadata. Mirrors
     * OrganizationPayoutService::netShareForOrg() so refund and balance math
     * subtract the same settled amount.
     */
    private function settledForOrg(Donation $donation, string $organizationKey): float
    {
        $key = OrganizationPayout::makeKey($organizationKey);
        $settled = 0.0;

        foreach ((array) ($donation->metadata['refunds'] ?? []) as $refund) {
            if (! is_array($refund) || ($refund['organization_key'] ?? null) !== $key) {
                continue;
            }

            $settled += (float) ($refund['amount'] ?? 0)
                + (float) ($refund['fee_retained'] ?? 0);
        }

        return round($settled, 2);
    }

    /**
     * Non-refundable gateway fee attributable to a share.
     *
     * Policy A: the platform never refunds the incoming processing fee the
     * gateway keeps. Use the provider-reported capture fee when present;
     * otherwise fall back to a conservative configured percent.
     */
    private function nonRefundableFeeForShare(Donation $donation, float $share): float
    {
        $amount = (float) $donation->amount;
        if ($amount <= self::EPSILON || $share <= self::EPSILON) {
            return 0.0;
        }

        $meta = $donation->metadata ?? [];
        $reportedFee = $meta['gateway_fee'] ?? null;
        $totalFee = is_numeric($reportedFee)
            ? (float) $reportedFee
            : round($amount * ((float) config('donations.refund_fee_fallback_percent', 2.9) / 100), 2);

        $totalFee = max(min($totalFee, $amount), 0.0);
        $portion = round($totalFee * ($share / $amount), 2);

        return min($portion, $share);
    }

    /**
     * How much of an organization's allocation is still unpaid.
     *
     * owed(whole formula allocation) − on-balance payouts. A single donation's
     * share is only a slice of that, so it is the ceiling for a batch refund.
     */
    private function unpaidPortion(int $formulaId, string $organizationKey): float
    {
        $owed = $this->payouts->allocationOwedFor($formulaId, $organizationKey);
        $paid = $this->payouts->paidFor($formulaId, $organizationKey);

        return round(max($owed - $paid, 0.0), 2);
    }

    private function recordLog(
        Donation $donation,
        string $reason,
        int $actorId,
        float $amount,
        string $status,
        ?string $error
    ): void {
        TransactionLog::record('donation.'.$status, [
            'actor_id' => $actorId ?: null,
            'actor_role' => $actorId ? 'Admin' : 'System',
            'subject_type' => Donation::class,
            'subject_id' => $donation->id,
            'message' => $status === 'refunded'
                ? sprintf('Refunded %.2f %s to %s', $amount, strtoupper((string) $donation->currency), $donation->donor_email)
                : sprintf('Refund attempt failed for donation %s', $donation->uuid),
            'after' => [
                'status' => $status === 'refunded' ? Donation::STATUS_REFUNDED : $donation->status,
                'refund_amount' => $amount,
            ],
            'meta' => [
                'reason' => $reason,
                'error' => $error,
                'payment_method' => $donation->payment_method,
            ],
        ]);
    }
}
