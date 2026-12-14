<?php

namespace App\Http\Controllers\v1;

use App\Http\Controllers\Controller;
use App\Models\Donation;
use App\Rules\SupportedCurrency;
use App\Services\Payout\OrganizationPayoutService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class DonationReportController extends Controller
{
    public function __construct(private OrganizationPayoutService $payouts) {}

    /**
     * Return the authenticated user's donation report summary and paginated history.
     *
     * GET /report/donations
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $user = $request->user();

            if (! $user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated',
                ], Response::HTTP_UNAUTHORIZED);
            }

            $base = Donation::where('user_id', $user->id)
                ->with('formula.article:id,slug,title');

            // Optional date range filter (inclusive)
            $base = $base->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->input('from')))
                ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->input('to')))
                ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
                ->when($request->filled('search'), function ($q) use ($request) {
                    $search = $request->input('search');
                    $q->where(function ($sq) use ($search) {
                        $sq->where('gateway_reference', 'like', "%{$search}%")
                            ->orWhere('payment_method', 'like', "%{$search}%")
                            ->orWhere('metadata->payment_id', 'like', "%{$search}%")
                            ->orWhere('donor_email', 'like', "%{$search}%");
                    });
                });

            $statusStats = (clone $base)
                ->selectRaw('status, COUNT(*) as count, SUM(amount) as total')
                ->groupBy('status')
                ->get()
                ->keyBy('status');

            $completed = $statusStats['completed'] ?? null;

            $summary = [
                'totalDonated' => (float) ($completed->total ?? 0),
                'totalDonations' => (int) ($completed->count ?? 0),
                'pendingDonations' => (int) ($statusStats['pending']->count ?? 0),
                'failedDonations' => (int) ($statusStats['failed']->count ?? 0),
                // Data-driven: group on the generic payment_method column.
                // Rows without a method are "unknown", never attributed to a
                // specific gateway — group by the same expression as the label
                // so `unknown` can't be split into a duplicate bucket.
                'byPaymentMethod' => (clone $base)
                    ->selectRaw(
                        "COALESCE(payment_method, 'unknown') as payment_method, "
                        .'COUNT(*) as count, SUM(amount) as total'
                    )
                    ->where('status', 'completed')
                    ->groupBy(DB::raw("COALESCE(payment_method, 'unknown')"))
                    ->get(),
            ];

            $perPage = min(max((int) $request->input('per_page', 15), 1), 100);

            $paginator = $base
                ->latest()
                ->paginate($perPage);

            // Admin payout coverage for every formula on this page, computed
            // once (same USD-only / on-balance rules as the payout balances).
            $distributionStatuses = $this->payouts->distributionStatuses(
                $paginator->getCollection()->pluck('donation_formula_id')->filter()->all()
            );

            $donations = $paginator->map(function (Donation $donation) use ($distributionStatuses) {
                $formula = $donation->formula;
                $article = $formula?->article;
                $metadata = $donation->metadata ?? [];
                $snapshot = $metadata['formula_snapshot'] ?? null;
                $usesSnapshot = is_array($snapshot) && count($snapshot) > 0;

                // Prefer the frozen snapshot's article link when it exists, so
                // the modal's "Effective at time of donation" stays reachable
                // even if the live formula was later edited or deleted.
                $snapshotUuid = $metadata['formula_uuid'] ?? null;

                $refundAmount = (float) ($donation->refund_amount ?? 0);
                $refundStatus = $donation->status === 'refunded'
                    ? 'full'
                    : ($refundAmount > 0 ? 'partial' : 'none');
                $gatewayFee = $metadata['gateway_fee'] ?? null;
                $gatewayFee = is_numeric($gatewayFee) ? round((float) $gatewayFee, 2) : null;
                $netAmount = $gatewayFee !== null
                    ? round(max((float) $donation->amount - $gatewayFee, 0), 2)
                    : null;

                return [
                    'id' => $donation->id,
                    'payment_method' => $donation->paymentMethodCode() ?? 'unknown',
                    'amount' => $donation->amount,
                    'currency' => $donation->currency,
                    'gateway_fee' => $gatewayFee,
                    'net_amount' => $netAmount,
                    'status' => $donation->status,
                    'refund_status' => $refundStatus,
                    'refund_amount' => $refundAmount > 0 ? round($refundAmount, 2) : null,
                    'refunded_at' => $donation->refunded_at?->toISOString(),
                    // Only completed, supported-currency money can be distributed;
                    // anything else has no payout status yet.
                    'distribution_status' => $donation->status === 'completed'
                        && strtoupper((string) $donation->currency) === SupportedCurrency::code()
                        ? ($distributionStatuses[$donation->donation_formula_id] ?? null)
                        : null,
                    'date' => $donation->created_at->format('d M, Y'),
                    // Exact instant (UTC, ISO 8601) so the SPA can render the
                    // donor's own local date *and time*. `date` stays for
                    // older clients that only understand the written form.
                    'date_raw' => $donation->created_at->toISOString(),
                    'donor_email' => $donation->donor_email,
                    'payment_id' => $metadata['payment_id'] ?? $donation->gateway_reference,
                    'formula_id' => $metadata['formula_id'] ?? $formula?->id,
                    'formula' => $snapshot ?? $formula?->formula,
                    'formula_snapshot_used' => $usesSnapshot,
                    'formula_is_edited' => (bool) ($formula?->is_edited ?? false),
                    'details' => $metadata['details'] ?? $formula?->details,
                    'refunds' => array_values($metadata['refunds'] ?? []),
                    'article' => $article ? [
                        'slug' => $article->slug,
                        'title' => $article->title,
                    ] : null,
                    'formula_url' => $article && ($snapshotUuid ?? $formula?->uuid)
                        ? "/article?title={$article->slug}#formula-".($snapshotUuid ?? $formula->uuid)
                        : null,
                ];
            });

            return response()->json([
                'success' => true,
                'message' => 'Donation report retrieved successfully',
                'data' => [
                    'summary' => $summary,
                    'donations' => $donations,
                    'meta' => [
                        'currentPage' => $paginator->currentPage(),
                        'perPage' => $paginator->perPage(),
                        'total' => $paginator->total(),
                        'lastPage' => $paginator->lastPage(),
                    ],
                ],
            ], Response::HTTP_OK);

        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to load donation report.',
                'errors' => [$this->apiErrorMessage($e)],
            ], Response::HTTP_EXPECTATION_FAILED);
        }
    }
}
