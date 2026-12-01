<?php

namespace App\Console\Commands;

use App\Services\Payment\RefundService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Refund donations whose organization share is still unpaid after the
 * admin-configured deadline.
 *
 * The deadline (config donations.refund_after_days / DONATION_REFUND_AFTER_DAYS)
 * is measured per donation from its completion time. Only the still-unpaid
 * portion of each donation's organization share is refunded; a refunded share
 * leaves the payout balance, so the organization can no longer be paid for it.
 */
class RefundOverdueDonations extends Command
{
    protected $signature = 'donations:refund-overdue
        {--days= : Override the configured deadline (days) for this run}';

    protected $description = 'Refund donations whose organization share is still unpaid after the refund deadline';

    public function handle(RefundService $refunds): int
    {
        $days = $this->option('days') !== null
            ? (int) $this->option('days')
            : (int) config('donations.refund_after_days');

        if ($days <= 0) {
            $this->warn('Deadline refunds are disabled (donations.refund_after_days is not a positive number).');

            return self::SUCCESS;
        }

        try {
            $result = $refunds->sweepOverdueDonations($days);
        } catch (Throwable $e) {
            $this->error('Deadline refund sweep failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Deadline %d day(s): refunded %d, skipped %d, failed %d (%.2f USD).',
            $days,
            $result['refunded'],
            $result['skipped'],
            $result['failed'],
            $result['amount']
        ));

        return self::SUCCESS;
    }
}
