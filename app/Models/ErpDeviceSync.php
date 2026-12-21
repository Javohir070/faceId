<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * ERP'dagi qurilma (externalDeviceId = terminal IP) va uni yuborish holati. ErpDeviceSyncService boshqaradi.
 */
class ErpDeviceSync extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'external_id',
        'name',
        'synced_at',
        'attempts',
        'next_attempt_at',
        'last_error',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'synced_at' => 'datetime',
            'next_attempt_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }
}
