<?php

namespace Tests\Feature\Api;

use App\Models\Department;
use App\Models\Device;
use App\Models\Employee;
use App\Models\Face;
use App\Models\User;
use App\Services\Hikvision\EmployeeSyncService;
use App\Services\Hikvision\HikvisionUserService;
use App\Services\IntegrationDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Xodimlarni terminalga API orqali sinxronlash (docs/tashqi-tizim-integratsiyasi.md): bitta terminalga bo'limning hamma
 * xodimi yoki bitta xodim hamma terminallarga. Terminalga haqiqiy so'rov ketmaydi.
 */
class IntegrationSyncApiTest extends TestCase
{
    use RefreshDatabase;

    private const PAROL = 'integratsiya-parol';

    private Department $bolim;

    private User $user;

    private Device $qurilma;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->bolim = Department::factory()->create();
        $this->user = $this->apiUser();
        $this->qurilma = $this->qurilma();
    }

    /** O'z bo'limining kira oladigan xodimlari; tugagan, ERP o'chirgan va boshqa bo'lim xodimlari yuborilmaydi. */
    public function test_bolim_xodimlari_terminalga_yuboriladi(): void
    {
        $birinchi = $this->xodim();
        $ikkinchi = $this->xodim(['valid_from_dt' => now()->addWeek()]);
        $this->xodim(['valid_to_dt' => now()->subDay()]);
        $this->xodim(['erp_deactivated_at' => now()]);
        $this->xodim(['department_id' => Department::factory()->create()->id]);
        $yozilgan = $this->terminalNatijasi(fn (): string => 'success');

        $this->sinxronla()
            ->assertOk()
            ->assertExactJson([
                'ok' => true,
                'done' => true,
                'next_after' => null,
                'success' => 2,
                'failed' => 0,
                'skipped' => 0,
                'remaining' => 0,
                'problems' => [],
            ]);

        $this->assertSame([$birinchi->id, $ikkinchi->id], $yozilgan->xodimlar);
    }

    /** 20 soniyadan keyin to'xtaydi va qayerdan davom etishni aytadi. */
    public function test_kop_xodim_bolaklarda_yuboriladi(): void
    {
        $xodimlar = [$this->xodim(), $this->xodim(), $this->xodim()];
        $this->freezeTime();
        $yozilgan = $this->terminalNatijasi(function (): string {
            $this->travel(11)->seconds();

            return 'success';
        });

        $this->sinxronla()
            ->assertOk()
            ->assertJsonPath('done', false)
            ->assertJsonPath('next_after', $xodimlar[1]->id)
            ->assertJsonPath('success', 2)
            ->assertJsonPath('remaining', 1);

        $this->sinxronla(['after' => $xodimlar[1]->id])
            ->assertOk()
            ->assertJsonPath('done', true)
            ->assertJsonPath('next_after', null)
            ->assertJsonPath('success', 1);

        $this->assertSame(array_map(fn (Employee $xodim): int => $xodim->id, $xodimlar), $yozilgan->xodimlar);
    }

    /** Bitta xodimning rasmi rad etilsa qolganlari ketaveradi; ro'yxatda faqat id va sabab — JSHSHIR va ism yo'q. */
    public function test_yuborilmaganlar_sababi_bilan_qaytadi(): void
    {
        $rasmsiz = $this->xodim();
        $radEtilgan = $this->xodim();
        $this->xodim();
        $this->terminalNatijasi(fn (Employee $xodim): string => match ($xodim->id) {
            $rasmsiz->id => 'skipped',
            $radEtilgan->id => 'failed',
            default => 'success',
        });
        Http::fake(['*' => Http::response(['DeviceInfo' => []])]);

        $javob = $this->sinxronla()
            ->assertOk()
            ->assertJsonPath('success', 1)
            ->assertJsonPath('failed', 1)
            ->assertJsonPath('skipped', 1)
            ->assertJsonPath('problems', [
                ['employee_id' => $rasmsiz->id, 'status' => 'skipped', 'message' => 'sabab: skipped'],
                ['employee_id' => $radEtilgan->id, 'status' => 'failed', 'message' => 'sabab: failed'],
            ]);

        $this->assertStringNotContainsString($radEtilgan->card, $javob->getContent());
        $this->assertStringNotContainsString($radEtilgan->name, $javob->getContent());
    }

    /** Terminal o'rtada o'chib qolsa: qolganlar uchun timeout kutilmaydi, o'sha xodimdan davom etiladi. */
    public function test_ortada_uzilsa_toxtaydi_va_davom_joyini_aytadi(): void
    {
        $birinchi = $this->xodim();
        $this->xodim();
        $this->xodim();
        $yozilgan = $this->terminalNatijasi(fn (Employee $xodim): string => $xodim->id === $birinchi->id ? 'success' : 'failed');
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Connection timed out'));

        $this->sinxronla()
            ->assertStatus(502)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('error.code', 'TERMINAL_OFFLINE')
            ->assertJsonPath('done', false)
            ->assertJsonPath('next_after', $birinchi->id)
            ->assertJsonPath('success', 1)
            ->assertJsonPath('failed', 0)
            ->assertJsonPath('remaining', 2)
            ->assertJsonPath('problems', []);

        $this->assertCount(2, $yozilgan->xodimlar);
    }

    public function test_oflayn_terminalga_urinilmaydi(): void
    {
        $this->qurilma->forceFill(['is_online' => false])->save();
        $this->xodim();
        $yozilgan = $this->terminalNatijasi(fn (): string => 'success');

        $this->sinxronla()
            ->assertStatus(502)
            ->assertJsonPath('error.code', 'TERMINAL_OFFLINE')
            ->assertJsonPath('error.message', 'Terminal oflayn. Avval POST /api/devices/{id}/connect bilan aloqani tekshiring.')
            ->assertJsonPath('next_after', null)
            ->assertJsonPath('remaining', 1);

        $this->assertSame([], $yozilgan->xodimlar);
    }

    public function test_yuboriladigan_xodim_yoq(): void
    {
        $this->sinxronla()
            ->assertOk()
            ->assertJsonPath('done', true)
            ->assertJsonPath('success', 0)
            ->assertJsonPath('remaining', 0);

        $this->sinxronla(['after' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors('after');
    }

    /** Sinxronlash xodim yozish huquqi bilan ishlaydi, “Qurilmalar API” kerak emas; begona terminal — 404. */
    public function test_qurilmani_sinxronlash_huquqi(): void
    {
        $begona = Device::factory()->create(['is_online' => true]);
        $biriktirilgan = Device::factory()->create(['is_online' => true]);
        $this->user->assignedDevices()->attach($biriktirilgan->id);
        $this->xodim();
        $this->terminalNatijasi(fn (): string => 'success');

        $this->postJson("/api/devices/{$begona->id}/sync", [], $this->basic($this->user))
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');
        $this->postJson("/api/devices/{$biriktirilgan->id}/sync", [], $this->basic($this->user))
            ->assertOk()
            ->assertJsonPath('success', 1);

        $this->postJson("/api/devices/{$biriktirilgan->id}/sync")->assertUnauthorized();
        $faqatQurilma = $this->apiUser(['Qurilmalar API']);
        $this->postJson("/api/devices/{$biriktirilgan->id}/sync", [], $this->basic($faqatQurilma))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }

    /** Haqiqiy servis bilan: terminalga yozilgan xodim bog'lanadi (`terminals[].synced`). */
    public function test_yuborilgan_xodim_terminalga_boglanadi(): void
    {
        $xodim = $this->xodim();
        $this->partialMock(HikvisionUserService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('addOrUpdateUser')->once()->andReturn(true));

        $this->sinxronla()->assertOk()->assertJsonPath('success', 1);

        $this->assertNotNull($xodim->devices()->first()?->pivot->synced_at);
    }

    /** Yuborish paytida qurilma o'chirilsa: qolganlar terminalga yozilmaydi, SQL xatosi javobga chiqmaydi. */
    public function test_yuborish_paytida_qurilma_ochirilsa_toxtaydi(): void
    {
        $xodimlar = [$this->xodim(), $this->xodim(), $this->xodim(), $this->xodim()];
        $yozilgan = [];
        Http::fake(['*' => Http::response(['DeviceInfo' => []])]);
        $this->partialMock(HikvisionUserService::class, function (MockInterface $mock) use (&$yozilgan): void {
            $mock->shouldReceive('addOrUpdateUser')->andReturnUsing(function (Device $device, Employee $xodim) use (&$yozilgan): bool {
                $yozilgan[] = $xodim->id;

                if (count($yozilgan) === 2) {
                    app(IntegrationDeviceService::class)->delete($device->fresh());
                }

                return true;
            });
            // Odatdagi o'chirishda terminalga tegilmaydi, yo'lda bo'lgan odam ham qoladi.
            $mock->shouldNotReceive('removeUser');
        });

        $javob = $this->sinxronla()
            ->assertNotFound()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('error.code', 'NOT_FOUND')
            ->assertJsonPath('done', false)
            ->assertJsonPath('success', 1);

        $this->assertSame([$xodimlar[0]->id, $xodimlar[1]->id], $yozilgan);
        $this->assertStringNotContainsString('SQLSTATE', $javob->getContent());
        $this->assertSame(0, DB::table('device_employee')->count());
    }

    /** `done: true` — terminalda hech kim qolmagan: o'chirish paytida yozilayotgan odam ham qaytarib olinadi. */
    public function test_odamlari_bilan_ochirishda_yolda_bolgan_odam_ham_olinadi(): void
    {
        $boglangan = $this->xodim();
        $boglangan->devices()->attach($this->qurilma->id, ['synced_at' => now()]);
        $yolda = $this->xodim();
        $terminalda = [$boglangan->card => true];
        $ochirish = null;
        $this->partialMock(HikvisionUserService::class, function (MockInterface $mock) use (&$terminalda, &$ochirish): void {
            $mock->shouldReceive('addOrUpdateUser')->once()->andReturnUsing(function (Device $device, Employee $xodim) use (&$terminalda, &$ochirish): bool {
                $ochirish = app(IntegrationDeviceService::class)->delete($device->fresh(), true);
                $terminalda[$xodim->card] = true;

                return true;
            });
            $mock->shouldReceive('removeUser')->andReturnUsing(function (Device $device, string $jshshir) use (&$terminalda): bool {
                unset($terminalda[$jshshir]);

                return true;
            });
        });

        $natija = app(EmployeeSyncService::class)->transferOne($this->qurilma, $yolda);

        $this->assertTrue($ochirish['deleted']);
        $this->assertSame('failed', $natija['status']);
        $this->assertStringNotContainsString('SQLSTATE', $natija['message']);
        $this->assertSame([], $terminalda);
    }

    /** Rasmsiz xodim terminalga yozilmagan: u bog'lanmaydi va qurilma o'chirilganda “terminalda qoldi” deb sanalmaydi. */
    public function test_rasmsiz_xodim_terminalga_boglanmaydi(): void
    {
        $xodim = $this->xodim();
        $xodim->face()->delete();

        $this->sinxronla()
            ->assertOk()
            ->assertJsonPath('done', true)
            ->assertJsonPath('skipped', 1)
            ->assertJsonPath('problems', [
                ['employee_id' => $xodim->id, 'status' => 'skipped', 'message' => 'Yuz rasmi yo‘q'],
            ]);

        $this->assertSame(0, DB::table('device_employee')->count());
    }

    public function test_bitta_xodim_hamma_terminallarga_yuboriladi(): void
    {
        $xodim = $this->xodim();
        $ikkinchi = $this->qurilma(['name' => 'Chiqish 1', 'is_online' => false]);
        Device::factory()->create();
        $this->partialMock(HikvisionUserService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('addOrUpdateUser')->once()->andReturn(true));

        $javob = $this->xodimniSinxronla($xodim)
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('employee.id', $xodim->id);

        $this->assertSame([
            ['id' => $this->qurilma->id, 'name' => 'Kirish 1', 'status' => 'success', 'message' => 'OK'],
            ['id' => $ikkinchi->id, 'name' => 'Chiqish 1', 'status' => 'skipped', 'message' => 'Terminal oflayn'],
        ], $javob->json('terminals'));
    }

    /** ERP ishdan bo'shagan deb o'chirgan xodim: keyingi ERP sinxroni uni baribir olib tashlardi. */
    public function test_erp_ochirgan_xodim_yuborilmaydi(): void
    {
        $xodim = $this->xodim(['erp_deactivated_at' => now()]);
        $yozilgan = $this->terminalNatijasi(fn (): string => 'success');

        $this->xodimniSinxronla($xodim)
            ->assertStatus(409)
            ->assertExactJson(['ok' => false, 'error' => [
                'code' => 'EMPLOYEE_INACTIVE',
                'message' => 'Bu xodim ERP da faol emas, terminalga yuborilmaydi.',
            ]]);

        $this->assertSame([], $yozilgan->xodimlar);
    }

    public function test_bitta_xodimni_sinxronlash_huquqi(): void
    {
        $begona = $this->xodim(['department_id' => Department::factory()->create()->id]);

        $this->xodimniSinxronla($begona)->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
        $this->postJson("/api/integration/employees/{$begona->card}/sync")->assertUnauthorized();

        $admin = $this->apiUser();
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->postJson("/api/integration/employees/{$begona->card}/sync", [], $this->basic($admin->fresh()))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'SUPER_ADMIN');
    }

    /**
     * `transferOne` natijasi: berilgan holat va “sabab: …” xabari. Yuborilgan xodimlar `xodimlar` da yig'iladi.
     *
     * @param  \Closure(Employee): string  $holat
     */
    private function terminalNatijasi(\Closure $holat): object
    {
        $yozilgan = new class
        {
            /** @var list<int> */
            public array $xodimlar = [];
        };

        $this->partialMock(EmployeeSyncService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('transferOne')
            ->andReturnUsing(function (Device $device, Employee $xodim) use ($yozilgan, $holat): array {
                $yozilgan->xodimlar[] = $xodim->id;
                $status = $holat($xodim);

                return ['status' => $status, 'message' => 'sabab: '.$status];
            }));

        return $yozilgan;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function sinxronla(array $body = []): TestResponse
    {
        return $this->postJson("/api/devices/{$this->qurilma->id}/sync", $body, $this->basic($this->user));
    }

    private function xodimniSinxronla(Employee $xodim): TestResponse
    {
        return $this->postJson("/api/integration/employees/{$xodim->card}/sync", [], $this->basic($this->user));
    }

    /**
     * @param  array<string, mixed>  $maydonlar
     */
    private function xodim(array $maydonlar = []): Employee
    {
        $xodim = Employee::factory()->create([
            'department_id' => $this->bolim->id,
            'valid_from_dt' => now()->subMonth(),
            'valid_to_dt' => now()->addYear(),
            ...$maydonlar,
        ]);
        Face::factory()->create(['employee_id' => $xodim->id]);

        return $xodim;
    }

    /**
     * @param  array<string, mixed>  $maydonlar
     */
    private function qurilma(array $maydonlar = []): Device
    {
        return Device::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Kirish 1',
            'ip_address' => '192.168.10.21',
            'port' => 80,
            'is_online' => true,
            ...$maydonlar,
        ]);
    }

    /**
     * @param  list<string>  $ruxsatlar
     */
    private function apiUser(array $ruxsatlar = ['Integratsiya API']): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['Integratsiya API', 'Qurilmalar API'] as $ruxsat) {
            Permission::findOrCreate($ruxsat, 'web');
        }

        $user = User::factory()->create(['department_id' => $this->bolim->id, 'password' => self::PAROL]);
        $user->assignRole(Role::findOrCreate('user', 'web'));
        $user->givePermissionTo($ruxsatlar);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->fresh();
    }

    /**
     * @return array<string, string>
     */
    private function basic(User $user): array
    {
        return ['Authorization' => 'Basic '.base64_encode($user->email.':'.self::PAROL)];
    }
}
