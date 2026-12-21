<?php

namespace App\Models;

use Database\Factories\AccessControllerEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccessControllerEvent extends Model
{
    /** @use HasFactory<AccessControllerEventFactory> */
    use HasFactory;

    protected $fillable = [
        'employee_no',
        'card_no',
        'full_name',
        'major_event_type',
        'sub_event_type',
        'verify_mode',
        'user_type',
        'attendance_status',
        'event_time',
        'device_ip',
        'picture',
        'payload',
    ];

    protected $casts = [
        'payload' => 'array',
        'event_time' => 'datetime',
        'erp_sent_at' => 'datetime',
    ];

    /**
     * Hikvision employeeNo ↔ employees.card (FK emas, mantiqiy bog‘lanish).
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_no', 'card');
    }

    /**
     * Qurilma IP ↔ devices.ip_address (FK emas, mantiqiy bog‘lanish).
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'device_ip', 'ip_address');
    }
}
