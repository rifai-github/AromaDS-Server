<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per ERP invoice that should exist in Accurate (outbox + status).
        if (! Schema::hasTable('accurate_invoice_syncs')) {
            Schema::create('accurate_invoice_syncs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('invoice_id')->unique();
                $table->string('invoice_number', 100)->nullable()->index();
                // pending | sent | failed | cancel_required | skipped
                $table->string('status', 30)->default('pending')->index();
                $table->unsignedBigInteger('accurate_id')->nullable();
                $table->string('accurate_number', 100)->nullable()->index();
                $table->decimal('accurate_total', 15, 2)->nullable();
                $table->boolean('total_mismatch')->default(false);
                $table->decimal('accurate_paid_amount', 15, 2)->default(0);
                $table->boolean('payment_mismatch')->default(false);
                $table->unsignedInteger('attempts')->default(0);
                $table->text('last_error')->nullable();
                $table->timestamp('next_attempt_at')->nullable()->index();
                $table->timestamp('sent_at')->nullable();
                $table->unsignedBigInteger('queued_by')->nullable();
                $table->timestamps();
            });
        }

        // Sales Receipt lines pulled from Accurate, one row per (receipt, invoice).
        if (! Schema::hasTable('accurate_receipts')) {
            Schema::create('accurate_receipts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('accurate_receipt_id');
                $table->string('receipt_number', 100)->nullable();
                $table->date('trans_date')->nullable();
                $table->string('customer_no', 100)->nullable();
                $table->string('invoice_number', 100);
                $table->unsignedBigInteger('invoice_id')->nullable()->index();
                $table->decimal('amount', 15, 2)->default(0);
                $table->timestamps();

                $table->unique(['accurate_receipt_id', 'invoice_number'], 'accurate_receipts_receipt_invoice_unique');
            });
        }

        // Small key/value store (receipt polling cursor).
        if (! Schema::hasTable('accurate_sync_states')) {
            Schema::create('accurate_sync_states', function (Blueprint $table) {
                $table->id();
                $table->string('key', 100)->unique();
                $table->text('value')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('accurate_sync_states');
        Schema::dropIfExists('accurate_receipts');
        Schema::dropIfExists('accurate_invoice_syncs');
    }
};
