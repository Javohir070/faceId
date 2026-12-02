<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tizimdan o‘chirilgan xodimni bitta terminaldan o‘chirish ishi. Terminaldan o‘chgach yozuv ham o‘chadi.
 */
class DeviceRemoval extends Model
{
    /** Shuncha marta rad etilsa Telegram’ga xabar ketadi va kuniga bir marta uriniladi. */
    public const REJECTION_LIMIT = 10;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'device_id',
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
