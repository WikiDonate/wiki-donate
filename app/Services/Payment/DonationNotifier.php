<?php

namespace App\Services\Payment;

use App\Mail\DonationCompletedAdminMail;
use App\Mail\DonationCompletedUserMail;
use App\Mail\DonationDistributedMail;
use App\Mail\DonationRefundedAdminMail;
use App\Mail\DonationRefundedUserMail;
use App\Mail\FormulaCreatedMail;
use App\Mail\FormulaCreatorDonationMail;
use App\Models\Donation;
use App\Models\DonationFormula;
use App\Models\Notification;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Mail;

/**
 * Email notifications around the donation lifecycle.
 *
 * Never throws: mail failures must not break or roll back money operations.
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

        self::notifyFormulaCreator($donation);
    }

    public static function notifyRefunded(
        Donation $donation,
        float $refundAmount,
        string $refundReason,
        ?string $organizationName = null,
        bool $organizationUnverified = false,
    ): void {
        self::deliver(
            $donation,
            fn (Donation $d) => new DonationRefundedUserMail(
                $d,
                $refundAmount,
                $refundReason,
                $organizationName,
                $organizationUnverified,
            ),
            fn (Donation $d) => new DonationRefundedAdminMail($d, $refundAmount, $refundReason),
        );
    }

    public static function notifyFormulaCreated(DonationFormula $formula): void
    {
        try {
            $formula->loadMissing(['user', 'article']);
            $user = $formula->user;

            if (! $user || ! $user->email) {
                return;
            }

            Mail::to($user->email)->queue(new FormulaCreatedMail($formula));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function notifyDistributed(Donation $donation): void
    {
        try {
            $donation->loadMissing(['user', 'formula.article']);
            $donorEmail = $donation->user?->email ?: $donation->donor_email;

            if (! $donorEmail) {
                return;
            }

            Mail::to($donorEmail)->queue(new DonationDistributedMail($donation));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  Closure(Donation): object  $userMail
     * @param  Closure(Donation): object  $adminMail
     */
    private static function deliver(Donation $donation, Closure $userMail, Closure $adminMail): void
    {
        $donation->loadMissing(['user', 'formula.article', 'formula.user']);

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

    private static function notifyFormulaCreator(Donation $donation): void
    {
        $donation->loadMissing('formula.user');

        $creator = $donation->formula?->user;

        if (! $creator || ! $creator->email) {
            return;
        }

        $donorEmail = $donation->user?->email ?: $donation->donor_email;

        // "Someone else": skip when the formula creator donated themselves.
        if ($donation->user_id && (int) $donation->user_id === (int) $creator->id) {
            return;
        }
        if ($donorEmail && strcasecmp($creator->email, $donorEmail) === 0) {
            return;
        }

        $pref = Notification::where('user_id', $creator->id)->value('formula_donations');
        if ($pref !== null && (int) $pref === 0) {
            return;
        }

        try {
            Mail::to($creator->email)->queue(new FormulaCreatorDonationMail($donation));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
