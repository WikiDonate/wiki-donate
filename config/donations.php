<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Operational cost shown to donors (percent)
    |--------------------------------------------------------------------------
    |
    | Display-only platform/operational cost shown in the donate modal. It is
    | NOT the provider payout fee — that one is reported by PayPal per payout
    | (see payout_fee_estimate_percent below).
    |
    */
    'operational_cost_percent' => env('DONATION_OPERATIONAL_COST_PERCENT', 5),

    /*
    |--------------------------------------------------------------------------
    | Payout fee estimate (display only)
    |--------------------------------------------------------------------------
    |
    | The provider fee for a payout is NOT a fixed percentage — it depends on
    | the receiver's country/currency and is reported by PayPal after the
    | transfer (`payout_item_fee`, with fees_payer=RECEIVER). The value below
    | is only used to show an "estimated fee" in the admin Pay modal before
    | sending; the recorded fee/net always come from the provider.
    |
    */
    'payout_fee_estimate_percent' => env('PAYOUT_FEE_ESTIMATE_PERCENT', 2),

    /*
    |--------------------------------------------------------------------------
    | Supported currency
    |--------------------------------------------------------------------------
    |
    | Single source of truth for the currency the platform accepts. Donations
    | and organization payouts are USD only; any other code is rejected at the
    | API boundary instead of being silently coerced.
    |
    */
    'currency' => env('DONATION_CURRENCY', 'USD'),

    /*
    |--------------------------------------------------------------------------
    | Automatic donor refunds
    |--------------------------------------------------------------------------
    |
    | When a payout to an organization is blocked (unverified / no receiving
    | email / rail not enabled) or is reversed by the provider, the shares of
    | the donors whose allocation can never be delivered are refunded
    | automatically. Set to false to disable without a code change; refunds
    | then require a manual follow-up.
    |
    */
    'auto_refunds' => env('DONATION_AUTO_REFUNDS', true),

    /*
    |--------------------------------------------------------------------------
    | Deadline for automatic refunds (days)
    |--------------------------------------------------------------------------
    |
    | A donation whose share of an organization is still unpaid this many days
    | after it completed is refunded to the donor by the scheduled
    | `donations:refund-overdue` sweep. Admin-set via env. A null/0 value
    | disables deadline refunds (blocked/reversed payouts still refund).
    |
    */
    'refund_after_days' => env('DONATION_REFUND_AFTER_DAYS') !== null
        ? (int) env('DONATION_REFUND_AFTER_DAYS')
        : 7,

    /*
    |--------------------------------------------------------------------------
    | Non-refundable gateway fee fallback (percent)
    |--------------------------------------------------------------------------
    |
    | When refunding a donor, the incoming gateway processing fee (PayPal/Stripe)
    | may not be returned by the provider. To avoid losing money, the refund is
    | capped at (share - fee). We use the provider-reported capture fee when it
    | is available on the donation metadata; otherwise we fall back to this
    | percent of the share. Set to 0 only if your provider returns fees on
    | refunds.
    |
    */
    'refund_fee_fallback_percent' => (float) env('DONATION_REFUND_FEE_FALLBACK_PERCENT', 2.9),
];
