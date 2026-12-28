<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Arabic and English banner images. Existing sliders copy the current image to both.
     */
    public function up(): void
    {
        Schema::table('sliders', function (Blueprint $table) {
            $table->string('image_ar')->nullable()->after('image');
            $table->string('image_en')->nullable()->after('image_ar');
        });

        DB::table('sliders')
            ->whereNotNull('image')
            ->where('image', '!=', '')
            ->update([
                'image_ar' => DB::raw('`image`'),
                'image_en' => DB::raw('`image`'),
            ]);
    }

    public function down(): void
    {
        Schema::table('sliders', function (Blueprint $table) {
            $table->dropColumn(['image_ar', 'image_en']);
        });
    }
};
