<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Backfill the transactions ledger from existing money rows.
     *
     * Idempotent: rows are keyed by (type, donation_id) / (type,
     * organization_payout_id) and inserted only when missing, so re-running
     * never double-posts. Refunded donations get a refund row AND have their
     * donation row recorded as `reversed`.
     */
    public function up(): void
    {
        if (! Schema::hasTable('transactions')) {
            return;
        }

        $now = now()->toDateTimeString();

        DB::table('donations')
            ->whereIn('status', ['completed', 'refunded'])
            ->orderBy('id')
            ->chunk(200, function ($donations) use ($now) {
                $rows = [];

                foreach ($donations as $d) {
                    if ($this->alreadyExists('donation', (int) $d->id)) {
                        continue;
                    }

                    $rows[] = [
                        'uuid' => (string) Str::uuid(),
                        'type' => 'donation',
                        'direction' => 'in',
                        'amount' => $d->amount,
                        'currency' => strtoupper((string) $d->currency),
                        'status' => $d->status === 'refunded' ? 'reversed' : 'settled',
                        'donation_id' => $d->id,
                        'donation_formula_id' => $d->donation_formula_id,
                        'user_id' => $d->user_id,
                        'donor_name' => $d->donor_name,
                        'donor_email' => $d->donor_email,
                        'occurred_at' => $d->completed_at ?? $d->created_at ?? $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($rows !== []) {
                    DB::table('transactions')->insert($rows);
                }
            });

        // Refund rows for donations that already carry a refund.
        DB::table('donations')
            ->where('status', 'refunded')
            ->orderBy('id')
            ->chunk(200, function ($donations) use ($now) {
                $rows = [];

                foreach ($donations as $d) {
                    if ($this->alreadyExists('refund', (int) $d->id)) {
                        continue;
                    }

                    $originalId = DB::table('transactions')
                        ->where('type', 'donation')
                        ->where('donation_id', $d->id)
                        ->value('id');

                    $rows[] = [
                        'uuid' => (string) Str::uuid(),
                        'type' => 'refund',
                        'direction' => 'out',
                        'amount' => $d->refund_amount ?? $d->amount,
                        'currency' => strtoupper((string) $d->currency),
                        'status' => 'settled',
                        'donation_id' => $d->id,
                        'donation_formula_id' => $d->donation_formula_id,
                        'donor_name' => $d->donor_name,
                        'donor_email' => $d->donor_email,
                        'reason' => null,
                        'reverses_transaction_id' => $originalId,
                        'actor_role' => 'System',
                        'occurred_at' => $d->refunded_at ?? $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($rows !== []) {
                    DB::table('transactions')->insert($rows);
                }
            });

        // Payout rows (money out). Reversed payouts get their row marked
        // reversed and may also carry an offsetting IN row.
        DB::table('organization_payouts')
            ->whereIn('status', ['paid', 'pending', 'reversed'])
            ->orderBy('id')
            ->chunk(200, function ($payouts) use ($now) {
                $rows = [];

                foreach ($payouts as $p) {
                    if ($this->alreadyExists('payout', null, (int) $p->id)) {
                        continue;
                    }

                    $rows[] = [
                        'uuid' => (string) Str::uuid(),
                        'type' => 'payout',
                        'direction' => 'out',
                        'amount' => $p->amount,
                        'currency' => strtoupper((string) $p->currency),
                        'status' => $p->status === 'reversed' ? 'reversed' : 'settled',
                        'organization_payout_id' => $p->id,
                        'donation_formula_id' => $p->donation_formula_id,
                        'organization_key' => $p->organization_key,
                        'organization_name' => $p->organization_name,
                        'actor_id' => $p->actor_id,
                        'actor_role' => 'Admin',
                        'occurred_at' => $p->paid_at ?? $p->submitted_at ?? $p->created_at ?? $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($rows !== []) {
                    DB::table('transactions')->insert($rows);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasTable('transactions')) {
            DB::table('transactions')->truncate();
        }
    }

    private function alreadyExists(string $type, ?int $donationId = null, ?int $payoutId = null): bool
    {
        $query = DB::table('transactions')->where('type', $type);

        if ($donationId !== null) {
            $query->where('donation_id', $donationId);
        }

        if ($payoutId !== null) {
            $query->where('organization_payout_id', $payoutId);
        }

        return $query->exists();
    }
};
