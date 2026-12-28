<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Apple Pay visibility toggle: 1 = true (shown), 0 = false (hidden).
     */
    public function up(): void
    {
        if (DB::table('settings')->where('key', 'apple_pay_payment_enabled')->doesntExist()) {
            DB::table('settings')->insert([
                'key' => 'apple_pay_payment_enabled',
                'value' => '1',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'apple_pay_payment_enabled')->delete();
    }
};
