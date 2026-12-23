<?php

namespace App\Models;

use App\Services\Erp\ErpAttendancePushService;
use Database\Factories\AccessControllerEventFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Terminaldan kelgan xom event. Kirish-chiqish `reports` ga yoziladi; bu jadval faqat dublikatni aniqlash, jonli
 * tortish va ERP'ga yuborish uchun kerak, shuning uchun hikvision.events_retention_days dan keyin o‘chiriladi (model:prune).
 * `payload` va `picture` ustunlari endi to‘ldirilmaydi: ularni hech narsa o‘qimasdi.
 */
class AccessControllerEvent extends Model
{
    /** @use HasFactory<AccessControllerEventFactory> */
    use HasFactory;

    use MassPrunable;

    /**
     * ERP shuncha kunlik o‘tishlarni qabul qiladi (erp:push-attendance). Oldinroq o‘chirilsa, yuborilmaganlari ERP'ga
     * yetmaydi, yuborilgan kun qayta tortilganda esa yangi id bilan ikkinchi marta ketadi. Kechki solishtirish (4 kun)
     * va birinchi tortish (3 kun) oynasi bundan qisqa.
     */
    public const MIN_RETENTION_DAYS = ErpAttendancePushService::MAX_AGE_DAYS;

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
    ];

    protected $casts = [
        'event_time' => 'datetime',
        'erp_sent_at' => 'datetime',
    ];

    public static function retentionDays(): int
    {
        return max((int) config('hikvision.events_retention_days', self::MIN_RETENTION_DAYS), self::MIN_RETENTION_DAYS);
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $days = self::retentionDays();
        // event_time terminal vaqti Toshkentga o‘girilib yoziladi (ReportService::localEventTime), created_at — ilova zonasida.
        $eventCutoff = now((string) config('hikvision.event_timezone', config('app.timezone')))->subDays($days);

        return static::query()
            ->where('event_time', '<', $eventCutoff->format('Y-m-d H:i:s'))
            ->orWhere(fn (Builder $query) => $query
                ->whereNull('event_time')
                ->where('created_at', '<', now()->subDays($days)));
    }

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
