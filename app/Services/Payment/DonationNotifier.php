<?php

namespace App\Services\Payment;

use App\Mail\DonationCompletedAdminMail;
use App\Mail\DonationCompletedUserMail;
use App\Mail\DonationRefundedAdminMail;
use App\Mail\DonationRefundedUserMail;
use App\Models\Donation;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Mail;

/**
 * Email the donor and admins when a donation completes or is refunded.
 *
 * Never throws: mail failures must not break or roll back donation recording.
 */
class DonationNotifier
{
    public static function notifyCompleted(Donation $donation): void
    {
        self::deliver(
            $donation,
            fn (Donation $d) => new DonationCompletedUserMail($d),
            fn (Donation $d) => new DonationCompletedAdminMail($d),
        );
    }

    public static function notifyRefunded(Donation $donation, float $refundAmount, string $refundReason): void
    {
        self::deliver(
            $donation,
            fn (Donation $d) => new DonationRefundedUserMail($d, $refundAmount, $refundReason),
            fn (Donation $d) => new DonationRefundedAdminMail($d, $refundAmount, $refundReason),
        );
    }

    /**
     * @param  Closure(Donation): object  $userMail
     * @param  Closure(Donation): object  $adminMail
     */
    private static function deliver(Donation $donation, Closure $userMail, Closure $adminMail): void
    {
        $donation->loadMissing(['user', 'formula.article']);

        $donorEmail = $donation->user?->email ?: $donation->donor_email;

        if ($donorEmail) {
            try {
                Mail::to($donorEmail)->queue($userMail($donation));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        try {
            $admins = User::role('Admin')->whereNotNull('email')->get();
        } catch (\Throwable $e) {
            report($e);
            $admins = collect();
        }

        foreach ($admins as $admin) {
            if (! $admin->email || ($donorEmail && strcasecmp($admin->email, $donorEmail) === 0)) {
                continue;
            }

            try {
                Mail::to($admin->email)->queue($adminMail($donation));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
