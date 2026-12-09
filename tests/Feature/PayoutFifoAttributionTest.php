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
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PayoutFifoAttributionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private DonationFormula $formula;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'Admin']);

        PaymentMethod::query()
            ->where('code', PaymentMethod::CODE_PAYPAL)
            ->firstOrFail()
            ->forceFill(['credentials' => ['client_id' => 'id', 'client_secret' => 'secret']])
            ->save();
        app(PaymentCredentials::class)->flush();

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');

        $article = Article::create(['title' => 'FIFO Article', 'slug' => 'fifo-article-'.uniqid()]);

        $this->formula = DonationFormula::create([
            'article_id' => $article->id,
            'user_id' => $this->admin->id,
            'name' => 'FIFO Formula',
            'formula' => [
                ['organization' => 'Red Cross', 'organization_id' => null, 'percentage' => 10],
                ['organization' => 'Custom Org', 'organization_id' => null, 'percentage' => 90],
            ],
        ]);
    }

    private function donation(float $amount, array $split, ?string $completedAt = null, float $fee = 0): Donation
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
            'completed_at' => $completedAt ? now()->parse($completedAt) : now(),
            'metadata' => [
                'source' => 'paypal',
                'payment_id' => 'CAP-'.uniqid(),
                'gateway_fee' => $fee,
                'formula_snapshot' => $split,
            ],
        ]);
    }

    private function payout(string $org, float $amount, string $status = 'paid'): OrganizationPayout
    {
        return OrganizationPayout::create([
            'donation_formula_id' => $this->formula->id,
            'organization_name' => $org,
            'organization_key' => OrganizationPayout::makeKey($org),
            'amount' => $amount,
            'currency' => 'USD',
            'type' => 'full',
            'status' => $status,
            'paid_at' => $status === 'paid' ? now() : null,
            'actor_id' => $this->admin->id,
        ]);
    }

    private function fakeRefundSuccess(): void
    {
        // Fresh refund id per call; a fixed id looks like a retry.
        $refundCount = 0;

        Http::fake([
            '*/v1/oauth2/token' => Http::response([
                'access_token' => 'fake-token', 'expires_in' => 3600, 'token_type' => 'Bearer',
            ]),
            '*/v2/payments/captures/*/refund' => function () use (&$refundCount) {
                $refundCount++;

                return Http::response([
                    'id' => 'REFUND-'.$refundCount, 'status' => 'COMPLETED',
                    'amount' => ['value' => '100.00', 'currency_code' => 'USD'],
                ]);
            },
        ]);
    }

    private function attribution(): array
    {
        return app(OrganizationPayoutService::class)->fifoPaidAttribution([$this->formula->id]);
    }

    public function test_a_payout_covers_the_oldest_donation_first(): void
    {
        $first = $this->donation(100, [['organization' => 'Red Cross', 'organization_id' => null, 'percentage' => 100]]);
        $second = $this->donation(100, [['organization' => 'Red Cross', 'organization_id' => null, 'percentage' => 100]]);

        $this->payout('Red Cross', 100);

        $map = $this->attribution()[$this->formula->id]['red_cross'];

        $this->assertSame(100.0, $map[$first->id]);
        $this->assertSame(0.0, $map[$second->id] ?? 0.0);
    }

    public function test_a_partial_payout_spills_onto_the_next_donation(): void
    {
        $first = $this->donation(100, [['organization' => 'Red Cross', 'organization_id' => null, 'percentage' => 100]]);
        $second = $this->donation(100, [['organization' => 'Red Cross', 'organization_id' => null, 'percentage' => 100]]);

        $this->payout('Red Cross', 150);

        $map = $this->attribution()[$this->formula->id]['red_cross'];

        $this->assertSame(100.0, $map[$first->id]);
        $this->assertSame(50.0, $map[$second->id]);
    }

    public function test_pending_payout_counts_but_failed_and_reversed_do_not(): void
    {
        $donation = $this->donation(100, [['organization' => 'Red Cross', 'organization_id' => null, 'percentage' => 100]]);

        $this->payout('Red Cross', 30, 'pending');
        $this->payout('Red Cross', 30, 'failed');
        $this->payout('Red Cross', 30, 'reversed');

        $map = $this->attribution()[$this->formula->id]['red_cross'];

        $this->assertSame(30.0, $map[$donation->id]);
    }

    public function test_fifo_orders_by_created_at_not_completed_at(): void
    {
        // Inserted first, but its completed_at is backdated to be the NEWEST.
        // FIFO must still treat it as the oldest by true insertion (created_at),
        // so a payout lands here — not on the row created later.
        $createdFirst = $this->donation(100, [['organization' => 'Red Cross', 'organization_id' => null, 'percentage' => 100]], '2026-12-31 10:00:00');
        $createdSecond = $this->donation(100, [['organization' => 'Red Cross', 'organization_id' => null, 'percentage' => 100]], '2026-01-01 10:00:00');

        $this->payout('Red Cross', 100);

        $map = $this->attribution()[$this->formula->id]['red_cross'];

        $this->assertSame(100.0, $map[$createdFirst->id]);
        $this->assertSame(0.0, $map[$createdSecond->id] ?? 0.0);
    }

    public function test_refunded_share_is_not_counted_as_owed_or_attributed(): void
    {
        $donation = $this->donation(100, [['organization' => 'Red Cross', 'organization_id' => null, 'percentage' => 100]]);
        $donation->forceFill([
            'metadata' => [
                ...$donation->metadata,
                'refunds' => [[
                    'amount' => 50.0, 'fee_retained' => 0.0,
                    'organization_key' => 'red_cross', 'reason' => 'test',
                ]],
            ],
        ])->save();

        $this->payout('Red Cross', 100);

        $map = $this->attribution()[$this->formula->id]['red_cross'];

        // Only the still-owed 50 can be attributed; the refunded 50 is gone.
        $this->assertSame(50.0, $map[$donation->id]);
    }

    /**
     * The reported bug: an organization (Red Cross) was paid via unrelated older
     * donations. A brand-new donation's Red Cross share must still be refundable
     * because Red Cross was never paid for THAT donation.
     */
    public function test_sweep_refunds_new_donation_share_even_when_the_org_was_paid_for_older_ones(): void
    {
        $this->fakeRefundSuccess();
        config(['donations.refund_after_days' => 7]);

        // Older donations that Red Cross was actually paid against.
        $this->donation(350, [['organization' => 'Red Cross', 'organization_id' => null, 'percentage' => 100]], '2026-09-01 10:00:00');
        $this->payout('Red Cross', 350);

        // The new donation ($100, 10% Red Cross / 90% Custom Org), overdue.
        $new = $this->donation(
            100,
            [
                ['organization' => 'Red Cross', 'organization_id' => null, 'percentage' => 10],
                ['organization' => 'Custom Org', 'organization_id' => null, 'percentage' => 90],
            ],
            '2026-11-01 10:00:00',
            3.98,
        );

        // FIFO: Red Cross's 350 payout was fully consumed by the OLD donation,
        // so none of the new donation's 10% is attributed to it.
        $map = $this->attribution()[$this->formula->id];
        $this->assertSame(0.0, $map['red_cross'][$new->id] ?? 0.0);

        $result = app(RefundService::class)->sweepOverdueDonations(7);

        $new->refresh();

        // New donation refunds BOTH shares: Red Cross 10% ($10 − $0.40 fee) and
        // Custom Org 90% ($90 − $3.58 fee) = $96.02. Before the fix the pooled
        // balance made Red Cross look fully paid and stranded its $9.60 share.
        $this->assertSame(1, $result['refunded']);
        $this->assertSame('96.02', (string) $new->refund_amount);
        $this->assertSame(Donation::STATUS_REFUNDED, $new->status);

        $orgs = collect($new->metadata['refunds'])->pluck('organization_key')->sort()->values()->all();
        $this->assertSame(['custom_org', 'red_cross'], $orgs);
    }

    public function test_overpay_guard_still_uses_the_pooled_balance(): void
    {
        // Pooled surface must be unchanged: paying up to the pooled balance is
        // still allowed even though FIFO may attribute a given donation 0.
        $this->donation(100, [['organization' => 'Red Cross', 'organization_id' => null, 'percentage' => 100]], '2026-09-01 10:00:00');
        $this->donation(100, [['organization' => 'Red Cross', 'organization_id' => null, 'percentage' => 100]], '2026-09-02 10:00:00');

        $service = app(OrganizationPayoutService::class);

        $this->payout('Red Cross', 100);

        // Pooled: owed 200, paid 100 -> balance 100.
        $this->assertSame(200.0, $service->allocationOwedFor($this->formula->id, 'Red Cross'));
        $this->assertSame(100.0, $service->paidFor($this->formula->id, 'Red Cross'));
    }
}
