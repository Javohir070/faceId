<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ERP'dan kelgan xodimlar: erp_person_id — ERP personId, erp_deactivated_at — ERP ro'yxatidan chiqqan vaqt.
     */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('erp_person_id', 36)->nullable()->unique();
            $table->timestamp('erp_synced_at')->nullable();
            $table->timestamp('erp_deactivated_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique(['erp_person_id']);
            $table->dropIndex(['erp_deactivated_at']);
            $table->dropColumn(['erp_person_id', 'erp_synced_at', 'erp_deactivated_at']);
        });
    }
};
