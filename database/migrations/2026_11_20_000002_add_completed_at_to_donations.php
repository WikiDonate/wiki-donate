<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record when a donation completed.
     *
     * The deadline-based auto-refund clock is anchored on
     * `completed_at + N days`, so we need a durable completion timestamp
     * (status alone cannot tell us how long a donation has been completed).
     * Existing completed rows are backfilled from `created_at`, which is the
     * closest approximation available for historical data.
     *
     * Placed before the timestamps so created_at / updated_at stay last on
     * MySQL (sqlite tests rebuild fresh and do not catch ordering).
     */
    public function up(): void
    {
        Schema::table('donations', function (Blueprint $table) {
            if (! Schema::hasColumn('donations', 'completed_at')) {
                $table->timestamp('completed_at')->nullable()->after('refund_amount');
            }
        });

        DB::table('donations')
            ->where('status', 'completed')
            ->whereNull('completed_at')
            ->update(['completed_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('donations', function (Blueprint $table) {
            $table->dropColumn('completed_at');
        });
    }
};
