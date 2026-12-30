<?php

namespace App\Http\Controllers\v1;

use App\Http\Controllers\Controller;
use App\Models\Donation;
use App\Models\PaymentWebhookEvent;
use App\Models\TransactionLog;
use App\Services\Ledger\LedgerService;
use App\Services\Payment\DonationNotifier;
use App\Services\Payment\PaymentCredentials;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Stripe;
use Stripe\Webhook;

class StripeWebhookController extends Controller
{
    public function __construct(private PaymentCredentials $credentials)
    {
        Stripe::setApiKey($this->credentials->get('stripe', 'secret_key'));
    }

    /**
     * Handle incoming Stripe webhook events.
     */
    public function handleWebhook(Request $request)
    {
        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');
        $webhookSecret = $this->credentials->get('stripe', 'webhook_secret');

        $decoded = json_decode($payload, true);
        $decoded = is_array($decoded) ? $decoded : [];

        // Claim the delivery before verification so a forged/replayed request
        // is still recorded. The unique (provider, event_id) key is the
        // idempotency lock — Stripe's event id lives in the body.
        $record = PaymentWebhookEvent::begin('stripe', $decoded, $request->headers->all(), $payload);

        if ($record?->isFinal()) {
            Log::info('Stripe webhook already processed', ['event_id' => $record->event_id]);

            return response()->json(['success' => true, 'message' => 'Event already processed']);
        }

        if (! $webhookSecret) {
            // Deployment/config problem, not a client error: answer 503 so
            // Stripe retries later instead of treating the event as delivered,
            // and never reveal which secret is missing to the caller.
            Log::critical('Stripe webhook secret is not configured — rejecting event.', [
                'event_id' => $request->header('Stripe-Event-Id'),
            ]);

            // Ignored, not failed: nothing was wrong with the delivery and it
            // will be retried once the secret exists.
            $record?->markIgnored('Stripe webhook secret is not configured', Response::HTTP_SERVICE_UNAVAILABLE);

            return response()->json([
                'success' => false,
                'message' => 'Webhook temporarily unavailable',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        try {
            $event = Webhook::constructEvent(
                $payload,
                $sigHeader,
                $webhookSecret
            );
        } catch (SignatureVerificationException $e) {
            Log::error('Stripe webhook signature verification failed: '.$e->getMessage());

            $record?->markSignature(false);
            $record?->markFailed('Signature verification failed', Response::HTTP_UNAUTHORIZED);

            return response()->json([
                'success' => false,
                'message' => 'Invalid signature',
            ], Response::HTTP_UNAUTHORIZED);
        } catch (\UnexpectedValueException $e) {
            Log::error('Stripe webhook invalid payload: '.$e->getMessage());

            $record?->markSignature(false);
            $record?->markFailed('Invalid payload', Response::HTTP_BAD_REQUEST);

            return response()->json([
                'success' => false,
                'message' => 'Invalid payload',
            ], Response::HTTP_BAD_REQUEST);
        }

        $record?->markSignature(true);

        // Log the event for debugging
        Log::info('Stripe webhook received', [
            'type' => $event->type,
            'id' => $event->id,
        ]);

        // Handle the event
        try {
            match ($event->type) {
                'checkout.session.completed' => $this->handleCheckoutSessionCompleted($event),
                'checkout.session.expired' => $this->handleCheckoutSessionExpired($event),
                'payment_intent.succeeded' => $this->handlePaymentIntentSucceeded($event),
                'payment_intent.payment_failed' => $this->handlePaymentIntentFailed($event),
                default => Log::info('Unhandled Stripe webhook event: '.$event->type),
            };
        } catch (\Exception $e) {
            Log::error('Error processing Stripe webhook: '.$e->getMessage(), [
                'event_type' => $event->type,
                'event_id' => $event->id,
            ]);

            $record?->markFailed($e::class.': '.$e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);

            return response()->json([
                'success' => false,
                'message' => 'Error processing webhook',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        [$relatedType, $relatedId] = $this->relatedFromEvent($event);
        $record?->markProcessed(Response::HTTP_OK, $relatedType, $relatedId);

        return response()->json([
            'success' => true,
            'message' => 'Webhook processed',
        ]);
    }

    /**
     * Best-effort link from a Stripe event to the ledger row it touched.
     *
     * Runs after the handler, so it only records what actually exists; never
     * throws (a failed lookup must not fail an already-applied event).
     *
     * @return array{0: ?string, 1: ?int}
     */
    protected function relatedFromEvent($event): array
    {
        try {
            if (str_starts_with((string) $event->type, 'checkout.session.')) {
                $sessionId = $event->data->object->id ?? null;

                $donation = $sessionId ? Donation::gateway('stripe', $sessionId)->first() : null;

                return $donation ? [Donation::class, $donation->id] : [null, null];
            }
        } catch (\Throwable $e) {
            Log::warning('Stripe webhook: could not resolve related row', [
                'event_type' => $event->type ?? null,
                'error' => $e->getMessage(),
            ]);
        }

        return [null, null];
    }

    /**
     * Handle checkout.session.completed event.
     */
    protected function handleCheckoutSessionCompleted($event): void
    {
        $session = $event->data->object;

        $userId = $session->metadata->user_id ?? null;

        // Normalize null values that may come through as empty strings or "null" strings
        $userId = $userId && $userId !== '' && $userId !== 'null' ? $userId : null;
        $amount = ($session->amount_total ?? 0) / 100;
        $currency = $session->currency ?? 'usd';
        $paymentIntentId = $session->payment_intent ?? null;
        $customerId = $session->customer ?? null;

        // Look for existing donation by session ID
        $donation = Donation::gateway('stripe', $session->id)->first();
        $isNewCompletion = false;

        if (! $donation) {
            // Build metadata from session metadata
            $sessionMetadata = $session->metadata ?? [];
            $metaFormula = null;
            $metaDetails = null;

            // Extract formula from session metadata (stored as JSON string by Stripe)
            if (isset($sessionMetadata->formula)) {
                $metaFormula = json_decode($sessionMetadata->formula, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $metaFormula = $sessionMetadata->formula; // store as-is if not valid JSON
                }
            }

            // Extract details from session metadata
            if (isset($sessionMetadata->details)) {
                $metaDetails = $sessionMetadata->details;
            }

            // Create new donation record
            $donation = Donation::create([
                'payment_method' => 'stripe',
                'gateway_reference' => $session->id,
                'user_id' => $userId,
                'donor_name' => $session->customer_details?->name,
                'donor_email' => $session->customer_details?->email ?? $session->customer_email ?? null,
                'amount' => $amount,
                'currency' => $currency,
                'status' => 'completed',
                'completed_at' => now(),
                'metadata' => [
                    'session_id' => $session->id,
                    'payment_intent_id' => $paymentIntentId,
                    'payment_status' => $session->payment_status ?? null,
                    'source' => $sessionMetadata->source ?? 'wikidonate',
                    'formula' => $metaFormula,
                    'details' => $metaDetails,
                    'formula_snapshot' => is_array($metaFormula) ? $metaFormula : null,
                    'formula_id' => isset($sessionMetadata->formula_id) ? $sessionMetadata->formula_id : null,
                    'formula_uuid' => isset($sessionMetadata->formula_uuid) ? $sessionMetadata->formula_uuid : null,
                ],
            ]);
            $isNewCompletion = true;
        } else {
            // Duplicate delivery path: the donation already exists. Only the
            // payment status is refreshed; metadata (including the formula
            // snapshot) is intentionally left untouched so a re-delivery can
            // never overwrite the snapshot frozen at the original completion.
            $isNewCompletion = ! $donation->isCompleted();
            $donation->update([
                'status' => 'completed',
                'completed_at' => $donation->completed_at ?? now(),
                'metadata' => array_merge($donation->metadata ?? [], [
                    'payment_intent_id' => $paymentIntentId,
                    'payment_status' => $session->payment_status ?? null,
                ]),
            ]);
        }

        Cache::store('file')->forget('dashboard');

        // Report-friendly income transaction: single log for financial reports.
        TransactionLog::record('donation.completed', [
            'subject_type' => Donation::class,
            'subject_id' => $donation->id,
            'message' => sprintf(
                'Donation of %.2f %s received via Stripe (%s)',
                $donation->amount,
                strtoupper($donation->currency),
                $session->id
            ),
            'after' => [
                'donation_id' => $donation->id,
                'amount' => (float) $donation->amount,
                'currency' => strtoupper($donation->currency ?? 'usd'),
                'provider' => 'stripe',
                'session_id' => $session->id,
                'status' => 'completed',
            ],
            'meta' => ['payment_method' => 'stripe'],
        ]);

        app(LedgerService::class)->recordDonation($donation);

        if ($isNewCompletion) {
            DonationNotifier::notifyCompleted($donation);
        }

        Log::info('Donation recorded from checkout session', [
            'donation_id' => $donation->id,
            'session_id' => $session->id,
            'amount' => $donation->amount,
        ]);
    }

    /**
     * Handle checkout.session.expired event.
     */
    protected function handleCheckoutSessionExpired($event): void
    {
        $session = $event->data->object;

        $donation = Donation::gateway('stripe', $session->id)->first();

        if ($donation) {
            $donation->update(['status' => 'expired']);

            Log::info('Donation marked as expired', [
                'donation_id' => $donation->id,
                'session_id' => $session->id,
            ]);
        }
    }

    /**
     * Handle payment_intent.succeeded event.
     */
    protected function handlePaymentIntentSucceeded($event): void
    {
        $paymentIntent = $event->data->object;

        Log::info('Payment intent succeeded', [
            'payment_intent_id' => $paymentIntent->id,
            'amount' => $paymentIntent->amount / 100,
        ]);
    }

    /**
     * Handle payment_intent.payment_failed event.
     */
    protected function handlePaymentIntentFailed($event): void
    {
        $paymentIntent = $event->data->object;

        // Find donation by payment intent ID if we have one. Phase 3 stores the
        // intent id in metadata (the dedicated column was dropped), so match on
        // the JSON key instead.
        $donation = Donation::where('metadata->payment_intent_id', $paymentIntent->id)->first();

        if ($donation) {
            $donation->update(['status' => 'failed']);

            Log::info('Donation marked as failed', [
                'donation_id' => $donation->id,
                'payment_intent_id' => $paymentIntent->id,
            ]);
        }

        Log::error('Payment intent failed', [
            'payment_intent_id' => $paymentIntent->id,
            'error' => $paymentIntent->last_payment_error->message ?? 'Unknown error',
        ]);
    }
}
