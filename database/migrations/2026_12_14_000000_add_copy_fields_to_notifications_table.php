<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->string('copy_label_en')->nullable()->after('data');
            $table->string('copy_label_ar')->nullable()->after('copy_label_en');
            $table->string('copy_value')->nullable()->after('copy_label_ar');
        });

        Schema::table('general_notifications', function (Blueprint $table) {
            $table->string('copy_label_en')->nullable()->after('message_ar');
            $table->string('copy_label_ar')->nullable()->after('copy_label_en');
            $table->string('copy_value')->nullable()->after('copy_label_ar');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropColumn(['copy_label_en', 'copy_label_ar', 'copy_value']);
        });

        Schema::table('general_notifications', function (Blueprint $table) {
            $table->dropColumn(['copy_label_en', 'copy_label_ar', 'copy_value']);
        });
    }
};
