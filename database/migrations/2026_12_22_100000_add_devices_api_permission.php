<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Qurilmani API orqali qo‘shish, tahrirlash, tekshirish va o‘chirish ruxsati (docs/tashqi-tizim-integratsiyasi.md).
 * “Integratsiya API” dan alohida: ro‘yxatdagi terminal IP’sidan kelgan kirish-chiqishga tizim ishonadi, shuning uchun bu
 * huquq mavjud integratsiya foydalanuvchilariga o‘z-o‘zidan o‘tmaydi. Faqat super-admin ga beriladi. Nom atayin config dan
 * olinmagan: config keyin o‘zgarsa ham migratsiya buzilmaydi.
 */
return new class extends Migration
{
    private const PERMISSION = 'Qurilmalar API';

    private const ROLES = ['super-admin'];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permission = Permission::query()->firstOrCreate(['name' => self::PERMISSION, 'guard_name' => 'web']);

        Role::query()->where('guard_name', 'web')->whereIn('name', self::ROLES)->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permission));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::query()->where('guard_name', 'web')->where('name', self::PERMISSION)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
