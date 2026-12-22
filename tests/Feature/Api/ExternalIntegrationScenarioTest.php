<?php

namespace Tests\Feature\Api;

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
 * docs/tashqi-tizim-integratsiyasi.md dagi ulanish ketma-ketligi boshidan oxirigacha, faqat token bilan: tashqi tizim
 * panelga kirmasdan ishlay olishi kerak. Terminal soxta — unga yozilgan odamlar `$terminaldagilar` da turadi.
 */
class ExternalIntegrationScenarioTest extends TestCase
{
    use RefreshDatabase;

    private const PAROL = 'integratsiya-parol';

    private const JSHSHIR = '12345678901234';

    private string $token = '';

    /** @var array<string, array<string, mixed>> Terminal xotirasi: employeeNo → UserInfo. */
    private array $terminaldagilar = [];

    /** @var list<string> */
    private array $terminalYollari = [];

    public function test_ulanish_ketma_ketligi(): void
    {
        $bolim = Department::factory()->create();
        $toifa = Category::factory()->create(['name' => 'Asosiy bino']);
        $jadval = Schedule::factory()->create(['department_id' => null]);
        config(['integration_api.schedule_id' => $jadval->id]);
        $this->apiUser($bolim);
        $this->soxtaTerminal();
        // Boshqa tizim shu terminalga yozgan odam: unga hech qachon tegilmasligi kerak.
        $this->terminaldagilar['99999999999999'] = ['employeeNo' => '99999999999999'];
        // Tizimda oldindan bor xodim — yangi terminalga sinxronlash bilan boradi.
        $eski = Employee::factory()->create([
            'card' => '10000000000001',
            'department_id' => $bolim->id,
            'valid_to_dt' => now()->addYear(),
        ]);
        $eski->face()->create(['face' => $this->rasm()]);

        // 1. Token.
        $this->token = $this->postJson('/api/auth/token', [
            'email' => 'integratsiya@example.uz',
            'password' => self::PAROL,
        ])->assertCreated()->json('token');

        // 2. Toifalar.
        $this->sorov('GET', '/api/categories')->assertOk()->assertJsonPath('categories.0.id', $toifa->id);

        // 3. Qurilma qo'shish: aloqa darhol tekshiriladi.
        $qurilmaId = $this->sorov('POST', '/api/devices', [
            'name' => 'Kirish 1',
            'category_id' => $toifa->id,
            'ip' => '192.168.10.21',
            'port' => 80,
            'use_https' => false,
            'login' => 'admin',
            'password' => 'terminal-paroli',
            'type' => 'entry',
        ])->assertCreated()->assertJsonPath('connection.status', 'success')->json('device.id');

        // 4. Tekshirish va mavjud xodimlarni yuborish.
        $this->sorov('POST', "/api/devices/{$qurilmaId}/connect")->assertOk()->assertJsonPath('device.is_online', true);
        $this->sorov('POST', "/api/devices/{$qurilmaId}/sync")
            ->assertOk()
            ->assertJsonPath('done', true)
            ->assertJsonPath('success', 1);
        $this->assertArrayHasKey('10000000000001', $this->terminaldagilar);

        // 5. Yangi xodim: terminalga darhol yoziladi.
        $this->sorov('POST', '/api/integration/employees', [
            'last_name' => 'Karimov',
            'first_name' => 'Ali',
            'middle_name' => 'Valiyevich',
            'jshshir' => self::JSHSHIR,
            'gender' => 1,
            'position' => 'Muhandis',
            'valid_from' => now()->startOfDay()->format('Y-m-d H:i:s'),
            'valid_to' => now()->addYear()->format('Y-m-d H:i:s'),
            'face' => $this->rasm(),
        ])->assertCreated()->assertJsonPath('terminals.0.status', 'success');
        $this->assertSame('Karimov Ali Valiyevich', $this->terminaldagilar[self::JSHSHIR]['name']);

        // 6. Ro'yxat, bitta xodim, tahrir, uzaytirish, qayta yuborish.
        $xodim = '/api/integration/employees/'.self::JSHSHIR;
        $this->sorov('GET', '/api/integration/employees?search=Karimov')->assertOk()->assertJsonPath('total', 1);
        $this->sorov('GET', $xodim)->assertOk()->assertJsonPath('employee.terminals.0.synced', true);
        $this->sorov('PATCH', $xodim, ['last_name' => 'Karimova'])->assertOk();
        $this->assertSame('Karimova Ali Valiyevich', $this->terminaldagilar[self::JSHSHIR]['name']);
        $this->sorov('POST', $xodim.'/extend', ['valid_to' => '2030-12-31 23:59:59'])->assertOk();
        $this->assertSame('2030-12-31T23:59:59', $this->terminaldagilar[self::JSHSHIR]['Valid']['endTime']);
        $this->sorov('POST', $xodim.'/sync')->assertOk()->assertJsonPath('terminals.0.status', 'success');

        // 7. Xodimni o'chirish — terminaldan ham.
        $this->sorov('DELETE', $xodim)->assertOk()->assertJsonPath('terminals.0.status', 'success');
        $this->assertArrayNotHasKey(self::JSHSHIR, $this->terminaldagilar);

        // 8. Qurilmani tahrirlash va odamlari bilan o'chirish: tizim yozganlar olinadi, begona odam joyida qoladi.
        $this->sorov('PATCH', "/api/devices/{$qurilmaId}", ['name' => 'Asosiy kirish'])
            ->assertOk()
            ->assertJsonPath('connection', null);
        $this->sorov('DELETE', "/api/devices/{$qurilmaId}?remove_employees=1")
            ->assertOk()
            ->assertJsonPath('done', true)
            ->assertJsonPath('removed', 1);
        $this->assertSame(['99999999999999'], array_map('strval', array_keys($this->terminaldagilar)));
        $this->assertSame(0, Device::query()->withoutGlobalScopes()->count());

        // Terminalning yagona event manzili (boshqa tizimniki bo'lishi mumkin) hech qachon o'qilmaydi ham, yozilmaydi ham.
        $this->assertSame([], array_filter(
            $this->terminalYollari,
            fn (string $yol): bool => str_contains($yol, '/ISAPI/Event/'),
        ));

        $this->sorov('DELETE', '/api/auth/token')->assertOk();
    }

    /** Terminalning kerakli ISAPI yo'llari: odam yozish, o'zgartirish, o'chirish, qidirish va yuz. */
    private function soxtaTerminal(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $sorov) {
            $yol = (string) parse_url($sorov->url(), PHP_URL_PATH);
            $this->terminalYollari[] = $yol;
            $odam = $sorov->isMultipart() ? null : ($sorov->data()['UserInfo'] ?? null);

            if (is_array($odam)) {
                $bor = isset($this->terminaldagilar[$odam['employeeNo']]);

                if (str_ends_with($yol, '/Record') && $bor) {
                    return Http::response(['subStatusCode' => 'employeeNoAlreadyExist'], 400);
                }

                $this->terminaldagilar[$odam['employeeNo']] = $odam;
            }

            if (str_ends_with($yol, '/UserInfo/Delete')) {
                foreach ($sorov->data()['UserInfoDelCond']['EmployeeNoList'] as $qator) {
                    unset($this->terminaldagilar[$qator['employeeNo']]);
                }
            }

            return Http::response(['statusCode' => 1]);
        });
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function sorov(string $metod, string $yol, array $body = []): TestResponse
    {
        return $this->json($metod, $yol, $body, ['Authorization' => 'Bearer '.$this->token]);
    }

    private function rasm(): string
    {
        // Fayl obyekt bilan birga o'chadi, shuning uchun o'zgaruvchida turadi.
        $fayl = UploadedFile::fake()->image('yuz.jpg', 200, 200);

        return base64_encode((string) $fayl->get());
    }

    private function apiUser(Department $bolim): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $ruxsatlar = array_map(fn (string $nom): Permission => Permission::findOrCreate($nom, 'web'), ['Integratsiya API', 'Qurilmalar API']);
        $rol = Role::findOrCreate('tashqi-tizim', 'web');
        $rol->syncPermissions($ruxsatlar);

        User::factory()->create([
            'email' => 'integratsiya@example.uz',
            'password' => self::PAROL,
            'department_id' => $bolim->id,
        ])->assignRole($rol);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
