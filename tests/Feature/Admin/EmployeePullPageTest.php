<?php

namespace Tests\Feature\Admin;

use App\Models\Category;
use App\Models\Department;
use App\Models\Device;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class EmployeePullPageTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    public function test_authorized_user_can_view_employee_pull_page(): void
    {
        $admin = $this->createUserWithPermissions([
            config('menu_permissions.resources')['employees-pull'],
        ]);

        Device::factory()->create(['name' => 'Terminal 1']);

        $this->actingAs($admin)
            ->get(route('admin.employees.pull'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Employees/Pull')
                ->has('devices', 1)
                ->where('devices.0.name', 'Terminal 1'));
    }

    public function test_pull_one_imports_employees_without_duplicates(): void
    {
        Http::fake([
            '*UserInfo/Search*' => Http::response([
                'UserInfoSearch' => [
                    'responseStatusStrg' => 'OK',
                    'UserInfo' => [
                        [
                            'employeeNo' => '44001',
                            'name' => 'Admin Pull User',
                            'Valid' => [
                                'beginTime' => '2026-01-01T00:00:00',
                                'endTime' => '2030-12-31T23:59:59',
                            ],
                        ],
                    ],
                ],
            ], 200),
            '*FDSearch*' => Http::response('', 404),
            '*picture*' => Http::response('', 404),
        ]);

        $admin = $this->createUserWithPermissions([
            config('menu_permissions.resources')['employees-pull'],
        ]);

        $device = Device::factory()->create([
            'user_id' => User::factory(),
            'category_id' => Category::factory(),
            'is_online' => true,
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.employees.pull-one'), ['device_id' => $device->id])
            ->assertOk()
            ->assertJson([
                'status' => 'success',
                'device_id' => $device->id,
                'device_name' => $device->name,
                'device_ip' => $device->ip_address,
                'created' => 1,
                'updated' => 0,
                'linked' => 0,
                'skipped' => 0,
                'faces' => 0,
                'failed' => 0,
                'next_position' => null,
            ]);

        $this->actingAs($admin)
            ->postJson(route('admin.employees.pull-one'), ['device_id' => $device->id])
            ->assertOk()
            ->assertJson(['status' => 'success', 'created' => 0, 'skipped' => 1]);

        $this->assertDatabaseHas('employees', [
            'card' => '44001',
            'name' => 'Admin Pull User',
        ]);
        $this->assertSame(1, Employee::query()->count());
        $this->assertTrue($device->employees()->where('card', '44001')->exists());
    }

    public function test_scoped_user_pull_skips_other_department_card_and_imports_into_own_department(): void
    {
        Http::fake([
            '*UserInfo/Search*' => Http::response([
                'UserInfoSearch' => [
                    'responseStatusStrg' => 'OK',
                    'UserInfo' => [
                        [
                            'employeeNo' => '55001',
                            'name' => 'Qurilmadagi ism',
                            'Valid' => [
                                'beginTime' => '2026-01-01T00:00:00',
                                'endTime' => '2030-12-31T23:59:59',
                            ],
                        ],
                        [
                            'employeeNo' => '55002',
                            'name' => 'Yangi Xodim',
                            'Valid' => [
                                'beginTime' => '2026-01-01T00:00:00',
                                'endTime' => '2030-12-31T23:59:59',
                            ],
                        ],
                    ],
                ],
            ], 200),
            '*FDSearch*' => Http::response('', 404),
            '*picture*' => Http::response('', 404),
        ]);

        $own = Department::factory()->create();
        $other = Department::factory()->create();
        $otherEmployee = Employee::factory()->create([
            'card' => '55001',
            'name' => 'Boshqa bo‘lim xodimi',
            'department_id' => $other->id,
        ]);

        $user = $this->createDepartmentUserWithPermissions($own->id, [
            config('menu_permissions.resources')['employees-pull'],
        ]);

        $device = Device::factory()->create([
            'user_id' => User::factory(),
            'category_id' => Category::factory(),
            'is_online' => true,
        ]);
        // Bo‘lim foydalanuvchisi faqat o‘ziga bog‘langan qurilmadan tortadi.
        $device->users()->attach($user->id);

        $this->actingAs($user)
            ->postJson(route('admin.employees.pull-one'), ['device_id' => $device->id])
            ->assertOk()
            ->assertJson(['status' => 'success', 'created' => 1, 'skipped' => 1]);

        $this->assertDatabaseHas('employees', [
            'id' => $otherEmployee->id,
            'name' => 'Boshqa bo‘lim xodimi',
            'department_id' => $other->id,
        ]);
        $this->assertDatabaseMissing('device_employee', ['employee_id' => $otherEmployee->id]);
        $this->assertDatabaseHas('employees', [
            'card' => '55002',
            'department_id' => $own->id,
        ]);
        $this->assertDatabaseCount('employees', 2);
    }

    public function test_unauthorized_user_cannot_access_employee_pull(): void
    {
        $user = $this->createUserWithPermissions([
            config('menu_permissions.home'),
        ]);

        $this->actingAs($user)
            ->get(route('admin.employees.pull'))
            ->assertForbidden();

        $this->actingAs($user)
            ->postJson(route('admin.employees.pull-one'), ['device_id' => Device::factory()->create()->id])
            ->assertForbidden();
    }

    public function test_scoped_user_cannot_pull_from_foreign_device(): void
    {
        Http::fake();

        $user = $this->createDepartmentUserWithPermissions(Department::factory()->create()->id, [
            config('menu_permissions.resources')['employees-pull'],
        ]);
        $foreign = Device::factory()->create(['user_id' => User::factory()]);

        $this->actingAs($user)
            ->postJson(route('admin.employees.pull-one'), ['device_id' => $foreign->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('device_id');

        Http::assertNothingSent();
    }

    public function test_each_request_takes_one_page_and_returns_next_position(): void
    {
        $this->freezeTime();
        $this->fakeTerminal(70);
        [$admin, $device] = $this->adminAndDevice();

        [$positions, $totals] = $this->pullToEnd($admin, $device);

        $this->assertSame([0, 30, 60], $positions);
        $this->assertSame([70, 70, 70], $totals);
        $this->assertDatabaseCount('employees', 70);
        $this->assertSame(70, $device->employees()->count());
    }

    public function test_page_with_slow_faces_stops_at_time_limit_and_continues_from_next_employee(): void
    {
        $this->freezeTime();
        // Har xodimning yuzi 6 soniyada yuklanadi: so‘rov 2 xodimdan keyin (12 soniya > 10) to‘xtaydi.
        $this->fakeTerminal(5, faceSeconds: 6);
        [$admin, $device] = $this->adminAndDevice();

        [$positions] = $this->pullToEnd($admin, $device);

        $this->assertSame([0, 2, 4], $positions);
        $this->assertDatabaseCount('employees', 5);
        $this->assertDatabaseCount('faces', 5);

        // Hech kim ikki marta yuklanmaydi.
        $faceUrls = Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/face'))
            ->map(fn (array $pair): string => $pair[0]->url());
        $this->assertCount(5, $faceUrls);
        $this->assertCount(5, $faceUrls->unique());
    }

    public function test_user_without_number_is_skipped_and_does_not_shift_position(): void
    {
        Http::fake([
            '*UserInfo/Search*' => Http::response(['UserInfoSearch' => [
                'responseStatusStrg' => 'OK',
                'totalMatches' => 2,
                'UserInfo' => [
                    ['employeeNo' => '', 'name' => 'Raqamsiz'],
                    ['employeeNo' => '7001', 'name' => 'Ali Valiyev'],
                ],
            ]], 200),
            '*' => Http::response('', 404),
        ]);
        [$admin, $device] = $this->adminAndDevice();

        $this->actingAs($admin)
            ->postJson(route('admin.employees.pull-one'), ['device_id' => $device->id])
            ->assertOk()
            ->assertJson(['created' => 1, 'skipped' => 1, 'position' => 2, 'total' => 2, 'next_position' => null]);
    }

    public function test_one_failed_employee_does_not_stop_the_rest(): void
    {
        $this->fakeTerminal(3);
        [$admin, $device] = $this->adminAndDevice();

        Employee::creating(function (Employee $employee): void {
            if ($employee->card === '9001') {
                throw new \RuntimeException('Saqlanmadi');
            }
        });

        $this->actingAs($admin)
            ->postJson(route('admin.employees.pull-one'), ['device_id' => $device->id])
            ->assertOk()
            ->assertJson(['status' => 'success', 'created' => 2, 'failed' => 1, 'next_position' => null]);
    }

    public function test_unreachable_device_returns_failed_with_reason(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));
        [$admin, $device] = $this->adminAndDevice();

        $response = $this->actingAs($admin)
            ->postJson(route('admin.employees.pull-one'), ['device_id' => $device->id, 'position' => 30])
            ->assertOk()
            ->assertJson(['status' => 'failed', 'created' => 0, 'position' => 30, 'next_position' => null]);

        $this->assertStringContainsString('Qurilma javob bermadi', $response->json('message'));
    }

    public function test_device_without_credentials_is_not_called(): void
    {
        Http::fake();
        [$admin] = $this->adminAndDevice();
        $device = Device::factory()->create(['user' => '', 'password' => '']);

        $this->actingAs($admin)
            ->postJson(route('admin.employees.pull-one'), ['device_id' => $device->id])
            ->assertOk()
            ->assertJson(['status' => 'failed', 'message' => 'Login/parol sozlanmagan']);

        Http::assertNothingSent();
    }

    /** Terminalda $count xodim (9000, 9001, …); $faceSeconds berilsa, har birining yuz rasmi shuncha soniyada keladi. */
    private function fakeTerminal(int $count, ?int $faceSeconds = null): void
    {
        Http::fake(function (Request $request) use ($count, $faceSeconds) {
            if (str_contains($request->url(), 'UserInfo/Search')) {
                $position = (int) data_get($request->data(), 'UserInfoSearchCond.searchResultPosition', 0);
                $size = (int) data_get($request->data(), 'UserInfoSearchCond.maxResults', 30);
                $end = min($position + $size, $count);
                $users = [];

                for ($n = $position; $n < $end; $n++) {
                    $users[] = [
                        'employeeNo' => (string) (9000 + $n),
                        'name' => 'Xodim Raqam'.$n,
                        'faceURL' => $faceSeconds !== null ? '/LOCALS/face'.$n.'.jpg' : null,
                    ];
                }

                return Http::response(['UserInfoSearch' => [
                    'responseStatusStrg' => $end < $count ? 'MORE' : 'OK',
                    'numOfMatches' => count($users),
                    'totalMatches' => $count,
                    'UserInfo' => $users,
                ]], 200);
            }

            if ($faceSeconds !== null && str_contains($request->url(), '/LOCALS/face')) {
                $this->travel($faceSeconds)->seconds();

                return Http::response("\xFF\xD8\xFF\xE0".str_repeat(md5($request->url()), 2)."\xFF\xD9", 200, ['Content-Type' => 'image/jpeg']);
            }

            return Http::response('', 404);
        });
    }

    /** @return array{0: User, 1: Device} */
    private function adminAndDevice(): array
    {
        return [
            $this->createUserWithPermissions([config('menu_permissions.resources')['employees-pull']]),
            Device::factory()->create(['is_online' => true]),
        ];
    }

    /**
     * Sahifa kabi `next_position` tugaguncha chaqiradi.
     *
     * @return array{0: list<int>, 1: list<int>} so‘ralgan joylar va har javobdagi jami son
     */
    private function pullToEnd(User $admin, Device $device): array
    {
        $positions = [];
        $totals = [];
        $position = 0;

        while ($position !== null && count($positions) < 20) {
            $positions[] = $position;
            $response = $this->actingAs($admin)
                ->postJson(route('admin.employees.pull-one'), ['device_id' => $device->id, 'position' => $position])
                ->assertOk()
                ->assertJson(['status' => 'success', 'failed' => 0]);
            $totals[] = $response->json('total');
            $position = $response->json('next_position');
        }

        return [$positions, $totals];
    }
}
