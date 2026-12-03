<?php

namespace Tests\Feature\Api;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * GET /api/groups (docs/integration-api.md): integratsiya foydalanuvchisi tokeni yoki email + paroli bilan
 * guruhlar ro'yxati, butun tashkilot bo'yicha; `department_id` bilan — shu bo'lim guruhlari. Javob /api/v1/groups dagidek.
 */
class ApiGroupsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/groups';

    private const PAROL = 'integratsiya-parol';

    /** Bo'lim cheklovi ro'yxatga ta'sir qilmaydi: boshqa bo'lim guruhlari ham, sonlar ham butun tashkilot bo'yicha. */
    public function test_hamma_bolimlar_guruhlari_chiqadi(): void
    {
        [$agentlik, $fond, $boshqarma, $bolim, $kassa] = $this->tuzilma();

        $javob = $this->getJson(self::URL, $this->basic($this->apiUser($agentlik->id)))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('count', 3);

        $this->assertSame([
            ['id' => $boshqarma->id, 'name' => 'Boshqarma', 'department_id' => $agentlik->id, 'parent_id' => null, 'employees_count' => 2],
            ['id' => $bolim->id, 'name' => 'Bo‘lim', 'department_id' => $agentlik->id, 'parent_id' => $boshqarma->id, 'employees_count' => 0],
            ['id' => $kassa->id, 'name' => 'Kassa', 'department_id' => $fond->id, 'parent_id' => null, 'employees_count' => 1],
        ], $javob->json('groups'));
    }

    public function test_department_id_bilan_shu_bolim_guruhlari(): void
    {
        [$agentlik, $fond, , , $kassa] = $this->tuzilma();
        $user = $this->apiUser($agentlik->id);

        $this->getJson(self::URL.'?department_id='.$fond->id, $this->basic($user))
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('groups.0.id', $kassa->id);

        $this->getJson(self::URL.'?department_id=999999', $this->basic($user))
            ->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonPath('groups', []);

        $this->getJson(self::URL.'?department_id=abc', $this->basic($user))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');
    }

    /** O'z bo'limi guruhi: guruh ma'lumoti va faqat shu guruhdagi xodimlar (ichki guruhlarnikisiz). */
    public function test_oz_bolimi_guruhi_xodimlari_bilan_qaytadi(): void
    {
        [$agentlik, , $boshqarma, $bolim] = $this->tuzilma();
        $ichki = Employee::factory()->create(['department_id' => $agentlik->id, 'group_id' => $bolim->id]);
        $boshqarmadagilar = Employee::query()->withoutGlobalScopes()->where('group_id', $boshqarma->id)->orderBy('id')->pluck('id')->all();

        $javob = $this->getJson(self::URL.'/'.$boshqarma->id, $this->basic($this->apiUser($agentlik->id)))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('group', [
                'id' => $boshqarma->id, 'name' => 'Boshqarma', 'department_id' => $agentlik->id, 'parent_id' => null, 'employees_count' => 2,
            ])
            ->assertJsonPath('total', 2)
            ->assertJsonPath('page', 1)
            ->assertJsonPath('has_more', false);

        $this->assertSame($boshqarmadagilar, array_column($javob->json('employees'), 'id'));
        $this->assertNotContains($ichki->id, array_column($javob->json('employees'), 'id'));
        $this->assertSame(
            ['id', 'jshshir', 'fish', 'last_name', 'first_name', 'middle_name', 'gender', 'position', 'department_id', 'group_id', 'valid_from', 'valid_to'],
            array_keys($javob->json('employees.0')),
        );

        $this->getJson(self::URL.'/'.$boshqarma->id.'?limit=1', $this->basic($this->apiUser($agentlik->id)))
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('has_more', true);
    }

    /** Yo'ldagi guruh ustun: so'rovdagi `group_id` uni almashtira olmaydi. */
    public function test_sorovdagi_group_id_yoldagi_guruhni_almashtirmaydi(): void
    {
        [$agentlik, , $boshqarma, , $kassa] = $this->tuzilma();

        $this->getJson(self::URL.'/'.$boshqarma->id.'?group_id='.$kassa->id, $this->basic($this->apiUser($agentlik->id)))
            ->assertOk()
            ->assertJsonPath('group.id', $boshqarma->id)
            ->assertJsonPath('total', 2)
            ->assertJsonPath('employees.0.group_id', $boshqarma->id);
    }

    /** Boshqa bo'lim guruhi — 403, xodim ma'lumoti yo'q; bunday guruh yo'q — 404. */
    public function test_boshqa_bolim_guruhi_403_yoq_guruh_404(): void
    {
        [$agentlik, , , , $kassa] = $this->tuzilma();
        Employee::factory()->create(['card' => '42201995510012', 'department_id' => $kassa->department_id, 'group_id' => $kassa->id]);
        $user = $this->apiUser($agentlik->id);

        $javob = $this->getJson(self::URL.'/'.$kassa->id, $this->basic($user))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'OTHER_DEPARTMENT');
        $this->assertStringNotContainsString('42201995510012', $javob->getContent());

        $this->getJson(self::URL.'/999999', $this->basic($user))
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');
    }

    public function test_super_admin_istalgan_guruh_xodimlarini_oladi(): void
    {
        [, , , , $kassa] = $this->tuzilma();
        $admin = $this->apiUser(null);
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->getJson(self::URL.'/'.$kassa->id, $this->basic($admin))
            ->assertOk()
            ->assertJsonPath('group.id', $kassa->id)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('employees.0.group_id', $kassa->id);
    }

    public function test_loginsiz_401_ruxsatsiz_403(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();

        $this->getJson(self::URL, $this->basic($this->apiUser(Department::factory()->create()->id, ['Parking API'])))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }

    /**
     * Agentlik: Boshqarma (2 xodim) → Bo‘lim; Fond: Kassa (1 xodim).
     *
     * @return array{0: Department, 1: Department, 2: Group, 3: Group, 4: Group}
     */
    private function tuzilma(): array
    {
        $agentlik = Department::factory()->create(['name' => 'Agentlik']);
        $fond = Department::factory()->create(['name' => 'Fond']);
        $boshqarma = Group::factory()->create(['department_id' => $agentlik->id, 'name' => 'Boshqarma']);
        $bolim = Group::factory()->childOf($boshqarma)->create(['name' => 'Bo‘lim']);
        $kassa = Group::factory()->create(['department_id' => $fond->id, 'name' => 'Kassa']);
        Employee::factory()->count(2)->create(['department_id' => $agentlik->id, 'group_id' => $boshqarma->id]);
        Employee::factory()->create(['department_id' => $fond->id, 'group_id' => $kassa->id]);

        return [$agentlik, $fond, $boshqarma, $bolim, $kassa];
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
