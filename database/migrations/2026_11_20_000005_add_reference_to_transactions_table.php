<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Provider-side reference (e.g. the PayPal refund id) for a ledger row.
     *
     * Refund slices need it to stay idempotent per slice: a donation can be
     * refunded several times for the SAME organization (an initial share, then
     * a top-up), and each slice has its own provider reference. Keying the
     * dedupe on (donation_id, organization_key) alone silently dropped the
     * second slice, leaving the ledger short of the true refunded total.
     *
     * Placed before the timestamps, per the timestamps-last rule.
     */
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('reference')->nullable()->after('note');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn('reference');
        });
    }
};
