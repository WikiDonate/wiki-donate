<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Donation;
use App\Models\DonationFormula;
use App\Models\Organization;
use App\Models\OrganizationPayout;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\Payment\PaymentCredentials;
use App\Services\Payment\RefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DonationRefundTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private DonationFormula $formula;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'Admin']);

        $this->seedPayPalRegistryCredentials();

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');

        $article = Article::create([
            'title' => 'Refund Article',
            'slug' => 'refund-article-'.uniqid(),
        ]);

        $this->formula = DonationFormula::create([
            'article_id' => $article->id,
            'user_id' => $this->admin->id,
            'name' => 'Refund Formula',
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

    private function asAdmin(): self
    {
        $token = $this->admin->createToken('test')->plainTextToken;

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    /** Paypal donations need a capture id in metadata to be refundable. */
    private function completedDonation(float $amount, int $percentage = 100, string $captureId = 'CAP-1'): Donation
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
            'metadata' => [
                'source' => 'paypal',
                'payment_id' => $captureId,
                'gateway_fee' => 0,
                'formula_snapshot' => [
                    ['organization' => 'Refund Charity', 'organization_id' => null, 'percentage' => $percentage],
                ],
            ],
        ]);
    }

    /**
     * A donation whose frozen snapshot splits $amount between "Refund Charity"
     * ($percentage) and "Other Charity" (the remainder). Used to prove refunds
     * follow the snapshot for any percentage.
     */
    private function splitDonation(float $amount, int $percentage): Donation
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
            'metadata' => [
                'source' => 'paypal',
                'payment_id' => 'CAP-'.uniqid(),
                'gateway_fee' => 0,
                'formula_snapshot' => [
                    ['organization' => 'Refund Charity', 'organization_id' => null, 'percentage' => $percentage],
                    ['organization' => 'Other Charity', 'organization_id' => null, 'percentage' => 100 - $percentage],
                ],
            ],
        ]);
    }

    /** Record an on-balance payout that the refund flow must treat as paid. */
    private function recordPayout(float $amount, string $status = 'paid'): OrganizationPayout
    {
        return OrganizationPayout::create([
            'donation_formula_id' => $this->formula->id,
            'organization_name' => 'Refund Charity',
            'organization_key' => OrganizationPayout::makeKey('Refund Charity'),
            'amount' => $amount,
            'currency' => 'USD',
            'type' => 'partial',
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

    public function test_blocked_payout_refunds_unpaid_donors(): void
    {
        $this->fakeRefundSuccess();

        $donation = $this->completedDonation(100);

        // Unverified org => guard blocks the payout => donors are refunded.
        $organization = Organization::create([
            'name' => 'Refund Charity',
            'normalized_name' => Organization::normalizeName('Refund Charity'),
            'paypal_email' => 'finance@refund.example',
            'payout_status' => 'unverified',
        ]);

        $this->formula->update([
            'formula' => [
                ['organization' => 'Refund Charity', 'organization_id' => $organization->id, 'percentage' => 100],
            ],
        ]);

        $response = $this->asAdmin()->postJson('/api/v1/admin/payouts', [
            'donation_formula_id' => $this->formula->id,
            'organization_name' => 'Refund Charity',
            'amount' => 100,
            'currency' => 'usd',
        ]);

        $response->assertStatus(422);

        $donation->refresh();
        $this->assertSame(Donation::STATUS_REFUNDED, $donation->status);
        $this->assertNotNull($donation->refunded_at);
        $this->assertSame('REFUND-1', $donation->refund_reference);
        $this->assertSame('100.00', (string) $donation->refund_amount);

        $this->assertDatabaseHas('transaction_logs', [
            'event' => 'donation.refunded',
            'subject_type' => Donation::class,
            'subject_id' => $donation->id,
        ]);
    }

    public function test_refunds_multiple_donors_each_only_their_share(): void
    {
        $this->fakeRefundSuccess();

        $first = $this->completedDonation(100);
        $second = $this->completedDonation(50);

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

        $this->asAdmin()->postJson('/api/v1/admin/payouts', [
            'donation_formula_id' => $this->formula->id,
            'organization_name' => 'Refund Charity',
            'amount' => 100,
            'currency' => 'usd',
        ])->assertStatus(422);

        $this->assertSame(Donation::STATUS_REFUNDED, $first->refresh()->status);
        $this->assertSame(Donation::STATUS_REFUNDED, $second->refresh()->status);
        $this->assertSame('100.00', (string) $first->refund_amount);
        $this->assertSame('50.00', (string) $second->refund_amount);
    }

    public function test_partial_org_share_is_refunded_not_the_whole_donation(): void
    {
        $this->fakeRefundSuccess();

        // 50% to the blocked org, 50% to another org.
        $donation = $this->completedDonation(100, percentage: 50);

        $organization = Organization::create([
            'name' => 'Refund Charity',
            'normalized_name' => Organization::normalizeName('Refund Charity'),
            'payout_status' => 'unverified',
        ]);

        $this->formula->update([
            'formula' => [
                ['organization' => 'Refund Charity', 'organization_id' => $organization->id, 'percentage' => 50],
                ['organization' => 'Other Charity', 'organization_id' => null, 'percentage' => 50],
            ],
        ]);

        $this->asAdmin()->postJson('/api/v1/admin/payouts', [
            'donation_formula_id' => $this->formula->id,
            'organization_name' => 'Refund Charity',
            'amount' => 50,
            'currency' => 'usd',
        ])->assertStatus(422);

        $donation->refresh();
        // Only this org's 50% share is refunded; the other 50% is still owed
        // to Other Charity, so the donation must remain completed (not fully refunded).
        $this->assertSame('50.00', (string) $donation->refund_amount);
        $this->assertSame(Donation::STATUS_COMPLETED, $donation->status);
    }

    /**
     * The blocked-refund path must use the donation's frozen allocation, not
     * the formula as it looks today. Editing a 100% org down to 50% later must
     * not halve a donor's refund (the regression reported as "refunded 50%
     * instead of 100%").
     */
    public function test_blocked_refund_uses_donation_snapshot_not_the_live_formula(): void
    {
        $this->fakeRefundSuccess();

        // Collected while the org was 100% of the formula.
        $donation = $this->completedDonation(100);

        // Formula is edited afterwards to 50/50.
        $this->formula->update([
            'formula' => [
                ['organization' => 'Refund Charity', 'organization_id' => null, 'percentage' => 50],
                ['organization' => 'Other Charity', 'organization_id' => null, 'percentage' => 50],
            ],
        ]);

        $result = app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Refund Charity');

        $donation->refresh();
        $this->assertSame(1, $result['refunded']);
        $this->assertSame('100.00', (string) $donation->refund_amount);
        $this->assertSame(Donation::STATUS_REFUNDED, $donation->status);
    }

    /**
     * An organization removed from the live formula after the donation must
     * still be refunded from the donation's snapshot (previously it returned
     * zero because the live formula no longer had the row).
     */
    public function test_blocked_refund_still_refunds_an_org_removed_from_the_live_formula(): void
    {
        $this->fakeRefundSuccess();

        $donation = $this->completedDonation(100);

        $this->formula->update([
            'formula' => [
                ['organization' => 'Other Charity', 'organization_id' => null, 'percentage' => 100],
            ],
        ]);

        $result = app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Refund Charity');

        $donation->refresh();
        $this->assertSame(1, $result['refunded']);
        $this->assertSame('100.00', (string) $donation->refund_amount);
    }

    /**
     * Any snapshot percentage is honored — a later formula edit (higher or
     * lower) must never change the refund. Includes cases where the live
     * percentage is HIGHER than the snapshot, which the old live-formula code
     * would have over-refunded.
     */
    #[DataProvider('snapshotPercentageProvider')]
    public function test_blocked_refund_honors_any_snapshot_percentage(
        float $amount,
        int $snapshotPercentage,
        int $livePercentage,
        string $expectedRefund
    ): void {
        $this->fakeRefundSuccess();

        $donation = $this->splitDonation($amount, $snapshotPercentage);

        $this->formula->update([
            'formula' => [
                ['organization' => 'Refund Charity', 'organization_id' => null, 'percentage' => $livePercentage],
                ['organization' => 'Other Charity', 'organization_id' => null, 'percentage' => 100 - $livePercentage],
            ],
        ]);

        $result = app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Refund Charity');

        $donation->refresh();
        $this->assertSame(1, $result['refunded']);
        $this->assertSame($expectedRefund, (string) $donation->refund_amount);
    }

    /**
     * @return array<string, array{0: float, 1: int, 2: int, 3: string}>
     */
    public static function snapshotPercentageProvider(): array
    {
        return [
            '10% snapshot, live 90%' => [100.0, 10, 90, '10.00'],
            '25% snapshot, live 50%' => [100.0, 25, 50, '25.00'],
            '33% snapshot, live 100%' => [90.0, 33, 100, '29.70'],
            '50% snapshot, live 100%' => [100.0, 50, 100, '50.00'],
            '75% snapshot, live 25%' => [100.0, 75, 25, '75.00'],
            '90% snapshot, live 10%' => [100.0, 90, 10, '90.00'],
        ];
    }

    /**
     * If the organization was already partially paid, a later blocked refund
     * must return only the UNPAID remainder — never the already-delivered part.
     * 100 donation, 40 already paid -> 60 refunded.
     */
    public function test_blocked_refund_after_a_partial_payout_refunds_only_the_unpaid_remainder(): void
    {
        $this->fakeRefundSuccess();

        $donation = $this->completedDonation(100);
        $this->recordPayout(40);

        $result = app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Refund Charity');

        $donation->refresh();
        $this->assertSame(1, $result['refunded']);
        $this->assertSame('60.00', (string) $donation->refund_amount);
        // 60 of 100 returned: the donation is not fully refunded.
        $this->assertSame(Donation::STATUS_COMPLETED, $donation->status);
    }

    /** A fully-paid allocation has nothing left to refund. */
    public function test_blocked_refund_refunds_nothing_when_the_allocation_is_fully_paid(): void
    {
        $this->fakeRefundSuccess();

        $donation = $this->completedDonation(100);
        $this->recordPayout(100);

        $result = app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Refund Charity');

        $donation->refresh();
        $this->assertSame(0, $result['refunded']);
        $this->assertNull($donation->refund_amount);
        $this->assertSame(Donation::STATUS_COMPLETED, $donation->status);
    }

    /**
     * A pooled partial payout is attributed to the oldest donation first, so
     * only the donation(s) it did NOT fully cover are refunded.
     * Two 100 donations, 150 paid -> first is fully paid (refund 0), second
     * has 50 left (refund 50).
     */
    public function test_blocked_refund_attributes_a_partial_payout_to_the_oldest_donation_first(): void
    {
        $this->fakeRefundSuccess();

        $first = $this->completedDonation(100, 100, 'CAP-FIRST');
        $second = $this->completedDonation(100, 100, 'CAP-SECOND');
        $this->recordPayout(150);

        app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Refund Charity');

        $first->refresh();
        $second->refresh();

        $this->assertEquals(0.0, (float) ($first->refund_amount ?? 0));
        $this->assertSame('50.00', (string) $second->refund_amount);
    }

    /** Same rule for a split share: 50 owed, 20 paid -> 30 refunded. */
    public function test_blocked_refund_of_a_split_share_after_partial_payout_refunds_the_remainder(): void
    {
        $this->fakeRefundSuccess();

        $donation = $this->splitDonation(100, 50); // Refund Charity = 50
        $this->recordPayout(20);

        app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Refund Charity');

        $donation->refresh();
        $this->assertSame('30.00', (string) $donation->refund_amount);
    }

    /**
     * After a partial payout (40) and a blocked refund of the unpaid remainder
     * (60), the deadline sweep must NOT refund anything again: 40 delivered +
     * 60 refunded already equals the donation.
     */
    public function test_sweep_does_not_refund_again_after_a_partial_payout_and_partial_refund(): void
    {
        $this->fakeRefundSuccess();
        config(['donations.refund_after_days' => 7]);

        $donation = $this->completedDonation(100);
        $this->recordPayout(40);

        app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Refund Charity');
        $donation->refresh();
        $this->assertSame('60.00', (string) $donation->refund_amount);

        // Make it eligible for the deadline sweep.
        $donation->forceFill(['completed_at' => now()->subDays(30)])->save();

        app(RefundService::class)->sweepOverdueDonations(7);

        $donation->refresh();
        $this->assertSame('60.00', (string) $donation->refund_amount);
    }

    public function test_ambiguous_provider_error_leaves_donation_completed(): void
    {
        // Refund endpoint 500s: the donation must stay completed for a retry.
        Http::fake([
            '*/v1/oauth2/token' => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            '*/v2/payments/captures/*/refund' => Http::response(['error' => 'boom'], 500),
        ]);

        $donation = $this->completedDonation(100);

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

        $this->asAdmin()->postJson('/api/v1/admin/payouts', [
            'donation_formula_id' => $this->formula->id,
            'organization_name' => 'Refund Charity',
            'amount' => 100,
            'currency' => 'usd',
        ])->assertStatus(422);

        $donation->refresh();
        $this->assertSame(Donation::STATUS_COMPLETED, $donation->status);
        $this->assertNull($donation->refund_reference);
    }

    public function test_already_refunded_donation_is_not_refunded_twice(): void
    {
        $this->fakeRefundSuccess();

        $donation = $this->completedDonation(100);
        $donation->forceFill([
            'status' => Donation::STATUS_REFUNDED,
            'refunded_at' => now(),
            'refund_reference' => 'REFUND-EXISTING',
            'refund_amount' => 100,
        ])->save();

        $result = app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Refund Charity');

        $this->assertSame(0, $result['refunded']);
        $this->assertSame('REFUND-EXISTING', $donation->refresh()->refund_reference);
    }

    public function test_auto_refunds_can_be_disabled(): void
    {
        config(['donations.auto_refunds' => false]);

        $this->fakeRefundSuccess();

        $donation = $this->completedDonation(100);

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

        $this->asAdmin()->postJson('/api/v1/admin/payouts', [
            'donation_formula_id' => $this->formula->id,
            'organization_name' => 'Refund Charity',
            'amount' => 100,
            'currency' => 'usd',
        ])->assertStatus(422);

        $this->assertSame(Donation::STATUS_COMPLETED, $donation->refresh()->status);
    }

    public function test_donation_without_capture_reference_is_skipped(): void
    {
        $this->fakeRefundSuccess();

        $donation = Donation::create([
            'uuid' => (string) Str::uuid(),
            'donation_formula_id' => $this->formula->id,
            'payment_method' => 'paypal',
            'gateway_reference' => 'ORDER-LEGACY',
            'amount' => 100,
            'currency' => 'usd',
            'status' => 'completed',
            'metadata' => [
                'source' => 'legacy',
                'formula_snapshot' => [
                    ['organization' => 'Refund Charity', 'organization_id' => null, 'percentage' => 100],
                ],
            ],
        ]);

        $result = app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Refund Charity');

        $this->assertSame(0, $result['refunded']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(Donation::STATUS_COMPLETED, $donation->refresh()->status);
    }

    public function test_refund_is_capped_at_the_unpaid_balance_when_already_partly_paid(): void
    {
        $this->fakeRefundSuccess();

        $donation = $this->completedDonation(100);

        // A paid payout of 60 means only 40 of the 100 allocation is unpaid.
        OrganizationPayout::create([
            'donation_formula_id' => $this->formula->id,
            'organization_name' => 'Refund Charity',
            'organization_key' => OrganizationPayout::makeKey('Refund Charity'),
            'amount' => 60,
            'currency' => 'USD',
            'type' => 'partial',
            'status' => 'paid',
            'paid_at' => now(),
            'actor_id' => $this->admin->id,
        ]);

        $result = app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Refund Charity');

        $this->assertSame(1, $result['refunded']);
        $this->assertSame('40.00', (string) $donation->refresh()->refund_amount);
    }

    public function test_split_donation_refunds_each_org_share_fully_across_separate_triggers(): void
    {
        $this->fakeRefundSuccess();

        // $10 split 50/50 across two orgs — the exact reported case.
        $donation = Donation::create([
            'uuid' => (string) Str::uuid(),
            'donation_formula_id' => $this->formula->id,
            'payment_method' => 'paypal',
            'gateway_reference' => 'ORDER-SPLIT',
            'donor_email' => 'donor@example.com',
            'amount' => 10,
            'currency' => 'usd',
            'status' => 'completed',
            'metadata' => [
                'source' => 'paypal',
                'payment_id' => 'CAP-SPLIT',
                'gateway_fee' => 0,
                'formula_snapshot' => [
                    ['organization' => 'Org A', 'organization_id' => null, 'percentage' => 50],
                    ['organization' => 'Org B', 'organization_id' => null, 'percentage' => 50],
                ],
            ],
        ]);

        $orgA = Organization::create([
            'name' => 'Org A',
            'normalized_name' => Organization::normalizeName('Org A'),
            'payout_status' => 'unverified',
        ]);
        $orgB = Organization::create([
            'name' => 'Org B',
            'normalized_name' => Organization::normalizeName('Org B'),
            'payout_status' => 'unverified',
        ]);

        $this->formula->update([
            'formula' => [
                ['organization' => 'Org A', 'organization_id' => $orgA->id, 'percentage' => 50],
                ['organization' => 'Org B', 'organization_id' => $orgB->id, 'percentage' => 50],
            ],
        ]);

        // Block/refund Org A's share only -> $5 refunded, $5 still owed to Org B.
        $resultA = app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Org A');
        $this->assertSame(1, $resultA['refunded']);
        $donation->refresh();
        $this->assertSame('5.00', (string) $donation->refund_amount);
        $this->assertSame(Donation::STATUS_COMPLETED, $donation->status);

        // Block/refund Org B's share -> remaining $5 refunded, donation fully refunded.
        $resultB = app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Org B');
        $this->assertSame(1, $resultB['refunded']);
        $donation->refresh();
        $this->assertSame('10.00', (string) $donation->refund_amount);
        $this->assertSame(Donation::STATUS_REFUNDED, $donation->status);
    }

    /** Equal 50/50 slices must send distinct PayPal request ids (no dedupe). */
    public function test_equal_amount_split_refunds_send_distinct_paypal_request_ids(): void
    {
        Http::fake([
            '*/v1/oauth2/token' => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            '*/v2/payments/captures/*/refund' => Http::sequence()
                ->push([
                    'id' => 'REF-A',
                    'status' => 'COMPLETED',
                    'amount' => ['value' => '5.00', 'currency_code' => 'USD'],
                ])
                ->push([
                    'id' => 'REF-B',
                    'status' => 'COMPLETED',
                    'amount' => ['value' => '5.00', 'currency_code' => 'USD'],
                ]),
        ]);

        $donation = $this->splitDonation(10, 50);

        $this->formula->update([
            'formula' => [
                ['organization' => 'Refund Charity', 'organization_id' => null, 'percentage' => 50],
                ['organization' => 'Other Charity', 'organization_id' => null, 'percentage' => 50],
            ],
        ]);

        app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Refund Charity');
        app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Other Charity');

        $refundRequests = collect(Http::recorded())
            ->map(fn ($pair) => $pair[0])
            ->filter(fn ($request) => str_contains($request->url(), '/v2/payments/captures/')
                && str_ends_with($request->url(), '/refund'))
            ->values();

        $this->assertCount(2, $refundRequests);

        // Both slices are the same amount — the collision case.
        $this->assertSame('5.00', $refundRequests[0]['amount']['value']);
        $this->assertSame('5.00', $refundRequests[1]['amount']['value']);

        $requestIds = $refundRequests
            ->map(fn ($request) => $request->header('PayPal-Request-Id')[0] ?? null)
            ->values();

        $this->assertNotNull($requestIds[0]);
        $this->assertNotNull($requestIds[1]);
        $this->assertNotSame($requestIds[0], $requestIds[1]);
    }

    public function test_split_donation_fee_is_retained_per_share_so_admin_breaks_even(): void
    {
        $this->fakeRefundSuccess();

        // $10 split 50/50, $0.60 gateway fee. Refunding both shares must
        // return 9.40 to the donor total and retain the full 0.60 fee, so the
        // platform (received 9.40, refunded 9.40) never loses money.
        $donation = Donation::create([
            'uuid' => (string) Str::uuid(),
            'donation_formula_id' => $this->formula->id,
            'payment_method' => 'paypal',
            'gateway_reference' => 'ORDER-SPLIT-FEE',
            'donor_email' => 'donor@example.com',
            'amount' => 10,
            'currency' => 'usd',
            'status' => 'completed',
            'metadata' => [
                'source' => 'paypal',
                'payment_id' => 'CAP-SPLIT-FEE',
                'gateway_fee' => 0.60,
                'formula_snapshot' => [
                    ['organization' => 'Org A', 'organization_id' => null, 'percentage' => 50],
                    ['organization' => 'Org B', 'organization_id' => null, 'percentage' => 50],
                ],
            ],
        ]);

        $orgA = Organization::create([
            'name' => 'Org A',
            'normalized_name' => Organization::normalizeName('Org A'),
            'payout_status' => 'unverified',
        ]);
        $orgB = Organization::create([
            'name' => 'Org B',
            'normalized_name' => Organization::normalizeName('Org B'),
            'payout_status' => 'unverified',
        ]);

        $this->formula->update([
            'formula' => [
                ['organization' => 'Org A', 'organization_id' => $orgA->id, 'percentage' => 50],
                ['organization' => 'Org B', 'organization_id' => $orgB->id, 'percentage' => 50],
            ],
        ]);

        app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Org A');
        app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Org B');

        $donation->refresh();
        $refunds = collect($donation->metadata['refunds'] ?? []);
        $totalFeeRetained = round($refunds->sum(fn ($r) => (float) ($r['fee_retained'] ?? 0)), 2);

        $this->assertSame('9.40', (string) $donation->refund_amount);
        $this->assertSame(0.60, $totalFeeRetained);
        $this->assertSame(Donation::STATUS_REFUNDED, $donation->status);
        // Refunded (9.40) + fee retained (0.60) === donation (10.00): no loss.
        $this->assertSame(
            round((float) $donation->amount, 2),
            round((float) $donation->refund_amount + $totalFeeRetained, 2)
        );
    }

    public function test_refund_uses_fallback_percent_when_provider_fee_missing(): void
    {
        $this->fakeRefundSuccess();

        // No `gateway_fee` in metadata (legacy / non-PayPal capture): the
        // conservative fallback percent (2.9%) is retained instead.
        $donation = Donation::create([
            'uuid' => (string) Str::uuid(),
            'donation_formula_id' => $this->formula->id,
            'payment_method' => 'paypal',
            'gateway_reference' => 'ORDER-NOFEE',
            'donor_email' => 'donor@example.com',
            'amount' => 100,
            'currency' => 'usd',
            'status' => 'completed',
            'metadata' => [
                'source' => 'paypal',
                'payment_id' => 'CAP-NOFEE',
                'formula_snapshot' => [
                    ['organization' => 'Refund Charity', 'organization_id' => null, 'percentage' => 100],
                ],
            ],
        ]);

        $result = app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Refund Charity');

        $this->assertSame(1, $result['refunded']);
        $donation->refresh();
        // $100 - 2.9% ($2.90) fee = $97.10 refunded.
        $this->assertSame('97.10', (string) $donation->refund_amount);
        $this->assertSame(2.90, (float) ($donation->metadata['refunds'][0]['fee_retained'] ?? 0));
        $this->assertSame(Donation::STATUS_REFUNDED, $donation->status);
    }

    public function test_sweep_refunds_a_multi_org_overdue_donation_across_all_shares(): void
    {
        $this->fakeRefundSuccess();
        config(['donations.refund_after_days' => 7]);

        // The reported bug: a $100 overdue donation split 10/90. One org was
        // already paid out (unpaid budget $0), the other is still owed. The
        // sweep must refund the donation's full net (not just the first org's
        // slice it happened to process) — otherwise the donor loses the 90%.
        $donation = Donation::create([
            'uuid' => (string) Str::uuid(),
            'donation_formula_id' => $this->formula->id,
            'payment_method' => 'paypal',
            'gateway_reference' => 'ORDER-59',
            'donor_email' => 'donor@example.com',
            'amount' => 100,
            'currency' => 'usd',
            'status' => 'completed',
            'completed_at' => now()->subDays(30),
            'metadata' => [
                'source' => 'paypal',
                'payment_id' => 'CAP-59',
                'gateway_fee' => 3.98,
                'formula_snapshot' => [
                    ['organization' => 'Paid Org', 'organization_id' => null, 'percentage' => 10],
                    ['organization' => 'Unpaid Org', 'organization_id' => null, 'percentage' => 90],
                ],
            ],
        ]);

        // "Paid Org" already received its $10 share, so it has no unpaid budget.
        OrganizationPayout::create([
            'donation_formula_id' => $this->formula->id,
            'organization_name' => 'Paid Org',
            'organization_key' => OrganizationPayout::makeKey('Paid Org'),
            'amount' => 10,
            'currency' => 'USD',
            'type' => 'full',
            'status' => 'paid',
            'paid_at' => now(),
            'actor_id' => $this->admin->id,
        ]);

        $result = app(RefundService::class)->sweepOverdueDonations(7);

        $donation->refresh();
        // Only the genuinely unpaid 90% share is refundable ($90 − $3.58 of
        // its proportional fee = $86.42). The paid 10% share was already
        // delivered to its org and must NOT be refunded — the old code did
        // exactly that (refunded the paid org's $9.60 slice and stopped,
        // leaving the donor's real $86.42 stranded).
        $this->assertSame(1, $result['refunded']);
        $this->assertSame('86.42', (string) $donation->refund_amount);
        $this->assertSame(Donation::STATUS_COMPLETED, $donation->status);

        $refunds = collect($donation->metadata['refunds'] ?? []);
        $this->assertSame(['Unpaid Org'], $refunds->pluck('organization_key')->map(
            fn ($k) => OrganizationPayout::makeKey('Unpaid Org') === $k ? 'Unpaid Org' : $k
        )->all());
    }

    public function test_sweep_tops_up_a_partially_refunded_donation(): void
    {
        $this->fakeRefundSuccess();
        config(['donations.refund_after_days' => 7]);

        // A donation that was partially refunded earlier (say an org share was
        // blocked) but is NOT fully settled must stay eligible for a later sweep
        // — the old `refund_reference IS NULL` guard permanently excluded it.
        $donation = Donation::create([
            'uuid' => (string) Str::uuid(),
            'donation_formula_id' => $this->formula->id,
            'payment_method' => 'paypal',
            'gateway_reference' => 'ORDER-TOPFUP',
            'donor_email' => 'donor@example.com',
            'amount' => 100,
            'currency' => 'usd',
            'status' => 'completed',
            'completed_at' => now()->subDays(30),
            'refund_amount' => 65,
            'refund_reference' => 'REFUND-EARLIER',
            'metadata' => [
                'source' => 'paypal',
                'payment_id' => 'CAP-TOPUP',
                'gateway_fee' => 0,
                'formula_snapshot' => [
                    ['organization' => 'Refund Charity', 'organization_id' => null, 'percentage' => 100],
                ],
                'refunds' => [
                    ['amount' => 65.0, 'fee_retained' => 0.0, 'organization_key' => 'refund_charity', 'reason' => 'earlier'],
                ],
            ],
        ]);

        $result = app(RefundService::class)->sweepOverdueDonations(7);

        $this->assertSame(1, $result['refunded']);
        $donation->refresh();
        // Topped up from 65 to the full 100 (the remaining 35 refunded).
        $this->assertSame('100.00', (string) $donation->refund_amount);
        $this->assertSame(Donation::STATUS_REFUNDED, $donation->status);
    }

    public function test_sweep_skips_a_fully_settled_donation(): void
    {
        $this->fakeRefundSuccess();
        config(['donations.refund_after_days' => 7]);

        // Fully settled by an earlier refund + retained fee: amount 100 = 96.02
        // refunded + 3.98 fee. Must not be touched again.
        Donation::create([
            'uuid' => (string) Str::uuid(),
            'donation_formula_id' => $this->formula->id,
            'payment_method' => 'paypal',
            'gateway_reference' => 'ORDER-SETTLED',
            'donor_email' => 'donor@example.com',
            'amount' => 100,
            'currency' => 'usd',
            'status' => 'completed',
            'completed_at' => now()->subDays(30),
            'refund_amount' => 96.02,
            'refund_reference' => 'REFUND-DONE',
            'metadata' => [
                'source' => 'paypal',
                'payment_id' => 'CAP-SETTLED',
                'gateway_fee' => 3.98,
                'formula_snapshot' => [
                    ['organization' => 'Refund Charity', 'organization_id' => null, 'percentage' => 100],
                ],
                'refunds' => [
                    ['amount' => 96.02, 'fee_retained' => 3.98, 'organization_key' => 'refund_charity', 'reason' => 'done'],
                ],
            ],
        ]);

        $result = app(RefundService::class)->sweepOverdueDonations(7);

        $this->assertSame(0, $result['refunded']);
        $this->assertSame(0, $result['failed']);
    }

    public function test_policy_a_caps_refund_by_non_refundable_gateway_fee(): void
    {
        $this->fakeRefundSuccess();

        $donation = Donation::create([
            'uuid' => (string) Str::uuid(),
            'donation_formula_id' => $this->formula->id,
            'payment_method' => 'paypal',
            'gateway_reference' => 'ORDER-FEE',
            'donor_email' => 'donor@example.com',
            'amount' => 10,
            'currency' => 'usd',
            'status' => 'completed',
            'metadata' => [
                'source' => 'paypal',
                'payment_id' => 'CAP-FEE',
                'gateway_fee' => 0.60,
                'formula_snapshot' => [
                    ['organization' => 'Refund Charity', 'organization_id' => null, 'percentage' => 100],
                ],
            ],
        ]);

        $result = app(RefundService::class)->refundBlockedAllocation($this->formula->id, 'Refund Charity');

        $this->assertSame(1, $result['refunded']);
        $donation->refresh();
        // $10 share - $0.60 non-refundable gateway fee = $9.40 refunded to donor.
        $this->assertSame('9.40', (string) $donation->refund_amount);
        $this->assertSame(Donation::STATUS_REFUNDED, $donation->status);
        $this->assertSame(0.60, (float) ($donation->metadata['refunds'][0]['fee_retained'] ?? 0));
    }
}
