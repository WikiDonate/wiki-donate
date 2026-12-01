<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Donor-side refunds.
     *
     * When a payout to an organization is blocked (unverified / no rail) or a
     * payout is reversed by the provider, the shares of the donors whose
     * allocation was never paid out are refunded automatically. `status` gains
     * the `refunded` value (already mapped for display in
     * PaymentCheckoutService::resolveState()) and these columns record the
     * provider confirmation.
     *
     * Columns are placed before the timestamps so created_at / updated_at stay
     * last on MySQL (sqlite tests build fresh and do not catch ordering).
     */
    public function up(): void
    {
        Schema::table('donations', function (Blueprint $table) {
            if (! Schema::hasColumn('donations', 'refunded_at')) {
                $table->timestamp('refunded_at')->nullable()->after('metadata');
            }
            if (! Schema::hasColumn('donations', 'refund_reference')) {
                $table->string('refund_reference')->nullable()->after('refunded_at');
            }
            if (! Schema::hasColumn('donations', 'refund_amount')) {
                $table->decimal('refund_amount', 12, 2)->nullable()->after('refund_reference');
            }
        });
    }

    public function down(): void
    {
        Schema::table('donations', function (Blueprint $table) {
            $table->dropColumn(['refunded_at', 'refund_reference', 'refund_amount']);
        });
    }
};
