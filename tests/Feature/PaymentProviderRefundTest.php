<?php

namespace Tests\Feature;

use App\Models\PaymentMethod;
use App\Services\Payment\PaymentCredentials;
use App\Services\Payment\Providers\PayPalProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentProviderRefundTest extends TestCase
{
    use RefreshDatabase;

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
    }

    public function test_paypal_refund_targets_the_capture_endpoint(): void
    {
        Http::fake([
            '*/v1/oauth2/token' => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            '*/v2/payments/captures/CAP-123/refund' => Http::response([
                'id' => 'REF-123',
                'status' => 'COMPLETED',
                'amount' => ['value' => '25.00', 'currency_code' => 'USD'],
            ]),
        ]);

        $result = app(PayPalProvider::class)->refund('CAP-123', 25.00, 'USD');

        $this->assertSame('REF-123', $result['reference']);
        $this->assertSame('COMPLETED', $result['status']);
        $this->assertSame(25.0, $result['amount']);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/v2/payments/captures/CAP-123/refund')
                && $request['amount']['value'] === '25.00'
                && $request['amount']['currency_code'] === 'USD';
        });
    }

    public function test_paypal_refund_uses_the_callers_idempotency_key(): void
    {
        Http::fake([
            '*/v1/oauth2/token' => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            '*/v2/payments/captures/CAP-123/refund' => Http::response([
                'id' => 'REF-123',
                'status' => 'COMPLETED',
                'amount' => ['value' => '25.00', 'currency_code' => 'USD'],
            ]),
        ]);

        app(PayPalProvider::class)->refund('CAP-123', 25.00, 'USD', 'refund_custom_key_123');

        Http::assertSent(fn ($request) => str_contains($request->url(), '/v2/payments/captures/CAP-123/refund')
            && in_array('refund_custom_key_123', $request->header('PayPal-Request-Id'), true));
    }

    public function test_paypal_full_refund_sends_no_amount_block(): void
    {
        Http::fake([
            '*/v1/oauth2/token' => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            '*/v2/payments/captures/CAP-999/refund' => Http::response([
                'id' => 'REF-999',
                'status' => 'COMPLETED',
                'amount' => ['value' => '100.00', 'currency_code' => 'USD'],
            ]),
        ]);

        app(PayPalProvider::class)->refund('CAP-999');

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/v2/payments/captures/CAP-999/refund')
                && ! isset($request['amount']);
        });
    }
}
