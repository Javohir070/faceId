<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    public const TELEGRAM_PREFS_ALL = 'all';

    public const TELEGRAM_PREFS_DEVICE = 'device';

    public const TELEGRAM_PREFS_EXPIRY = 'expiry';

    public const TELEGRAM_PREFS_NONE = 'none';

    protected $fillable = [
        'name',
        'email',
        'password',
        'department_id',
        'telegram_chat_id',
        'telegram_notify_prefs',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Tashqi API tokenlari (docs/api-auth.md) parol almashtirilsa yoki foydalanuvchi o'chirilsa darhol bekor bo'ladi —
     * admin paneli, profil va parolni tiklash yo'llarining hammasi shu yerdan o'tadi.
     */
    protected static function booted(): void
    {
        static::updated(function (User $user): void {
            if ($user->wasChanged('password')) {
                $user->tokens()->delete();
            }
        });

        static::deleting(fn (User $user) => $user->tokens()->delete());
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** Foydalanuvchi o‘zi qo‘shgan qurilmalar (devices.user_id). */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /** Foydalanuvchi /ulash qilgan Telegram guruhlari. */
    public function telegramGroups(): HasMany
    {
        return $this->hasMany(TelegramGroup::class);
    }

    /** Foydalanuvchiga bog‘langan qurilmalar — o‘zi qo‘shganlari bilan birga unga ko‘rinadi. */
    public function assignedDevices(): BelongsToMany
    {
        return $this->belongsToMany(Device::class)->withTimestamps();
    }

    public function isDepartmentScoped(): bool
    {
        return ! $this->hasRole('super-admin');
    }

    /**
     * Xodimlar muddatini uzaytirish: xodimlarni tahrirlay oladigan yoki Sinxronizatsiya huquqi bor har kim
     * (terminalga yuborishdan oldin muddati tugaganlarni shu yerning o‘zida uzaytirish uchun).
     * Route, so‘rov va tugmalar shu bitta qoidaga qaraydi.
     */
    public function canExtendEmployeeValidity(): bool
    {
        $canEditEmployees = $this->can(config('menu_permissions.resources.employees'))
            && $this->can(config('menu_permissions.actions.employees.edit'));

        return $canEditEmployees || $this->can(config('menu_permissions.resources.sync'));
    }
}
