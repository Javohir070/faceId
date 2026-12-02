<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * user — odamning o‘zi terminaldan o‘chiriladi, face — faqat yuz rasmi (xodim tizimda va terminalda qoladi).
     * Yangi indeks eskisidan oldin yaratiladi: MySQL tashqi kalit (device_id) indekssiz qolishiga yo‘l qo‘ymaydi.
     */
    public function up(): void
    {
        Schema::table('device_removals', function (Blueprint $table): void {
            $table->string('kind', 10)->default('user')->after('device_id');
        });

        Schema::table('device_removals', function (Blueprint $table): void {
            $table->unique(['device_id', 'employee_card', 'kind']);
        });

        Schema::table('device_removals', function (Blueprint $table): void {
            $table->dropUnique(['device_id', 'employee_card']);
        });
    }

    public function down(): void
    {
        DB::table('device_removals')->where('kind', 'face')->delete();

        Schema::table('device_removals', function (Blueprint $table): void {
            $table->unique(['device_id', 'employee_card']);
        });

        Schema::table('device_removals', function (Blueprint $table): void {
            $table->dropUnique(['device_id', 'employee_card', 'kind']);
        });

        Schema::table('device_removals', function (Blueprint $table): void {
            $table->dropColumn('kind');
        });
    }
};
