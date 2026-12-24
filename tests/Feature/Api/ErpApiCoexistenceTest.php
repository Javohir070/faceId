<?php

namespace Tests\Feature\Api;

use App\Models\AccessControllerEvent;
use App\Models\Category;
use App\Models\Department;
use App\Models\Device;
use App\Models\Employee;
use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * API'ga ERP ulanadi, tizimda esa ERP bilan avtomatik sinxronlash ham bor (docs/erp-attendance.md). Ikkalasi bir xodimni
 * yozganda nima bo'lishi — docs/tashqi-tizim-integratsiyasi.md dagi “ERP bilan ulash” bo'limi shu natijalarga tayanadi.
 */
class ErpApiCoexistenceTest extends TestCase
{
    use RefreshDatabase;

    private const PAROL = 'integratsiya-parol';

    private const JSHSHIR = '12345678901234';

    private Department $bolim;

    private User $user;

    /** @var list<array<string, mixed>> ERP qaytaradigan xodimlar ro'yxati. */
    private array $erpRoyxati = [];

    /** @var array<string, string> ERP ga yuborilgan qurilmalar: IP → status. */
    private array $erpQurilmalari = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->bolim = Department::factory()->create();
        $jadval = Schedule::factory()->create(['department_id' => null]);
        $this->user = $this->apiUser();

        config([
            'integration_api.schedule_id' => $jadval->id,
            'services.erp_att.enabled' => true,
            'services.erp_att.url' => 'https://erp.test',
            'services.erp_att.key' => 'erpk_test',
            'services.erp_att.sync_devices' => true,
            'services.erp_att.sync_employees' => true,
            'services.erp_att.attendance_department_id' => $this->bolim->id,
            'services.erp_att.department_id' => $this->bolim->id,
            'services.erp_att.schedule_id' => $jadval->id,
        ]);

        Http::preventStrayRequests();
        Http::fake(function (Request $sorov) {
            $yol = (string) parse_url($sorov->url(), PHP_URL_PATH);

            if (str_starts_with($yol, '/ext/att/v1/devices/')) {
                $this->erpQurilmalari[basename($yol)] = $sorov['status'];

                return Http::response(['payload' => []]);
            }

            return str_starts_with($yol, '/ext/att/v1/employees')
                ? Http::response(['payload' => [
                    'items' => $this->erpRoyxati,
                    'page' => ['totalElements' => count($this->erpRoyxati), 'totalPages' => 1],
                ]])
                : Http::response(['statusCode' => 1]);
        });
    }

    /** ERP API orqali qo'shgan qurilma xodim birinchi o'tgach ERP'da ro'yxatga olinadi; o'chirilsa DISABLED bo'ladi. */
    public function test_api_dagi_qurilma_erp_ga_ozi_yetkaziladi(): void
    {
        $id = $this->sorov('POST', '/api/devices', [
            'name' => 'Kirish 1',
            'category_id' => Category::factory()->create()->id,
            'ip' => '192.168.10.21',
            'login' => 'admin',
            'password' => 'terminal-paroli',
            'type' => 'entry',
        ])->assertCreated()->json('device.id');
        $this->artisan('erp:sync-devices')->assertSuccessful();
        $this->assertSame([], $this->erpQurilmalari);

        Employee::factory()->create(['card' => self::JSHSHIR, 'department_id' => $this->bolim->id]);
        $this->otish();
        $this->artisan('erp:sync-devices')->assertSuccessful();
        $this->assertSame(['192.168.10.21' => 'ACTIVE'], $this->erpQurilmalari);

        // Bir xil qiymat bilan PATCH qayta yuborishga sabab bo'lmaydi: ikki tizim bir-birini aylantirib yurmaydi.
        $this->erpQurilmalari = [];
        $this->sorov('PATCH', "/api/devices/{$id}", ['name' => 'Kirish 1'])->assertOk();
        $this->artisan('erp:sync-devices')->assertSuccessful();
        $this->assertSame([], $this->erpQurilmalari);

        $this->sorov('DELETE', "/api/devices/{$id}")->assertOk();
        $this->artisan('erp:sync-devices')->assertSuccessful();
        $this->assertSame(['192.168.10.21' => 'DISABLED'], $this->erpQurilmalari);
    }

    /** Ikkalasi yoqilgan: takror xodim yaratilmaydi, lekin ism va lavozimni ERP ro'yxati bosib yozadi. */
    public function test_royxat_api_dagi_ism_va_lavozimni_almashtiradi(): void
    {
        $this->xodimQosh()->assertCreated();
        $this->erpRoyxati = [$this->erpXodimi('KARIMOV ALI')];

        $this->artisan('erp:sync-employees --force')->assertSuccessful();

        $xodim = Employee::query()->withoutGlobalScopes()->sole();
        $this->assertSame('KARIMOV ALI', $xodim->name);
        $this->assertSame('Bosh muhandis', $xodim->position);
        $this->assertTrue($xodim->face()->exists());
    }

    /** Ikkalasi yoqilgan: API orqali o'chirilgan xodim ERP ro'yxatida tursa, keyingi sinxronlashda qaytib paydo bo'ladi. */
    public function test_api_ochirgan_xodimni_royxat_qayta_yaratadi(): void
    {
        $this->erpRoyxati = [$this->erpXodimi('Karimov Ali Valiyevich')];
        $this->xodimQosh()->assertCreated();
        $this->sorov('DELETE', $this->xodimYoli())->assertOk();

        $this->artisan('erp:sync-employees --force')->assertSuccessful();

        // Rasmi ham, terminali ham yo'q: eshikdan o'tolmaydi, lekin ro'yxatda turadi.
        $xodim = Employee::query()->withoutGlobalScopes()->sole();
        $this->assertFalse($xodim->face()->exists());
        $this->assertSame(0, $xodim->devices()->withoutGlobalScopes()->count());
    }

    /** Ro'yxat xodimni boshqa bo'limga yozsa, API uni ko'rmaydi (404), qo'sha ham olmaydi (422). */
    public function test_bolimlar_har_xil_bolsa_api_xodimga_yetolmaydi(): void
    {
        config(['services.erp_att.department_id' => Department::factory()->create()->id]);
        $this->erpRoyxati = [$this->erpXodimi('Karimov Ali Valiyevich')];
        $this->artisan('erp:sync-employees --force')->assertSuccessful();

        $this->sorov('GET', $this->xodimYoli())->assertNotFound();
        $this->xodimQosh()->assertUnprocessable()->assertJsonValidationErrors('jshshir');
    }

    /** Ro'yxat yaratgan xodimga rasm API orqali beriladi: xodim terminalga yozilishi mumkin bo'ladi. */
    public function test_royxat_yaratgan_xodimga_rasm_api_orqali_beriladi(): void
    {
        $this->erpRoyxati = [$this->erpXodimi('Karimov Ali Valiyevich')];
        $this->artisan('erp:sync-employees --force')->assertSuccessful();

        $this->xodimQosh()->assertUnprocessable()->assertJsonValidationErrors('jshshir');
        $this->sorov('PATCH', $this->xodimYoli(), ['face' => $this->rasm()])->assertOk();

        $this->assertTrue(Employee::query()->withoutGlobalScopes()->sole()->face()->exists());
    }

    /** `ERP_SYNC_EMPLOYEES=false`: xodimlarni faqat API yuritadi, qurilmalar esa ERP'ga borishda davom etadi. */
    public function test_royxat_ochirilsa_xodimlarni_faqat_api_yuritadi(): void
    {
        config(['services.erp_att.sync_employees' => false]);
        $this->erpRoyxati = [$this->erpXodimi('KARIMOV ALI')];
        $this->xodimQosh()->assertCreated();

        $this->artisan('erp:sync-employees --force')->assertSuccessful();
        $this->assertSame('Karimov Ali Valiyevich', Employee::query()->withoutGlobalScopes()->sole()->name);

        $this->sorov('DELETE', $this->xodimYoli())->assertOk();
        $this->artisan('erp:sync-employees --force')->assertSuccessful();
        $this->assertSame(0, Employee::query()->withoutGlobalScopes()->count());

        $this->test_api_dagi_qurilma_erp_ga_ozi_yetkaziladi();
    }

    /** Ro'yxat faolsizlantirgan xodim terminalga yuborilmaydi (409); o'chirib qayta qo'shilsa, yana oddiy xodim bo'ladi. */
    public function test_faolsizlantirilgan_xodim_ochirib_qayta_qoshiladi(): void
    {
        $this->xodimQosh()->assertCreated();
        Employee::query()->withoutGlobalScopes()->sole()->update(['erp_person_id' => 'p-1', 'erp_deactivated_at' => now()]);

        $this->sorov('POST', $this->xodimYoli().'/sync')->assertConflict()->assertJsonPath('error.code', 'EMPLOYEE_INACTIVE');
        $this->xodimQosh()->assertUnprocessable();

        $this->sorov('DELETE', $this->xodimYoli())->assertOk();
        $this->xodimQosh()->assertCreated();
        $this->sorov('POST', $this->xodimYoli().'/sync')->assertOk();
    }

    /** Xodimlar ro'yxati o'chirilgan bo'lsa ham, API qo'shgan xodimning o'tishi ERP'ga ketadi. */
    public function test_api_qoshgan_xodimning_otishi_erp_ga_ketadi(): void
    {
        config(['services.erp_att.sync_employees' => false]);
        $this->xodimQosh()->assertCreated();
        Device::factory()->create(['ip_address' => '192.168.10.21', 'type' => Device::TYPE_ENTRY]);
        $this->otish();

        $this->artisan('erp:push-attendance --force')->assertSuccessful();

        Http::assertSent(fn (Request $sorov): bool => str_ends_with($sorov->url(), '/ext/att/v1/events')
            && str_contains($sorov->body(), self::JSHSHIR));
    }

    private function otish(): void
    {
        AccessControllerEvent::query()->create([
            'device_ip' => '192.168.10.21',
            'employee_no' => self::JSHSHIR,
            'event_time' => now()->subHour(),
            'major_event_type' => 5,
            'sub_event_type' => 75,
        ]);
    }

    private function xodimQosh(): TestResponse
    {
        return $this->sorov('POST', '/api/integration/employees', [
            'last_name' => 'Karimov',
            'first_name' => 'Ali',
            'middle_name' => 'Valiyevich',
            'jshshir' => self::JSHSHIR,
            'gender' => 1,
            'position' => 'Muhandis',
            'valid_from' => now()->format('Y-m-d H:i:s'),
            'valid_to' => now()->addYear()->format('Y-m-d H:i:s'),
            'face' => $this->rasm(),
        ]);
    }

    private function xodimYoli(): string
    {
        return '/api/integration/employees/'.self::JSHSHIR;
    }

    /**
     * @return array<string, mixed>
     */
    private function erpXodimi(string $ism): array
    {
        return [
            'personId' => 'p-1',
            'pinfl' => self::JSHSHIR,
            'fullName' => $ism,
            'departments' => [],
            'positions' => ['Bosh muhandis'],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function sorov(string $metod, string $yol, array $body = []): TestResponse
    {
        return $this->json($metod, $yol, $body, [
            'Authorization' => 'Basic '.base64_encode($this->user->email.':'.self::PAROL),
        ]);
    }

    private function rasm(): string
    {
        $fayl = UploadedFile::fake()->image('yuz.jpg', 200, 200);

        return base64_encode((string) $fayl->get());
    }

    private function apiUser(): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $rol = Role::findOrCreate('erp', 'web');
        $rol->syncPermissions(array_map(
            fn (string $nom): Permission => Permission::findOrCreate($nom, 'web'),
            ['Integratsiya API', 'Qurilmalar API'],
        ));
        $user = User::factory()->create(['department_id' => $this->bolim->id, 'password' => self::PAROL]);
        $user->assignRole($rol);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->fresh();
    }
}
