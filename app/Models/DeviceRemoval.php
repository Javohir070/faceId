<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tizimdan o‘chirilgan xodimni (yoki faqat olib tashlangan yuz rasmini) bitta terminaldan o‘chirish ishi.
 * Terminaldan o‘chgach yozuv ham o‘chadi.
 */
class DeviceRemoval extends Model
{
    /** Odamning o‘zi: tizimdan o‘chirilgan. */
    public const KIND_USER = 'user';

    /** Faqat yuz rasmi: xodim tizimda va terminalda qoladi. */
    public const KIND_FACE = 'face';

    /** Shuncha marta rad etilsa Telegram’ga xabar ketadi va kuniga bir marta uriniladi. */
    public const REJECTION_LIMIT = 10;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'device_id',
        'kind',
        'employee_card',
        'employee_name',
        'department_id',
        'attempts',
        'rejections',
        'last_error',
        'next_attempt_at',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'kind' => self::KIND_USER,
        'attempts' => 0,
        'rejections' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'rejections' => 'integer',
            'next_attempt_at' => 'datetime',
        ];
    }

    public function isFace(): bool
    {
        return $this->kind === self::KIND_FACE;
    }

    /** Terminal ulanadi, lekin o‘chirishni rad etyapti. */
    public function isRejected(): bool
    {
        return $this->rejections >= self::REJECTION_LIMIT;
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
