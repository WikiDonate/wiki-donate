<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only transactions ledger.
     *
     * Every money movement is recorded as one immutable row (donation in,
     * payout out, refund out). Corrections are NEW rows that reference the
     * original via `reverses_transaction_id`; originals are never edited or
     * deleted. This is what lets a refund show up as an explicit offsetting
     * line instead of a donation silently changing status.
     *
     * Timestamps come last on MySQL; columns added later go before them.
     */
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('type');                 // donation | payout | refund
            $table->string('direction');            // in | out
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3)->default('usd');
            $table->string('status')->default('settled'); // settled | reversed
            $table->foreignId('donation_id')->nullable()->constrained('donations')->nullOnDelete();
            $table->foreignId('organization_payout_id')->nullable()->constrained('organization_payouts')->nullOnDelete();
            $table->foreignId('donation_formula_id')->nullable()->constrained('donation_formulas')->nullOnDelete();
            $table->foreignId('article_id')->nullable()->constrained('articles')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('organization_key')->nullable();
            $table->string('organization_name')->nullable();
            $table->string('donor_name')->nullable();
            $table->string('donor_email')->nullable();
            $table->string('reason')->nullable();    // payout_blocked | payout_reversed | deadline_exceeded | ...
            $table->unsignedBigInteger('reverses_transaction_id')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_role')->nullable();
            $table->string('note')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['type', 'occurred_at']);
            $table->index(['direction', 'occurred_at']);
            $table->index('donation_id');
            $table->index('organization_key');
            $table->index('reverses_transaction_id');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->foreign('reverses_transaction_id')
                ->references('id')
                ->on('transactions')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
