<?php

use App\Http\Controllers\Api\ApiTokenController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\GroupController;
use App\Http\Controllers\Api\IntegrationEmployeeController;
use App\Http\Controllers\Api\ParkingController;
use App\Http\Controllers\Api\V1\DirectoryController;
use App\Http\Controllers\LegacyApiController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Controllers\WebhookController;
use App\Http\Middleware\EnsureApiUserHasDepartment;
use App\Http\Middleware\ForceJsonAccept;
use App\Http\Middleware\RestrictLegacyApiIps;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/hikvision/events/{secret?}', [WebhookController::class, 'hikvision']);

Route::post('/telegram/webhook', TelegramWebhookController::class)
    ->middleware('telegram.webhook');

// Eski tizimning api.php’si o‘rnida (docs/legacy-api.md): faqat LEGACY_API_ALLOWED_IPS dan.
Route::any('/legacy', LegacyApiController::class)
    ->middleware(RestrictLegacyApiIps::class)
    ->name('api.legacy');

/*
|--------------------------------------------------------------------------
| Ma’lumotnoma — tashqi tizimlar uchun (v1)
|--------------------------------------------------------------------------
| Bo‘limlar, guruhlar va xodimlar. Faqat o‘qiydi; himoyasi HTTP Basic
| (DIRECTORY_API_USER / DIRECTORY_API_PASSWORD). Batafsil: docs/directory-api.md.
*/
Route::middleware('directory.api')->prefix('v1')->name('api.v1.')->group(function (): void {
    Route::get('/departments', [DirectoryController::class, 'departments'])->name('departments');
    Route::get('/departments/{id}', [DirectoryController::class, 'department'])
        ->whereNumber('id')
        ->name('department');
    Route::get('/groups', [DirectoryController::class, 'groups'])->name('groups');
    Route::get('/employees', [DirectoryController::class, 'employees'])->name('employees');
});

/*
|--------------------------------------------------------------------------
| Parking tizimi
|--------------------------------------------------------------------------
| Xodimlar ro‘yxati (id, FISH, JSHSHIR). Faqat o‘qiydi; panel foydalanuvchisining
| email va paroli (HTTP Basic) va `Parking API` ruxsati. Batafsil: docs/parking-api.md.
*/
Route::middleware('api.user:parking')->prefix('parking')->name('api.parking.')->group(function (): void {
    Route::get('/employees', [ParkingController::class, 'employees'])->name('employees');
});

/*
|--------------------------------------------------------------------------
| Integratsiya — tashqi tizimlar xodim qo‘shadi, tahrirlaydi, o‘chiradi
|--------------------------------------------------------------------------
| Panel foydalanuvchisi (HTTP Basic) va `Integratsiya API` ruxsati; xodim foydalanuvchining bo‘limiga
| tushadi va uning terminallariga darhol yoziladi. Batafsil: docs/integration-api.md.
*/
Route::middleware('api.user:integration')
    ->prefix('integration')
    ->name('api.integration.')
    ->group(function (): void {
        // O‘qish — super-admin ham (butun tashkilot).
        Route::middleware(EnsureApiUserHasDepartment::class.':read')->group(function (): void {
            Route::get('/employees', [IntegrationEmployeeController::class, 'index'])->name('employees.index');
            Route::get('/employees/{jshshir}', [IntegrationEmployeeController::class, 'show'])
                ->where('jshshir', '[0-9]+')
                ->name('employees.show');
        });

        // Yozish — faqat bo‘limli foydalanuvchi: super-admin 403 (hamma terminallarga yozilib ketardi).
        Route::middleware(EnsureApiUserHasDepartment::class)->group(function (): void {
            Route::post('/employees', [IntegrationEmployeeController::class, 'store'])->name('employees.store');
            Route::match(['put', 'patch'], '/employees/{jshshir}', [IntegrationEmployeeController::class, 'update'])
                ->where('jshshir', '[0-9]+')
                ->name('employees.update');
            Route::post('/employees/{jshshir}/extend', [IntegrationEmployeeController::class, 'extend'])
                ->where('jshshir', '[0-9]+')
                ->name('employees.extend');
            Route::post('/employees/{jshshir}/sync', [IntegrationEmployeeController::class, 'sync'])
                ->where('jshshir', '[0-9]+')
                ->name('employees.sync');
            Route::delete('/employees/{jshshir}', [IntegrationEmployeeController::class, 'destroy'])
                ->where('jshshir', '[0-9]+')
                ->name('employees.destroy');
        });
    });

// Integratsiya foydalanuvchisi tokeni yoki email + paroli bilan, faqat o‘qish: bo‘limlar va guruhlar (butun
// tashkilot), o‘z bo‘limi xodimlari va o‘z terminallari; super-admin — hammasi. Batafsil: docs/integration-api.md.
Route::middleware(['api.user:integration', EnsureApiUserHasDepartment::class.':read'])->group(function (): void {
    Route::get('/departments', [DepartmentController::class, 'index'])->name('api.departments');
    // Bo‘lim va uning xodimlari — faqat o‘z bo‘limi (boshqasi 403).
    Route::get('/departments/{id}', [DepartmentController::class, 'show'])
        ->whereNumber('id')
        ->name('api.departments.show');
    Route::get('/groups', [GroupController::class, 'index'])->name('api.groups');
    // Guruh va uning xodimlari — faqat o‘z bo‘limi guruhi (boshqasi 403).
    Route::get('/groups/{id}', [GroupController::class, 'show'])
        ->whereNumber('id')
        ->name('api.groups.show');
    Route::get('/devices', [DeviceController::class, 'index'])->name('api.devices');
    Route::get('/devices/{id}', [DeviceController::class, 'show'])
        ->whereNumber('id')
        ->name('api.devices.show');
    // Qurilma toifalari: qurilma qo‘shishda `category_id`.
    Route::get('/categories', [CategoryController::class, 'index'])->name('api.categories');
});

/*
|--------------------------------------------------------------------------
| Qurilmalarni boshqarish — tashqi tizim terminal qo‘shadi, tekshiradi, o‘chiradi
|--------------------------------------------------------------------------
| Alohida `Qurilmalar API` ruxsati: ro‘yxatdagi terminal IP’sidan kelgan kirish-chiqishga tizim ishonadi. Super-admin
| va bo‘limsiz foydalanuvchi — 403. Batafsil: docs/tashqi-tizim-integratsiyasi.md.
*/
Route::middleware(['api.user:devices', EnsureApiUserHasDepartment::class])->group(function (): void {
    Route::post('/devices', [DeviceController::class, 'store'])->name('api.devices.store');
    Route::patch('/devices/{id}', [DeviceController::class, 'update'])
        ->whereNumber('id')
        ->name('api.devices.update');
    Route::post('/devices/{id}/connect', [DeviceController::class, 'connect'])
        ->whereNumber('id')
        ->name('api.devices.connect');
    Route::delete('/devices/{id}', [DeviceController::class, 'destroy'])
        ->whereNumber('id')
        ->name('api.devices.destroy');
});

// Bo‘lim xodimlarini bitta terminalga yuborish: xodim yozish huquqi (`Integratsiya API`) yetadi.
Route::post('/devices/{id}/sync', [DeviceController::class, 'sync'])
    ->middleware(['api.user:integration', EnsureApiUserHasDepartment::class])
    ->whereNumber('id')
    ->name('api.devices.sync');

/*
|--------------------------------------------------------------------------
| Tashqi API tokeni — parking va integratsiya uchun
|--------------------------------------------------------------------------
| Email + parol bilan 24 soatlik token olish, `Authorization: Bearer` bilan bekor qilish.
| Batafsil: docs/api-auth.md.
*/
Route::middleware(ForceJsonAccept::class)->prefix('auth')->name('api.auth.')->group(function (): void {
    Route::post('/token', [ApiTokenController::class, 'store'])->name('token.store');
    Route::delete('/token', [ApiTokenController::class, 'destroy'])->name('token.destroy');
});
