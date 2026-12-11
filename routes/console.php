<?php

use Illuminate\Support\Facades\Schedule;

// Clean up old failed jobs (keep last 48 hours)
Schedule::command('queue:prune-failed --hours=48')->daily();
// Remove expired Sanctum API tokens
Schedule::command('sanctum:prune-expired')->daily();
// Remove abandoned payment pending orders (48h TTL)
Schedule::command('payments:cleanup-pending-orders --hours=48')->daily();
// Reconcile pending payouts (PayPal settles async). Also re-submits rows the
// provider never acknowledged, with the same dedupe id, instead of releasing them.
Schedule::command('payouts:sync')->everyFifteenMinutes()->withoutOverlapping();
// Re-poll recently paid rows so a late RETURNED/REFUNDED reversal is caught
// even when the PayPal webhook is never delivered.
Schedule::command('payouts:sync --recheck-paid')->daily()->withoutOverlapping();
// Trim the webhook log, but keep failed deliveries — the evidence trail for a
// payment that never settled.
Schedule::command('webhooks:prune --days=90')->daily()->withoutOverlapping();
// Refund unpaid organization shares past the deadline (DONATION_REFUND_AFTER_DAYS).
Schedule::command('donations:refund-overdue')->daily()->withoutOverlapping();
