<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * An order edit that needs an extra online payment (cash switched to a payment link, or a paid
     * online order edited to a higher total) is parked here and only applied once its link is paid.
     */
    public function up(): void
    {
        Schema::create('order_pending_edits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->json('payload');
            $table->string('previous_payment_method', 20)->nullable();
            $table->decimal('previous_amount_due', 10, 3)->default(0);
            $table->decimal('new_amount_due', 10, 3)->default(0);
            $table->decimal('amount_to_pay', 10, 3)->default(0);
            $table->string('payment_gateway_src', 20)->nullable();
            $table->text('payment_link')->nullable();
            $table->string('ottu_session_id')->nullable();
            $table->string('status', 20)->default('pending');
            $table->text('failure_reason')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'status']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('order_pending_edit_id')
                ->nullable()
                ->after('order_checkout_id')
                ->constrained('order_pending_edits')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['order_pending_edit_id']);
            $table->dropColumn('order_pending_edit_id');
        });

        Schema::dropIfExists('order_pending_edits');
    }
};
