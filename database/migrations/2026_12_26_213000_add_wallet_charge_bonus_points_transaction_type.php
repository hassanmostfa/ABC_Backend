<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE points_transactions MODIFY COLUMN type ENUM('points_to_wallet', 'points_earned', 'wallet_charge_bonus') NOT NULL");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE points_transactions MODIFY COLUMN type ENUM('points_to_wallet', 'points_earned') NOT NULL");
    }
};
