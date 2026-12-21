<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ERP davomat API'siga yuborish holati (docs/erp-attendance.md).
 * erp_sent_at NULL — hali yuborilmagan; erp_status — ERP javobi: accepted, duplicate yoki rejected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('access_controller_events', function (Blueprint $table) {
            $table->timestamp('erp_sent_at')->nullable();
            $table->string('erp_status', 16)->nullable();

            // Yuborilmaganlarni qurilma bo'yicha id tartibida topish uchun.
            $table->index(['erp_sent_at', 'device_ip', 'id'], 'ace_erp_pending_index');
        });
    }

    public function down(): void
    {
        Schema::table('access_controller_events', function (Blueprint $table) {
            $table->dropIndex('ace_erp_pending_index');
            $table->dropColumn(['erp_sent_at', 'erp_status']);
        });
    }
};
