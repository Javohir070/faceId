<?php

namespace Tests\Feature\Api;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * GET /api/departments (docs/integration-api.md): integratsiya foydalanuvchisi tokeni yoki email + paroli bilan
 * hamma bo'limlar ro'yxati — javob /api/v1/departments dagidek.
 */
class ApiDepartmentsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/departments';

    private const PAROL = 'integratsiya-parol';

    /** Bo'lim cheklovi ro'yxatga ta'sir qilmaydi: boshqa bo'lim ham, uning sonlari ham butun tashkilot bo'yicha. */
    public function test_integratsiya_foydalanuvchisi_hamma_bolimlarni_oladi(): void
    {
        $agentlik = Department::factory()->create(['name' => 'Agentlik']);
        $fond = Department::factory()->create(['name' => 'Fond']);
        Group::factory()->count(2)->create(['department_id' => $fond->id]);
        Employee::factory()->count(3)->create(['department_id' => $fond->id]);
        Employee::factory()->create(['department_id' => $agentlik->id]);

        $javob = $this->getJson(self::URL, $this->basic($this->apiUser($agentlik->id)))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('count', 2);

        $this->assertSame([
            ['id' => $agentlik->id, 'name' => 'Agentlik', 'employees_count' => 1, 'groups_count' => 0],
            ['id' => $fond->id, 'name' => 'Fond', 'employees_count' => 3, 'groups_count' => 2],
        ], $javob->json('departments'));
    }

    public function test_token_bilan_ham_ishlaydi(): void
    {
        $bolim = Department::factory()->create();
        $user = $this->apiUser($bolim->id);

        $token = $this->postJson('/api/auth/token', ['email' => $user->email, 'password' => self::PAROL])
            ->assertCreated()
            ->json('token');
        $this->app['auth']->forgetGuards();

        $this->getJson(self::URL, ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('departments.0.id', $bolim->id);
    }

    /** O'z bo'limi: bo'lim ma'lumoti va xodimlari (integratsiya ro'yxatidagi maydonlar, rasmsiz). */
    public function test_oz_bolimi_xodimlari_bilan_qaytadi(): void
    {
        $agentlik = Department::factory()->create(['name' => 'Agentlik']);
        $fond = Department::factory()->create();
        $guruh = Group::factory()->create(['department_id' => $agentlik->id]);
        $birinchi = Employee::factory()->create([
            'name' => 'Aminov Sabur Muxtarovich',
            'card' => '32610883420049',
            'gender' => 1,
            'position' => 'Hisobchi',
            'department_id' => $agentlik->id,
            'group_id' => $guruh->id,
            'valid_from_dt' => '2026-12-01 00:00:00',
            'valid_to_dt' => '2027-12-01 23:59:59',
        ]);
        $ikkinchi = Employee::factory()->create(['department_id' => $agentlik->id]);
        Employee::factory()->create(['department_id' => $fond->id]);

        $javob = $this->getJson(self::URL.'/'.$agentlik->id, $this->basic($this->apiUser($agentlik->id)))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('department', ['id' => $agentlik->id, 'name' => 'Agentlik', 'employees_count' => 2, 'groups_count' => 1])
            ->assertJsonPath('count', 2)
            ->assertJsonPath('total', 2)
            ->assertJsonPath('page', 1)
            ->assertJsonPath('limit', 200)
            ->assertJsonPath('has_more', false);

        $this->assertSame([$birinchi->id, $ikkinchi->id], array_column($javob->json('employees'), 'id'));
        $this->assertSame([
            'id' => $birinchi->id,
            'jshshir' => '32610883420049',
            'fish' => 'Aminov Sabur Muxtarovich',
            'last_name' => 'Aminov',
            'first_name' => 'Sabur',
            'middle_name' => 'Muxtarovich',
            'gender' => 1,
            'position' => 'Hisobchi',
            'department_id' => $agentlik->id,
            'group_id' => $guruh->id,
            'valid_from' => '2026-12-01 00:00:00',
            'valid_to' => '2027-12-01 23:59:59',
        ], $javob->json('employees.0'));
    }

    public function test_bolim_xodimlari_qidiruv_holat_va_sahifalash_bilan(): void
    {
        $this->travelTo('2027-01-10 12:00:00');
        $bolim = Department::factory()->create();
        $user = $this->apiUser($bolim->id);
        $tugagan = Employee::factory()->create(['name' => 'Aliyev Bobur', 'department_id' => $bolim->id, 'valid_from_dt' => '2026-01-01', 'valid_to_dt' => '2027-01-01']);
        Employee::factory()->create(['name' => 'Aliyeva Nodira', 'department_id' => $bolim->id, 'valid_from_dt' => '2026-01-01', 'valid_to_dt' => '2027-12-01']);
        Employee::factory()->create(['name' => 'Karimov Sardor', 'department_id' => $bolim->id, 'valid_from_dt' => '2026-01-01', 'valid_to_dt' => '2027-12-01']);

        $this->getJson(self::URL.'/'.$bolim->id.'?search=Aliyev&limit=1', $this->basic($user))
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('total', 2)
            ->assertJsonPath('has_more', true);

        $this->getJson(self::URL.'/'.$bolim->id.'?status=expired', $this->basic($user))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('employees.0.id', $tugagan->id);

        $this->getJson(self::URL.'/'.$bolim->id.'?limit=0', $this->basic($user))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('limit');
    }

    /** `group_id` — bo'lim ichidagi guruh; boshqa bo'lim guruhi — 403. */
    public function test_bolim_xodimlari_guruh_boyicha_filtrlanadi(): void
    {
        $bolim = Department::factory()->create();
        $guruh = Group::factory()->create(['department_id' => $bolim->id]);
        $guruhdagi = Employee::factory()->create(['department_id' => $bolim->id, 'group_id' => $guruh->id]);
        Employee::factory()->create(['department_id' => $bolim->id, 'group_id' => null]);
        $begonaGuruh = Group::factory()->create();
        Employee::factory()->create(['department_id' => $begonaGuruh->department_id, 'group_id' => $begonaGuruh->id]);
        $user = $this->apiUser($bolim->id);

        $this->getJson(self::URL.'/'.$bolim->id.'?group_id='.$guruh->id, $this->basic($user))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('employees.0.id', $guruhdagi->id);

        $this->getJson(self::URL.'/'.$bolim->id.'?group_id='.$begonaGuruh->id, $this->basic($user))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'OTHER_DEPARTMENT');
    }

    /** Boshqa bo'lim — 403, xodim ma'lumoti yo'q; bunday bo'lim yo'q — 404. */
    public function test_boshqa_bolim_403_yoq_bolim_404(): void
    {
        $bolim = Department::factory()->create();
        $fond = Department::factory()->create();
        Employee::factory()->create(['card' => '42201995510012', 'department_id' => $fond->id]);
        $user = $this->apiUser($bolim->id);

        $javob = $this->getJson(self::URL.'/'.$fond->id, $this->basic($user))
            ->assertForbidden()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('error.code', 'OTHER_DEPARTMENT');
        $this->assertStringNotContainsString('42201995510012', $javob->getContent());

        $this->getJson(self::URL.'/999999', $this->basic($user))
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');
    }

    public function test_loginsiz_401_ruxsatsiz_va_bolimsiz_403(): void
    {
        $bolim = Department::factory()->create();

        $this->getJson(self::URL)->assertUnauthorized();
        $this->kodBilan($this->apiUser($bolim->id, ['Parking API']), 'FORBIDDEN');
        $this->kodBilan($this->apiUser(null), 'NO_DEPARTMENT');
    }

    /** Super-admin (bo'limsiz): hamma bo'limlar va istalgan bo'lim xodimlari — faqat o'sha bo'limniki. */
    public function test_super_admin_istalgan_bolim_xodimlarini_oladi(): void
    {
        $agentlik = Department::factory()->create(['name' => 'Agentlik']);
        $fond = Department::factory()->create(['name' => 'Fond']);
        Employee::factory()->create(['department_id' => $agentlik->id]);
        $fondXodimlari = Employee::factory()->count(2)->create(['department_id' => $fond->id]);
        $admin = $this->apiUser(null);
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->getJson(self::URL, $this->basic($admin))->assertOk()->assertJsonPath('count', 2);

        $javob = $this->getJson(self::URL.'/'.$fond->id.'?department_id='.$agentlik->id, $this->basic($admin))
            ->assertOk()
            ->assertJsonPath('department.id', $fond->id)
            ->assertJsonPath('total', 2);

        $this->assertSame($fondXodimlari->pluck('id')->all(), array_column($javob->json('employees'), 'id'));
    }

    private function kodBilan(User $user, string $kod): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->getJson(self::URL, $this->basic($user))
            ->assertForbidden()
            ->assertJsonPath('error.code', $kod);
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
