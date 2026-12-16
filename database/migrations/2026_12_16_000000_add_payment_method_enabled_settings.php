<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Payment method visibility toggles: 1 = true (shown), 0 = false (hidden).
     * Defaults to '1' so every currently available method stays visible.
     */
    public function up(): void
    {
        $keys = [
            ['key' => 'cash_payment_enabled', 'value' => '1'],
            ['key' => 'wallet_payment_enabled', 'value' => '1'],
            ['key' => 'credit_card_payment_enabled', 'value' => '1'],
            ['key' => 'knet_payment_enabled', 'value' => '1'],
        ];

        foreach ($keys as $row) {
            if (DB::table('settings')->where('key', $row['key'])->doesntExist()) {
                DB::table('settings')->insert([
                    'key' => $row['key'],
                    'value' => $row['value'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('settings')->whereIn('key', [
            'cash_payment_enabled',
            'wallet_payment_enabled',
            'credit_card_payment_enabled',
            'knet_payment_enabled',
        ])->delete();
    }
};
