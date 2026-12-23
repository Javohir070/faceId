<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * access_controller_events da karta raqami bo‘yicha hech qanday so‘rov yo‘q: xodim employees.card dan topiladi.
 * Dublikat va jonli tortish (device_ip, event_time) va (employee_no, event_time) ni, har kechki tozalash
 * (model:prune) esa event_time indeksini ishlatadi — ular qoladi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('access_controller_events', function (Blueprint $table) {
            $table->dropIndex(['card_no', 'event_time']);
        });
    }

    public function down(): void
    {
        Schema::table('access_controller_events', function (Blueprint $table) {
            $table->index(['card_no', 'event_time']);
        });
    }
};
