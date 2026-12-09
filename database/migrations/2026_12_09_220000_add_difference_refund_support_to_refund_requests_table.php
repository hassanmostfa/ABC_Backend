<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A "difference" refund covers the overpaid part of an edited online order (the order itself
     * stays active), as opposed to a "full" refund that cancels the order.
     */
    public function up(): void
    {
        Schema::table('refund_requests', function (Blueprint $table) {
            $table->string('refund_type', 20)->default('full')->after('amount');
            $table->string('refund_method', 20)->nullable()->after('refund_type');
        });

        // KWD uses 3 decimals; the difference of an edited order must not be rounded to 2.
        DB::statement('ALTER TABLE refund_requests MODIFY amount DECIMAL(10,3) NOT NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE refund_requests MODIFY amount DECIMAL(10,2) NOT NULL');

        Schema::table('refund_requests', function (Blueprint $table) {
            $table->dropColumn(['refund_type', 'refund_method']);
        });
    }
};
