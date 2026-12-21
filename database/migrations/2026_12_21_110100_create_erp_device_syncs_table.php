<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ERP'ga yuborilishi kerak bo'lgan qurilmalar (externalDeviceId = terminal IP). synced_at null — yuborilmagan.
     * Qurilma o'chirilsa ham qator qoladi: ERP'da u DISABLED qilinadi.
     */
    public function up(): void
    {
        Schema::create('erp_device_syncs', function (Blueprint $table) {
            $table->id();
            $table->string('external_id', 64)->unique();
            $table->string('name')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('last_error', 64)->nullable();
            $table->timestamps();

            $table->index(['synced_at', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_device_syncs');
    }
};
