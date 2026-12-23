<?php

use App\Models\AccessControllerEvent;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('devices:ping')
    ->cron('*/'.max((int) config('hikvision.ping_interval_minutes', 1), 1).' * * * *')
    ->when(fn (): bool => (bool) config('hikvision.ping_enabled', true))
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('devices:pull-events')
    ->cron('*/'.max((int) config('hikvision.events_pull_interval_minutes', 1), 1).' * * * *')
    ->when(fn (): bool => (bool) config('hikvision.events_pull_enabled', true))
    ->withoutOverlapping()
    ->runInBackground();

// O‘chirilgan xodimni o‘sha payt javob bermagan terminaldan olib tashlash. Queue worker kerak emas.
Schedule::command('devices:process-removals')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground();

// Xom terminal eventlari hikvision.events_retention_days (45, bundan kam emas) kundan keyin 1000 tadan o‘chiriladi;
// kirish-chiqishlar reports da qoladi. Solishtirish (01:00) va kunlik zaxiradan (01:30) oldin.
// Hujjat: docs/hikvision-integration.md → "Xom eventlar".
Schedule::command('model:prune', ['--model' => [AccessControllerEvent::class]])
    ->dailyAt('00:30')
    ->withoutOverlapping()
    ->runInBackground();

// Kechagi kun to‘liq tugagach (tungi smena ham): qurilma va tizimdagi kirish-chiqishlar solishtiriladi.
Schedule::command('devices:reconcile-events')
    ->dailyAt('01:00')
    ->withoutOverlapping()
    ->runInBackground();

// Yuz bilan o'tishlarni ERP davomat API'siga yuborish (docs/erp-attendance.md). ERP_ATT_ENABLED=false bo'lsa ishlamaydi.
Schedule::command('erp:push-attendance')
    ->everyMinute()
    ->when(fn (): bool => (bool) config('services.erp_att.enabled', false))
    ->withoutOverlapping(10)
    ->runInBackground();

// Qurilmalarni ERP'da ro'yxatga olish: yaratilgan, o'zgargan va o'chirilgan qurilmalar (erp_device_syncs).
Schedule::command('erp:sync-devices')
    ->everyMinute()
    ->when(fn (): bool => (bool) config('services.erp_att.enabled', false)
        && (bool) config('services.erp_att.sync_devices', true))
    ->withoutOverlapping(10)
    ->runInBackground();

// ERP xodimlar ro'yxati: buyruq har daqiqa tekshiradi, ERP_SYNC_EMPLOYEES_INTERVAL daqiqada bir marta o'qiydi.
Schedule::command('erp:sync-employees')
    ->everyMinute()
    ->when(fn (): bool => (bool) config('services.erp_att.enabled', false)
        && (bool) config('services.erp_att.sync_employees', true))
    ->withoutOverlapping(30)
    ->runInBackground();

Schedule::command('employees:notify-expiry')
    ->dailyAt('08:00')
    ->withoutOverlapping();

Schedule::command('telegram:daily-digest')
    ->dailyAt('08:30')
    ->withoutOverlapping();

// Spatie laravel-backup (02:00–03:00 oralig'idan qochiladi — DST muammosi)
Schedule::command('backup:clean')
    ->daily()
    ->at('01:00')
    ->withoutOverlapping();

Schedule::command('backup:run')
    ->daily()
    ->at('01:30')
    ->withoutOverlapping();

Schedule::command('backup:monitor')
    ->daily()
    ->at('03:00')
    ->withoutOverlapping();

// Bazaning oylik zaxirasi (kunlik Spatie zaxirasidan alohida): har oy 1-sanasi, Spatie va solishtirishdan keyin.
// Fayllar storage/app/private/db-backups da, oxirgi DB_BACKUP_KEEP tasi saqlanadi. Hujjat: docs/database-backup.md
Schedule::command('db:backup')
    ->monthlyOn(1, '04:00')
    ->when(fn (): bool => (bool) config('db_backup.enabled', true))
    ->withoutOverlapping()
    ->runInBackground();

// Tashqi API tokenlari (docs/api-auth.md) 24 soat amal qiladi; muddati bir kundan ko'proq o'tganlari o'chiriladi.
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// alertStream — uzluksiz jarayon; oddiy holda alohida terminalda ishga tushiriladi:
// php artisan devices:stream-events
//
// Serverda (HIKVISION_ALERT_STREAM_AUTOSTART=true) scheduler managerni tirik ushlab turadi:
// --ensure manager ishlayotgan bo‘lsa jim chiqadi, shu sabab har daqiqa yangi manager ochilmaydi.
// Busiz jonli monitor faqat devices:pull-events ga qoladi va eventlar daqiqalab kechikadi.
// withoutOverlapping QO‘YILMAYDI: server o‘chib yonsa mutex 24 soat qolib, manager qayta turmaydi.
Schedule::command('devices:stream-events --ensure')
    ->everyMinute()
    ->when(fn (): bool => (bool) config('hikvision.alert_stream_enabled', true)
        && (bool) config('hikvision.alert_stream_autostart', false))
    ->runInBackground();
