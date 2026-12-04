<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Donation;
use App\Models\DonationFormula;
use App\Models\OrganizationPayout;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ledger\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TransactionLedgerTest extends TestCase
{
    use RefreshDatabase;

    private DonationFormula $formula;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $article = Article::create([
            'title' => 'Ledger Article',
            'slug' => 'ledger-article-'.uniqid(),
        ]);

        $this->formula = DonationFormula::create([
            'article_id' => $article->id,
            'user_id' => $user->id,
            'name' => 'Ledger Formula',
            'formula' => [
                ['organization' => 'Ledger Charity', 'organization_id' => null, 'percentage' => 100],
            ],
        ]);
    }

    private function completedDonation(float $amount): Donation
    {
        return Donation::create([
            'uuid' => (string) Str::uuid(),
            'donation_formula_id' => $this->formula->id,
            'payment_method' => 'paypal',
            'gateway_reference' => 'ORDER-'.uniqid(),
            'donor_email' => 'donor@example.com',
            'donor_name' => 'Ledger Donor',
            'amount' => $amount,
            'currency' => 'usd',
            'status' => 'completed',
            'completed_at' => now(),
            'metadata' => ['payment_id' => 'CAP-'.uniqid()],
        ]);
    }

    public function test_donation_posts_a_settled_income_row(): void
    {
        $donation = $this->completedDonation(100);

        app(LedgerService::class)->recordDonation($donation);

        $row = Transaction::where('type', Transaction::TYPE_DONATION)
            ->where('donation_id', $donation->id)
            ->first();

        $this->assertNotNull($row);
        $this->assertSame(Transaction::DIRECTION_IN, $row->direction);
        $this->assertSame(Transaction::STATUS_SETTLED, $row->status);
        $this->assertEquals(100.0, (float) $row->amount);
    }

    public function test_recording_a_donation_twice_posts_once(): void
    {
        $donation = $this->completedDonation(100);

        app(LedgerService::class)->recordDonation($donation);
        app(LedgerService::class)->recordDonation($donation);

        $this->assertSame(
            1,
            Transaction::where('type', Transaction::TYPE_DONATION)
                ->where('donation_id', $donation->id)
                ->count()
        );
    }

    public function test_refund_posts_offsetting_row_and_reverses_original(): void
    {
        $donation = $this->completedDonation(100);
        $ledger = app(LedgerService::class);
        $ledger->recordDonation($donation);

        $donation->forceFill([
            'status' => Donation::STATUS_REFUNDED,
            'refund_amount' => 100,
            'refunded_at' => now(),
        ])->save();

        $ledger->recordRefund($donation, 100.0, 'payout_blocked');

        $refund = Transaction::where('type', Transaction::TYPE_REFUND)
            ->where('donation_id', $donation->id)
            ->first();

        $this->assertNotNull($refund);
        $this->assertSame(Transaction::DIRECTION_OUT, $refund->direction);
        $this->assertEquals(100.0, (float) $refund->amount);

        // The original donation row is marked reversed, never deleted.
        $original = Transaction::where('type', Transaction::TYPE_DONATION)
            ->where('donation_id', $donation->id)
            ->first();
        $this->assertSame(Transaction::STATUS_REVERSED, $original->status);
        $this->assertSame($original->id, $refund->reverses_transaction_id);
    }

    public function test_a_second_refund_slice_to_the_same_org_posts_a_second_row(): void
    {
        $donation = $this->completedDonation(100);
        $ledger = app(LedgerService::class);
        $ledger->recordDonation($donation);

        // Same donation + same organization, two distinct provider refs: the
        // second (top-up) slice must post its own row, not be swallowed by the
        // old per-(donation, org) dedupe.
        $ledger->recordRefund($donation, 65.0, 'deadline_exceeded', 0, 'ledger charity', 'REFUND-A');
        $ledger->recordRefund($donation, 35.0, 'deadline_exceeded', 0, 'ledger charity', 'REFUND-B');

        $rows = Transaction::where('type', Transaction::TYPE_REFUND)
            ->where('donation_id', $donation->id)
            ->get();

        $this->assertCount(2, $rows);
        $this->assertEquals(100.0, (float) $rows->sum('amount'));
    }

    public function test_a_retried_refund_with_the_same_reference_posts_once(): void
    {
        $donation = $this->completedDonation(100);
        $ledger = app(LedgerService::class);
        $ledger->recordDonation($donation);

        $ledger->recordRefund($donation, 65.0, 'deadline_exceeded', 0, 'ledger charity', 'REFUND-A');
        $ledger->recordRefund($donation, 65.0, 'deadline_exceeded', 0, 'ledger charity', 'REFUND-A');

        $this->assertSame(
            1,
            Transaction::where('type', Transaction::TYPE_REFUND)
                ->where('donation_id', $donation->id)
                ->count()
        );
    }

    public function test_ledger_rows_are_append_only(): void
    {
        $donation = $this->completedDonation(100);
        app(LedgerService::class)->recordDonation($donation);

        $row = Transaction::where('type', Transaction::TYPE_DONATION)->first();

        $this->expectException(\RuntimeException::class);
        $row->amount = 999;
        $row->save();
    }

    public function test_payout_posts_expense_row(): void
    {
        $payout = OrganizationPayout::create([
            'donation_formula_id' => $this->formula->id,
            'organization_name' => 'Ledger Charity',
            'organization_key' => OrganizationPayout::makeKey('Ledger Charity'),
            'amount' => 60,
            'currency' => 'USD',
            'type' => 'full',
            'status' => 'paid',
            'paid_at' => now(),
            'actor_id' => 1,
        ]);

        app(LedgerService::class)->recordPayout($payout);

        $row = Transaction::where('type', Transaction::TYPE_PAYOUT)
            ->where('organization_payout_id', $payout->id)
            ->first();

        $this->assertNotNull($row);
        $this->assertSame(Transaction::DIRECTION_OUT, $row->direction);
        $this->assertEquals(60.0, (float) $row->amount);
    }
}
