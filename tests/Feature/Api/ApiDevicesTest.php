<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Department;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * GET /api/devices (docs/integration-api.md): integratsiya foydalanuvchisining o'z terminallari — u qo'shgan yoki
 * unga biriktirilganlar, ya'ni API xodimni yozadigan terminallar. IP manzil beriladi (bo'sh bo'lsa `null`); port, login
 * va parol berilmaydi — javob maydonlari to'liq solishtiriladi, ortiqcha kalit bo'lsa test yiqiladi.
 */
class ApiDevicesTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/devices';

    private const PAROL = 'integratsiya-parol';

    public function test_faqat_oz_qurilmalari_maxfiy_maydonlarsiz_chiqadi(): void
    {
        $user = $this->apiUser(Department::factory()->create()->id);
        $bino = Category::factory()->create(['name' => 'Asosiy bino']);
        $oziniki = Device::factory()->create([
            'user_id' => $user->id,
            'category_id' => $bino->id,
            'name' => 'Kirish 1',
            'ip_address' => '192.168.10.21',
            'type' => Device::TYPE_ENTRY,
            'is_online' => true,
            'last_ping_at' => '2026-11-30 09:00:00',
        ]);
        $biriktirilgan = Device::factory()->create([
            'category_id' => $bino->id,
            'name' => 'Asosiy eshik',
            'ip_address' => '',
            'type' => Device::TYPE_BOTH,
            'is_online' => false,
            'last_ping_at' => null,
        ]);
        $user->assignedDevices()->attach($biriktirilgan->id);
        Device::factory()->create(['name' => 'Boshqa tizim terminali']);

        $javob = $this->getJson(self::URL, $this->basic($user))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('count', 2);

        $this->assertSame([
            [
                'id' => $oziniki->id,
                'name' => 'Kirish 1',
                'type' => 'entry',
                'type_label' => 'Kirish',
                'category' => ['id' => $bino->id, 'name' => 'Asosiy bino'],
                'ip' => '192.168.10.21',
                'is_online' => true,
                'last_ping_at' => '2026-11-30 09:00:00',
            ],
            [
                'id' => $biriktirilgan->id,
                'name' => 'Asosiy eshik',
                'type' => 'both',
                'type_label' => 'Kirish va chiqish',
                'category' => ['id' => $bino->id, 'name' => 'Asosiy bino'],
                'ip' => null,
                'is_online' => false,
                'last_ping_at' => null,
            ],
        ], $javob->json('devices'));
    }

    /** Id bo'yicha — ro'yxatdagi maydonlar; o'zi qo'shgan ham, unga biriktirilgan ham. */
    public function test_oz_qurilmasi_id_boyicha_qaytadi(): void
    {
        $user = $this->apiUser(Department::factory()->create()->id);
        $hovli = Category::factory()->create(['name' => 'Hovli']);
        $oziniki = Device::factory()->create([
            'user_id' => $user->id,
            'category_id' => $hovli->id,
            'name' => 'Chiqish 2',
            'ip_address' => '10.0.0.15',
            'type' => Device::TYPE_EXIT,
            'is_online' => true,
            'last_ping_at' => '2026-11-30 10:15:00',
        ]);
        $biriktirilgan = Device::factory()->create(['name' => 'Asosiy eshik']);
        $user->assignedDevices()->attach($biriktirilgan->id);

        $javob = $this->getJson(self::URL.'/'.$oziniki->id, $this->basic($user))
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame([
            'id' => $oziniki->id,
            'name' => 'Chiqish 2',
            'type' => 'exit',
            'type_label' => 'Chiqish',
            'category' => ['id' => $hovli->id, 'name' => 'Hovli'],
            'ip' => '10.0.0.15',
            'is_online' => true,
            'last_ping_at' => '2026-11-30 10:15:00',
        ], $javob->json('device'));

        $this->getJson(self::URL.'/'.$biriktirilgan->id, $this->basic($user))
            ->assertOk()
            ->assertJsonPath('device.name', 'Asosiy eshik');
    }

    /** Boshqa foydalanuvchining terminali ro'yxatda yo'q — id bilan ham “topilmadi”. */
    public function test_begona_va_yoq_qurilma_404(): void
    {
        $user = $this->apiUser(Department::factory()->create()->id);
        $begona = Device::factory()->create(['name' => 'Boshqa tizim terminali']);

        $javob = $this->getJson(self::URL.'/'.$begona->id, $this->basic($user))
            ->assertNotFound()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('error.code', 'NOT_FOUND');
        $this->assertStringNotContainsString('Boshqa tizim terminali', $javob->getContent());

        $this->getJson(self::URL.'/999999', $this->basic($user))
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');
    }

    public function test_qurilmasi_yoq_foydalanuvchi_bosh_royxat_oladi(): void
    {
        Device::factory()->create();

        $this->getJson(self::URL, $this->basic($this->apiUser(Department::factory()->create()->id)))
            ->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonPath('devices', []);
    }

    public function test_loginsiz_401_ruxsatsiz_403(): void
    {
        $bolimId = Department::factory()->create()->id;

        $this->getJson(self::URL)->assertUnauthorized();

        $this->getJson(self::URL, $this->basic($this->apiUser($bolimId, ['Parking API'])))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }

    /** Super-admin (bo'limsiz) hamma terminallarni ko'radi — panel’dagidek. */
    public function test_super_admin_hamma_terminallarni_koradi(): void
    {
        $birinchi = Device::factory()->create();
        $ikkinchi = Device::factory()->create();
        $admin = $this->apiUser(null);
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $javob = $this->getJson(self::URL, $this->basic($admin))->assertOk()->assertJsonPath('count', 2);
        $this->assertSame([$birinchi->id, $ikkinchi->id], array_column($javob->json('devices'), 'id'));

        $this->getJson(self::URL.'/'.$ikkinchi->id, $this->basic($admin))
            ->assertOk()
            ->assertJsonPath('device.id', $ikkinchi->id);
    }

    /**
     * @param  list<string>  $ruxsatlar
     */
    private function apiUser(?int $bolimId, array $ruxsatlar = ['Integratsiya API']): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create(['department_id' => $bolimId, 'password' => self::PAROL]);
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
