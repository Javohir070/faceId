<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tizimdan o‘chirilgan, lekin hali terminaldan o‘chirilmagan xodimlar (terminal × JSHSHIR).
     * Bo‘lim faqat qurilma sahifasida kimga ism ko‘rinishini hal qiladi.
     */
    public function up(): void
    {
        Schema::create('device_removals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('employee_card');
            $table->string('employee_name');
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('rejections')->default(0);
            $table->string('last_error')->nullable();
            $table->dateTime('next_attempt_at')->index();
            $table->timestamps();

            $table->unique(['device_id', 'employee_card']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_removals');
    }
};
