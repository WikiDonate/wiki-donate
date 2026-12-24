<?php

namespace Tests\Feature;

use App\Mail\DonationCompletedAdminMail;
use App\Mail\DonationCompletedUserMail;
use App\Models\Article;
use App\Models\Donation;
use App\Models\DonationFormula;
use App\Models\User;
use App\Services\Payment\DonationNotifier;
use App\Services\Payment\PayPalClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DonationNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();

        Role::firstOrCreate(['name' => 'Admin']);
    }

    private function mockPayPalClient(): void
    {
        $mock = Mockery::mock(PayPalClient::class);
        $mock->shouldReceive('getAccessToken')->andReturn('test-access-token');
        $mock->shouldReceive('createOrder')->andReturn([
            'id' => 'PAYPAL_ORDER_NOTIFY',
            'status' => 'CREATED',
            'links' => [['rel' => 'approve', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=NOTIFY']],
        ]);
        $mock->shouldReceive('captureOrder')->andReturn([
            'id' => 'PAYPAL_ORDER_NOTIFY',
            'status' => 'COMPLETED',
            'purchase_units' => [[
                'payments' => [
                    'captures' => [[
                        'id' => 'CAPTURE_NOTIFY',
                        'amount' => ['currency_code' => 'USD', 'value' => '25.00'],
                        'create_time' => '2026-12-15T10:00:00Z',
                    ]],
                ],
            ]],
            'payer' => [
                'payer_id' => 'PAYER_NOTIFY',
                'email_address' => 'donor@example.com',
                'name' => ['given_name' => 'Donor', 'surname' => 'User'],
            ],
        ]);

        $this->app->instance(PayPalClient::class, $mock);
    }

    private function formula(User $user): DonationFormula
    {
        $article = Article::create(['slug' => 'notify-article-'.uniqid(), 'title' => 'Notify Article']);

        return DonationFormula::create([
            'article_id' => $article->id,
            'user_id' => $user->id,
            'name' => 'Notify Formula',
            'formula' => [['organization' => 'Notify Org', 'percentage' => 100]],
        ]);
    }

    private function captureDonation(User $donor, DonationFormula $formula): void
    {
        $token = $donor->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/payment/paypal/create-order', [
                'amount' => 25.00,
                'currency' => 'USD',
                'donor_name' => 'Donor User',
                'donor_email' => $donor->email,
                'formula_id' => $formula->id,
            ])
            ->assertOk();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/payment/paypal/capture-order', ['order_id' => 'PAYPAL_ORDER_NOTIFY'])
            ->assertOk();
    }

    public function test_completed_donation_emails_donor_and_admins(): void
    {
        $donor = User::factory()->create(['email' => 'donor@example.com']);
        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $admin->assignRole('Admin');
        $formula = $this->formula($donor);
        $this->mockPayPalClient();

        $this->captureDonation($donor, $formula);

        $donation = Donation::where('gateway_reference', 'PAYPAL_ORDER_NOTIFY')->firstOrFail();

        Mail::assertQueued(DonationCompletedUserMail::class, function (DonationCompletedUserMail $mail) use ($donor, $donation) {
            return $mail->hasTo($donor->email) && $mail->donation->is($donation);
        });

        Mail::assertQueued(DonationCompletedAdminMail::class, function (DonationCompletedAdminMail $mail) use ($admin, $donation) {
            return $mail->hasTo($admin->email) && $mail->donation->is($donation);
        });
    }

    public function test_duplicate_capture_does_not_queue_duplicate_emails(): void
    {
        $donor = User::factory()->create(['email' => 'donor@example.com']);
        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $admin->assignRole('Admin');
        $formula = $this->formula($donor);
        $this->mockPayPalClient();

        $this->captureDonation($donor, $formula);
        $this->captureDonation($donor, $formula);

        Mail::assertQueuedTimes(DonationCompletedUserMail::class, 1);
        Mail::assertQueuedTimes(DonationCompletedAdminMail::class, 1);
    }

    public function test_guest_donation_emails_donor_email_from_pending_order(): void
    {
        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $admin->assignRole('Admin');
        $formula = $this->formula($admin);

        $donation = Donation::create([
            'payment_method' => 'paypal',
            'gateway_reference' => 'GUEST_ORDER',
            'user_id' => null,
            'donation_formula_id' => $formula->id,
            'donor_name' => 'Guest Donor',
            'donor_email' => 'guest@example.com',
            'amount' => 15,
            'currency' => 'USD',
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        DonationNotifier::notifyCompleted($donation);

        Mail::assertQueued(DonationCompletedUserMail::class, function (DonationCompletedUserMail $mail) {
            return $mail->hasTo('guest@example.com');
        });
        Mail::assertQueued(DonationCompletedAdminMail::class, function (DonationCompletedAdminMail $mail) use ($admin) {
            return $mail->hasTo($admin->email);
        });
    }

    public function test_admin_who_is_the_donor_receives_only_the_donor_email(): void
    {
        $adminDonor = User::factory()->create(['email' => 'admin-donor@example.com']);
        $adminDonor->assignRole('Admin');
        $formula = $this->formula($adminDonor);

        $donation = Donation::create([
            'payment_method' => 'stripe',
            'gateway_reference' => 'ADMIN_DONOR_SESSION',
            'user_id' => $adminDonor->id,
            'donation_formula_id' => $formula->id,
            'donor_email' => $adminDonor->email,
            'amount' => 30,
            'currency' => 'USD',
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        DonationNotifier::notifyCompleted($donation);

        Mail::assertQueuedTimes(DonationCompletedUserMail::class, 1);
        Mail::assertQueuedTimes(DonationCompletedAdminMail::class, 0);
    }
}
