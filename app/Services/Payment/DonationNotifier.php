<?php

namespace App\Services\Payment;

use App\Mail\DonationCompletedAdminMail;
use App\Mail\DonationCompletedUserMail;
use App\Models\Donation;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/**
 * Email the donor and admins when a donation completes.
 *
 * Never throws: mail failures must not break or roll back donation recording.
 */
class DonationNotifier
{
    public static function notifyCompleted(Donation $donation): void
    {
        $donation->loadMissing(['user', 'formula.article']);

        $donorEmail = $donation->user?->email ?: $donation->donor_email;

        if ($donorEmail) {
            try {
                Mail::mailer('failover')
                    ->to($donorEmail)
                    ->queue(new DonationCompletedUserMail($donation));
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
                Mail::mailer('failover')
                    ->to($admin->email)
                    ->queue(new DonationCompletedAdminMail($donation));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
