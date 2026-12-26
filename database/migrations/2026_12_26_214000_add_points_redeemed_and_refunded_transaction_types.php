<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE points_transactions MODIFY COLUMN type ENUM('points_to_wallet', 'points_earned', 'wallet_charge_bonus', 'points_redeemed', 'points_refunded') NOT NULL");

        $onePointValue = (float) (DB::table('settings')->where('key', 'one_point_money_value')->value('value') ?? 1);
        if ($onePointValue <= 0) {
            $onePointValue = 1;
        }

        DB::update(
            'UPDATE points_transactions SET amount = ROUND(points * ?, 3) WHERE amount = 0 AND points > 0',
            [$onePointValue]
        );
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE points_transactions MODIFY COLUMN type ENUM('points_to_wallet', 'points_earned', 'wallet_charge_bonus') NOT NULL");
    }
};
