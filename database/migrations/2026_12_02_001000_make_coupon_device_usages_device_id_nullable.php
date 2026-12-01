<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Device id is optional. Rows are only written when the app sends one.
     */
    public function up(): void
    {
        Schema::table('coupon_device_usages', function (Blueprint $table) {
            $table->string('device_id', 128)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('coupon_device_usages', function (Blueprint $table) {
            $table->string('device_id', 128)->nullable(false)->change();
        });
    }
};
