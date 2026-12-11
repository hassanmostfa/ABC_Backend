<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A difference refund sent to Finance can hold an order edit back until it is approved.
     */
    public function up(): void
    {
        Schema::table('refund_requests', function (Blueprint $table) {
            $table->foreignId('order_pending_edit_id')
                ->nullable()
                ->after('invoice_id')
                ->constrained('order_pending_edits')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('refund_requests', function (Blueprint $table) {
            $table->dropForeign(['order_pending_edit_id']);
            $table->dropColumn('order_pending_edit_id');
        });
    }
};
