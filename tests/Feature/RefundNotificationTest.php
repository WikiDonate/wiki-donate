<?php

namespace Tests\Feature;

use App\Mail\DonationRefundedAdminMail;
use App\Mail\DonationRefundedUserMail;
use App\Models\Article;
use App\Models\Donation;
use App\Models\DonationFormula;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\Payment\PaymentCredentials;
use App\Services\Payment\RefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RefundNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private DonationFormula $formula;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();

        Role::firstOrCreate(['name' => 'Admin']);
        $this->seedPayPalRegistryCredentials();

        $this->admin = User::factory()->create(['email' => 'admin@example.com']);
        $this->admin->assignRole('Admin');

        $article = Article::create([
            'title' => 'Refund Notify Article',
            'slug' => 'refund-notify-'.uniqid(),
        ]);

        $this->formula = DonationFormula::create([
            'article_id' => $article->id,
            'user_id' => $this->admin->id,
            'name' => 'Refund Notify Formula',
            'formula' => [
                ['organization' => 'Refund Charity', 'organization_id' => null, 'percentage' => 100],
            ],
        ]);
    }

    private function seedPayPalRegistryCredentials(): void
    {
        PaymentMethod::query()
            ->where('code', PaymentMethod::CODE_PAYPAL)
            ->firstOrFail()
            ->forceFill([
                'credentials' => [
                    'client_id' => 'fake-client-id',
                    'client_secret' => 'fake-client-secret',
                ],
            ])
            ->save();

        app(PaymentCredentials::class)->flush();
    }

    private function fakeRefundSuccess(): void
    {
        $refundCount = 0;

        Http::fake([
            '*/v1/oauth2/token' => Http::response([
                'access_token' => 'fake-token',
                'expires_in' => 3600,
                'token_type' => 'Bearer',
            ]),
            '*/v2/payments/captures/*/refund' => function () use (&$refundCount) {
                $refundCount++;

                return Http::response([
                    'id' => 'REFUND-'.$refundCount,
                    'status' => 'COMPLETED',
                    'amount' => ['value' => '100.00', 'currency_code' => 'USD'],
                ]);
            },
        ]);
    }

    private function completedDonation(float $amount, ?User $donor = null, int $percentage = 100): Donation
    {
        return Donation::create([
            'donation_formula_id' => $this->formula->id,
            'user_id' => $donor?->id,
            'payment_method' => 'paypal',
            'gateway_reference' => 'ORDER-'.uniqid(),
            'donor_email' => $donor?->email ?: 'donor@example.com',
            'amount' => $amount,
            'currency' => 'usd',
            'status' => 'completed',
            'metadata' => [
                'source' => 'paypal',
                'payment_id' => 'CAP-'.uniqid(),
                'gateway_fee' => 0,
                'formula_snapshot' => [
                    ['organization' => 'Refund Charity', 'organization_id' => null, 'percentage' => $percentage],
                ],
            ],
        ]);
    }

    private function triggerBlockedPayout(float $amount): void
    {
        $organization = Organization::create([
            'name' => 'Refund Charity',
            'normalized_name' => Organization::normalizeName('Refund Charity'),
            'payout_status' => 'unverified',
        ]);

        $this->formula->update([
            'formula' => [
                ['organization' => 'Refund Charity', 'organization_id' => $organization->id, 'percentage' => 100],
            ],
        ]);

        $token = $this->admin->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/admin/payouts', [
                'donation_formula_id' => $this->formula->id,
                'organization_name' => 'Refund Charity',
                'amount' => $amount,
                'currency' => 'usd',
            ])
            ->assertStatus(422);
    }

    public function test_blocked_refund_notifies_donor_and_admin(): void
    {
        $donor = User::factory()->create(['email' => 'donor@example.com']);
        $donation = $this->completedDonation(50, $donor);
        $this->fakeRefundSuccess();

        $this->triggerBlockedPayout(50);

        $donation->refresh();
        $this->assertSame(Donation::STATUS_REFUNDED, $donation->status);

        Mail::assertQueued(DonationRefundedUserMail::class, function (DonationRefundedUserMail $mail) use ($donor, $donation) {
            return $mail->hasTo($donor->email)
                && $mail->donation->is($donation)
                && (float) $mail->refundAmount === 50.0
                && $mail->organizationName === 'Refund Charity'
                && $mail->organizationUnverified === true;
        });

        Mail::assertQueued(DonationRefundedAdminMail::class, function (DonationRefundedAdminMail $mail) use ($donation) {
            return $mail->hasTo('admin@example.com')
                && $mail->donation->is($donation)
                && (float) $mail->refundAmount === 50.0;
        });
    }

    public function test_repeating_refund_does_not_resend_notification(): void
    {
        $donor = User::factory()->create(['email' => 'donor@example.com']);
        $this->completedDonation(50, $donor);
        $this->fakeRefundSuccess();

        $this->triggerBlockedPayout(50);

        app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Refund Charity');

        Mail::assertQueuedTimes(DonationRefundedUserMail::class, 1);
        Mail::assertQueuedTimes(DonationRefundedAdminMail::class, 1);
    }

    public function test_partial_refund_notifies_with_partial_donation_status(): void
    {
        $donor = User::factory()->create(['email' => 'donor@example.com']);
        $donation = $this->completedDonation(100, $donor, percentage: 50);
        $this->fakeRefundSuccess();

        $result = app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Refund Charity');
        $donation->refresh();

        $this->assertSame(1, $result['refunded']);
        $this->assertSame(50.0, $result['amount']);
        $this->assertSame(Donation::STATUS_COMPLETED, $donation->status);

        Mail::assertQueued(DonationRefundedUserMail::class, function (DonationRefundedUserMail $mail) use ($donor) {
            return $mail->hasTo($donor->email)
                && (float) $mail->refundAmount === 50.0
                && $mail->donation->status === Donation::STATUS_COMPLETED;
        });
    }
}
