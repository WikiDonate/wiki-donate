<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Donation;
use App\Models\DonationFormula;
use App\Models\OrganizationPayout;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\Payment\PaymentCredentials;
use App\Services\Payment\RefundService;
use App\Services\Payout\OrganizationPayoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class DonationDeadlineRefundTest extends TestCase
{
    use RefreshDatabase;

    private DonationFormula $formula;

    protected function setUp(): void
    {
        parent::setUp();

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

        $user = User::factory()->create();
        $article = Article::create([
            'title' => 'Deadline Article',
            'slug' => 'deadline-article-'.uniqid(),
        ]);

        $this->formula = DonationFormula::create([
            'article_id' => $article->id,
            'user_id' => $user->id,
            'name' => 'Deadline Formula',
            'formula' => [
                ['organization' => 'Deadline Charity', 'organization_id' => null, 'percentage' => 100],
            ],
        ]);
    }

    private function completedDonation(float $amount, int $daysAgo): Donation
    {
        return Donation::create([
            'uuid' => (string) Str::uuid(),
            'donation_formula_id' => $this->formula->id,
            'payment_method' => 'paypal',
            'gateway_reference' => 'ORDER-'.uniqid(),
            'donor_email' => 'donor@example.com',
            'amount' => $amount,
            'currency' => 'usd',
            'status' => 'completed',
            'completed_at' => now()->subDays($daysAgo),
            'metadata' => [
                'source' => 'paypal',
                'payment_id' => 'CAP-'.uniqid(),
                'formula_snapshot' => [
                    ['organization' => 'Deadline Charity', 'organization_id' => null, 'percentage' => 100],
                ],
            ],
        ]);
    }

    private function fakeRefundSuccess(): void
    {
        Http::fake([
            '*/v1/oauth2/token' => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            '*/v2/payments/captures/*/refund' => Http::response([
                'id' => 'REFUND-1',
                'status' => 'COMPLETED',
                'amount' => ['value' => '100.00', 'currency_code' => 'USD'],
            ]),
        ]);
    }

    public function test_donation_past_the_deadline_is_refunded(): void
    {
        $this->fakeRefundSuccess();

        $old = $this->completedDonation(100, daysAgo: 31);

        $result = app(RefundService::class)->sweepOverdueDonations(30);

        $this->assertSame(1, $result['refunded']);
        $this->assertSame(Donation::STATUS_REFUNDED, $old->refresh()->status);
        $this->assertNotNull($old->refund_reference);
    }

    public function test_donation_within_the_deadline_is_not_refunded(): void
    {
        $this->fakeRefundSuccess();

        $recent = $this->completedDonation(100, daysAgo: 5);

        $result = app(RefundService::class)->sweepOverdueDonations(30);

        $this->assertSame(0, $result['refunded']);
        $this->assertSame(Donation::STATUS_COMPLETED, $recent->refresh()->status);
    }

    public function test_donation_within_the_deadline_but_already_paid_is_not_refunded(): void
    {
        $this->fakeRefundSuccess();

        $old = $this->completedDonation(100, daysAgo: 31);

        // Allocation fully paid out => nothing unpaid => no refund even though
        // the donation is past the deadline.
        OrganizationPayout::create([
            'donation_formula_id' => $this->formula->id,
            'organization_name' => 'Deadline Charity',
            'organization_key' => OrganizationPayout::makeKey('Deadline Charity'),
            'amount' => 100,
            'currency' => 'USD',
            'type' => 'full',
            'status' => 'paid',
            'paid_at' => now(),
            'actor_id' => 1,
        ]);

        $result = app(RefundService::class)->sweepOverdueDonations(30);

        $this->assertSame(0, $result['refunded']);
        $this->assertSame(Donation::STATUS_COMPLETED, $old->refresh()->status);
    }

    public function test_disabled_when_deadline_not_configured(): void
    {
        $this->fakeRefundSuccess();

        $old = $this->completedDonation(100, daysAgo: 31);

        config(['donations.refund_after_days' => null]);

        $result = app(RefundService::class)->sweepOverdueDonations();

        $this->assertSame(0, $result['refunded']);
        $this->assertSame(Donation::STATUS_COMPLETED, $old->refresh()->status);
    }

    public function test_overdue_donation_refunded_by_command(): void
    {
        $this->fakeRefundSuccess();

        $old = $this->completedDonation(100, daysAgo: 31);

        $this->artisan('donations:refund-overdue', ['--days' => 30])
            ->assertExitCode(0);

        $this->assertSame(Donation::STATUS_REFUNDED, $old->refresh()->status);
    }

    public function test_command_is_a_noop_when_deadline_missing(): void
    {
        config(['donations.refund_after_days' => null]);

        $old = $this->completedDonation(100, daysAgo: 31);

        $this->artisan('donations:refund-overdue')->assertExitCode(0);

        $this->assertSame(Donation::STATUS_COMPLETED, $old->refresh()->status);
    }

    public function test_refunded_share_is_no_longer_payable(): void
    {
        $this->fakeRefundSuccess();

        $old = $this->completedDonation(100, daysAgo: 31);

        app(RefundService::class)->sweepOverdueDonations(30);
        $this->assertSame(Donation::STATUS_REFUNDED, $old->refresh()->status);

        // The refunded donation left `completed`, so nothing is owed to the
        // organization any more — a payout can no longer consume it.
        $payouts = app(OrganizationPayoutService::class);
        $this->assertSame(0.0, $payouts->allocationOwedFor($this->formula->id, 'Deadline Charity'));
    }
}
