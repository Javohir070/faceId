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
 * unga biriktirilganlar, ya'ni API xodimni yozadigan terminallar. IP, port, login va parol berilmaydi.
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
            'type' => Device::TYPE_ENTRY,
            'is_online' => true,
            'last_ping_at' => '2026-11-30 09:00:00',
        ]);
        $biriktirilgan = Device::factory()->create([
            'category_id' => $bino->id,
            'name' => 'Asosiy eshik',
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
                'is_online' => true,
                'last_ping_at' => '2026-11-30 09:00:00',
            ],
            [
                'id' => $biriktirilgan->id,
                'name' => 'Asosiy eshik',
                'type' => 'both',
                'type_label' => 'Kirish va chiqish',
                'category' => ['id' => $bino->id, 'name' => 'Asosiy bino'],
                'is_online' => false,
                'last_ping_at' => null,
            ],
        ], $javob->json('devices'));

        $this->assertStringNotContainsString((string) $oziniki->ip_address, $javob->getContent());
    }

    public function test_qurilmasi_yoq_foydalanuvchi_bosh_royxat_oladi(): void
    {
        Device::factory()->create();

        $this->getJson(self::URL, $this->basic($this->apiUser(Department::factory()->create()->id)))
            ->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonPath('devices', []);
    }

    public function test_loginsiz_401_ruxsatsiz_va_super_admin_403(): void
    {
        $bolimId = Department::factory()->create()->id;

        $this->getJson(self::URL)->assertUnauthorized();

        $this->getJson(self::URL, $this->basic($this->apiUser($bolimId, ['Parking API'])))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN');

        $this->app['auth']->forgetGuards();
        $admin = $this->apiUser($bolimId);
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->getJson(self::URL, $this->basic($admin))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'SUPER_ADMIN');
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
