<?php

namespace Tests\Feature\Admin;

use App\Models\Category;
use App\Models\Department;
use App\Models\Device;
use App\Models\Employee;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class ReportPullPageTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    public function test_authorized_user_can_view_pull_page(): void
    {
        $admin = $this->createUserWithPermissions([
            config('menu_permissions.resources')['reports-pull'],
        ]);

        Device::factory()->create(['name' => 'Kirish 1']);

        $this->actingAs($admin)
            ->get(route('admin.reports.pull'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Reports/Pull')
                ->has('devices', 1)
                ->where('devices.0.name', 'Kirish 1'));
    }

    public function test_pull_imports_events_without_duplicates(): void
    {
        Http::fake([
            '*AcsEvent*' => Http::response([
                'AcsEvent' => [
                    'searchID' => 'biocontrol-search',
                    'responseStatusStrg' => 'OK',
                    'numOfMatches' => 1,
                    'InfoList' => [
                        [
                            'major' => 5,
                            'minor' => 75,
                            'time' => '2026-07-21T15:07:56+05:00',
                            'employeeNoString' => '123741',
                            'name' => 'Qayumov Javohir',
                            'currentVerifyMode' => 'face',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $admin = $this->createUserWithPermissions([
            config('menu_permissions.resources')['reports-pull'],
            config('menu_permissions.resources')['reports'],
        ]);

        $owner = User::factory()->create();
        $category = Category::factory()->create();

        $device = Device::factory()->create([
            'user_id' => $owner->id,
            'category_id' => $category->id,
            'ip_address' => '192.168.100.115',
            'port' => 80,
            'type' => Device::TYPE_ENTRY,
            'is_online' => true,
        ]);

        Employee::factory()->create([
            'name' => 'Qayumov Javohir',
            'card' => '123741',
        ]);

        $payload = ['device_id' => $device->id, 'date' => '2026-07-21'];

        $this->actingAs($admin)
            ->postJson(route('admin.reports.pull-one'), $payload)
            ->assertOk()
            ->assertJson([
                'status' => 'success',
                'device_id' => $device->id,
                'device_name' => $device->name,
                'device_ip' => '192.168.100.115',
                'date' => '2026-07-21',
                'imported' => 1,
                'duplicates' => 0,
                'invalid' => 0,
                'next_position' => null,
            ]);

        // Faqat so‘ralgan kun olinadi.
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'AcsEvent')
            && str_starts_with((string) data_get($request->data(), 'AcsEventCond.startTime'), '2026-07-21T00:00:00')
            && str_starts_with((string) data_get($request->data(), 'AcsEventCond.endTime'), '2026-07-21T23:59:59'));

        $this->assertDatabaseCount('reports', 1);
        $this->assertDatabaseHas('reports', [
            'employee_name' => 'Qayumov Javohir',
            'type' => Report::TYPE_ENTRY,
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.reports.pull-one'), $payload)
            ->assertOk()
            ->assertJson(['status' => 'success', 'imported' => 0, 'duplicates' => 1]);

        $this->assertDatabaseCount('reports', 1);
        $this->assertDatabaseCount('access_controller_events', 1);
    }

    public function test_unauthorized_user_cannot_access_pull_page(): void
    {
        $user = $this->createUserWithPermissions([
            config('menu_permissions.home'),
        ]);

        $this->actingAs($user)
            ->get(route('admin.reports.pull'))
            ->assertForbidden();

        $this->actingAs($user)
            ->postJson(route('admin.reports.pull-one'), [
                'device_id' => Device::factory()->create()->id,
                'date' => '2026-08-05',
            ])
            ->assertForbidden();
    }

    public function test_user_pulls_events_only_from_own_devices(): void
    {
        Http::fake();

        $user = $this->createDepartmentUserWithPermissions(Department::factory()->create()->id, [
            config('menu_permissions.resources')['reports-pull'],
        ]);

        $created = Device::factory()->create(['name' => 'O‘zi qo‘shgan', 'user_id' => $user->id]);
        $linked = Device::factory()->create(['name' => 'Biriktirilgan', 'user_id' => User::factory()]);
        $linked->users()->attach($user->id);
        $foreign = Device::factory()->create(['name' => 'Begona', 'user_id' => User::factory()]);

        $this->actingAs($user)
            ->get(route('admin.reports.pull'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('devices', 2)
                ->where('devices', fn ($devices) => collect($devices)->pluck('id')->sort()->values()->all()
                    === collect([$created->id, $linked->id])->sort()->values()->all()));

        $this->actingAs($user)
            ->postJson(route('admin.reports.pull-one'), ['device_id' => $foreign->id, 'date' => '2026-08-05'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('device_id');

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'AcsEvent'));
    }

    public function test_pull_page_lists_only_categories_of_own_devices(): void
    {
        $user = $this->createDepartmentUserWithPermissions(Department::factory()->create()->id, [
            config('menu_permissions.resources')['reports-pull'],
        ]);

        $own = Category::factory()->create(['name' => 'O‘z kategoriyasi']);
        Device::factory()->create(['user_id' => $user->id, 'category_id' => $own->id]);
        Device::factory()->create([
            'user_id' => User::factory(),
            'category_id' => Category::factory()->create(['name' => 'Begona kategoriya']),
        ]);

        $this->actingAs($user)
            ->get(route('admin.reports.pull'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('categories', 1)
                ->where('categories.0.id', $own->id));
    }

    public function test_user_without_reports_permission_can_pull(): void
    {
        Http::fake(['*AcsEvent*' => Http::response([
            'AcsEvent' => ['searchID' => 'biocontrol-search', 'responseStatusStrg' => 'OK', 'numOfMatches' => 0, 'InfoList' => []],
        ], 200)]);

        $user = $this->createDepartmentUserWithPermissions(Department::factory()->create()->id, [
            config('menu_permissions.resources')['reports-pull'],
        ]);
        $device = Device::factory()->create(['user_id' => $user->id, 'is_online' => true]);

        $this->actingAs($user)
            ->postJson(route('admin.reports.pull-one'), ['device_id' => $device->id, 'date' => '2026-08-05'])
            ->assertOk()
            ->assertJson(['status' => 'success', 'imported' => 0]);
    }

    public function test_pull_requests_all_access_minors_with_stable_search_id_and_paginates(): void
    {
        Http::fake(function (Request $request) {
            $body = $request->data();
            $position = (int) data_get($body, 'AcsEventCond.searchResultPosition', 0);
            $searchId = (string) data_get($body, 'AcsEventCond.searchID', '');

            if ($position === 0) {
                return Http::response([
                    'AcsEvent' => [
                        'searchID' => $searchId,
                        'responseStatusStrg' => 'MORE',
                        'numOfMatches' => 1,
                        'InfoList' => [[
                            'major' => 5,
                            'minor' => 1,
                            'time' => '2026-08-05T09:00:00+05:00',
                            'employeeNoString' => '1001',
                            'cardNo' => '1001',
                            'name' => 'Card User',
                            'currentVerifyMode' => 'card',
                        ]],
                    ],
                ], 200);
            }

            return Http::response([
                'AcsEvent' => [
                    'searchID' => $searchId,
                    'responseStatusStrg' => 'OK',
                    'numOfMatches' => 1,
                    'InfoList' => [[
                        'major' => 5,
                        'minor' => 75,
                        'time' => '2026-08-05T10:00:00+05:00',
                        'cardNo' => '2002',
                        'name' => 'Face Card Only',
                        'currentVerifyMode' => 'face',
                    ]],
                ],
            ], 200);
        });

        $admin = $this->createUserWithPermissions([
            config('menu_permissions.resources')['reports-pull'],
        ]);

        $device = Device::factory()->create([
            'user_id' => User::factory(),
            'category_id' => Category::factory(),
            'ip_address' => '192.168.100.200',
            'is_online' => true,
        ]);

        Employee::factory()->create(['card' => '1001', 'name' => 'Card User']);
        Employee::factory()->create(['card' => '2002', 'name' => 'Face Card Only']);

        $this->actingAs($admin)
            ->postJson(route('admin.reports.pull-one'), ['device_id' => $device->id, 'date' => '2026-08-05'])
            ->assertOk()
            ->assertJson(['imported' => 2]);

        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), 'AcsEvent')) {
                return false;
            }

            $cond = $request->data()['AcsEventCond'] ?? [];

            return (int) ($cond['major'] ?? -1) === 5
                && (int) ($cond['minor'] ?? -1) === 0
                && isset($cond['searchID'])
                && $cond['searchID'] !== '';
        });

        $searchIds = [];
        Http::recorded(function (Request $request) use (&$searchIds): void {
            if (! str_contains($request->url(), 'AcsEvent')) {
                return;
            }
            $searchIds[] = data_get($request->data(), 'AcsEventCond.searchID');
        });

        $this->assertCount(2, $searchIds);
        $this->assertSame($searchIds[0], $searchIds[1]);
        $this->assertDatabaseCount('reports', 2);
        $this->assertDatabaseHas('reports', ['employee_name' => 'Card User']);
        $this->assertDatabaseHas('reports', ['employee_name' => 'Face Card Only']);
    }

    public function test_pull_continues_past_old_page_limit_and_separates_invalid_skips(): void
    {
        $page = 0;

        Http::fake(function (Request $request) use (&$page) {
            if (! str_contains($request->url(), 'AcsEvent')) {
                return Http::response([], 404);
            }

            $cond = $request->data()['AcsEventCond'] ?? [];
            $this->assertSame(30, (int) ($cond['maxResults'] ?? 0));
            $this->assertSame(0, (int) ($cond['minor'] ?? -1));
            $this->assertMatchesRegularExpression('/[+-]\d{2}:\d{2}$/', (string) ($cond['startTime'] ?? ''));

            $position = (int) ($cond['searchResultPosition'] ?? 0);
            $page = intdiv($position, 30);

            // 105 pages * 30 = 3150 events (> old 100-page / 3000 cap)
            if ($page >= 105) {
                return Http::response([
                    'AcsEvent' => [
                        'responseStatusStrg' => 'OK',
                        'totalMatches' => 3150,
                        'numOfMatches' => 0,
                        'InfoList' => [],
                    ],
                ], 200);
            }

            $items = [];
            for ($i = 0; $i < 30; $i++) {
                $n = ($page * 30) + $i;
                if ($i % 3 === 0) {
                    $items[] = [
                        'major' => 5,
                        'minor' => 21,
                        'time' => sprintf('2026-08-05T%02d:%02d:00+05:00', $n % 24, $n % 60),
                    ];
                } else {
                    $items[] = [
                        'major' => 5,
                        'minor' => 75,
                        'time' => sprintf('2026-08-05T%02d:%02d:%02d+05:00', $n % 24, $n % 60, $n % 60),
                        'employeeNoString' => (string) (10000 + $n),
                        'name' => 'User '.$n,
                    ];
                }
            }

            return Http::response([
                'AcsEvent' => [
                    'searchID' => $cond['searchID'] ?? '',
                    'responseStatusStrg' => $page >= 104 ? 'OK' : 'MORE',
                    'totalMatches' => 3150,
                    'numOfMatches' => 30,
                    'InfoList' => $items,
                ],
            ], 200);
        });

        $admin = $this->createUserWithPermissions([
            config('menu_permissions.resources')['reports-pull'],
        ]);

        $device = Device::factory()->create([
            'user_id' => User::factory(),
            'category_id' => Category::factory(),
            'ip_address' => '192.168.100.201',
            'is_online' => true,
        ]);

        // Soat to‘xtatiladi: sekin mashinada ham vaqt chegarasi ishga tushmasin.
        $this->freezeTime();

        $this->actingAs($admin)
            ->postJson(route('admin.reports.pull-one'), ['device_id' => $device->id, 'date' => '2026-08-05'])
            ->assertOk()
            ->assertJson(['status' => 'success', 'imported' => 2100, 'invalid' => 1050, 'next_position' => null]);

        // 105 pages * 20 identity events = 2100 imported (10 noise per page skipped)
        $this->assertDatabaseCount('reports', 2100);
        $this->assertGreaterThan(100, $page);
    }

    public function test_long_day_stops_at_time_limit_and_continues_from_next_position(): void
    {
        $this->freezeTime();

        // 5 sahifa × 30 ta; terminal har sahifaga 15 soniyada javob beradi.
        Http::fake(function (Request $request) {
            $this->travel(15)->seconds();

            $position = (int) data_get($request->data(), 'AcsEventCond.searchResultPosition', 0);
            $items = [];

            for ($n = $position; $n < min($position + 30, 150); $n++) {
                $items[] = [
                    'major' => 5,
                    'minor' => 75,
                    'time' => sprintf('2026-08-05T09:%02d:%02d+05:00', intdiv($n, 60), $n % 60),
                    'employeeNoString' => (string) (20000 + $n),
                    'name' => 'User '.$n,
                ];
            }

            return Http::response(['AcsEvent' => [
                'responseStatusStrg' => $position + 30 >= 150 ? 'OK' : 'MORE',
                'totalMatches' => 150,
                'numOfMatches' => count($items),
                'InfoList' => $items,
            ]], 200);
        });

        $admin = $this->createUserWithPermissions([
            config('menu_permissions.resources')['reports-pull'],
        ]);
        $device = Device::factory()->create(['is_online' => true]);

        $positions = [];
        $position = 0;

        while ($position !== null) {
            $positions[] = $position;
            $position = $this->actingAs($admin)
                ->postJson(route('admin.reports.pull-one'), [
                    'device_id' => $device->id,
                    'date' => '2026-08-05',
                    'position' => $position,
                ])
                ->assertOk()
                ->assertJson(['status' => 'success', 'duplicates' => 0])
                ->json('next_position');
        }

        // Har so‘rov 2 sahifadan keyin (30 soniya > 20) to‘xtaydi, hech bir event tushib qolmaydi.
        $this->assertSame([0, 60, 120], $positions);
        $this->assertDatabaseCount('reports', 150);

        $searchIds = Http::recorded()
            ->map(fn (array $pair) => data_get($pair[0]->data(), 'AcsEventCond.searchID'))
            ->unique();
        $this->assertCount(1, $searchIds);
    }

    public function test_unreachable_device_returns_failed_with_reason(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        $admin = $this->createUserWithPermissions([
            config('menu_permissions.resources')['reports-pull'],
        ]);
        $device = Device::factory()->create(['name' => 'Kirish', 'is_online' => true]);

        $response = $this->actingAs($admin)
            ->postJson(route('admin.reports.pull-one'), ['device_id' => $device->id, 'date' => '2026-08-05'])
            ->assertOk()
            ->assertJson([
                'status' => 'failed',
                'device_name' => 'Kirish',
                'date' => '2026-08-05',
                'imported' => 0,
                'next_position' => null,
            ]);

        $this->assertStringContainsString('Qurilma javob bermadi', $response->json('message'));
    }

    public function test_device_without_credentials_is_not_called(): void
    {
        Http::fake();

        $admin = $this->createUserWithPermissions([
            config('menu_permissions.resources')['reports-pull'],
        ]);
        $device = Device::factory()->create(['user' => '', 'password' => '']);

        $this->actingAs($admin)
            ->postJson(route('admin.reports.pull-one'), ['device_id' => $device->id, 'date' => '2026-08-05'])
            ->assertOk()
            ->assertJson(['status' => 'failed', 'message' => 'Login/parol sozlanmagan']);

        Http::assertNothingSent();
    }

    public function test_future_day_is_rejected(): void
    {
        Http::fake();

        $admin = $this->createUserWithPermissions([
            config('menu_permissions.resources')['reports-pull'],
        ]);
        $device = Device::factory()->create();

        $this->actingAs($admin)
            ->postJson(route('admin.reports.pull-one'), [
                'device_id' => $device->id,
                'date' => now()->addDay()->toDateString(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('date');

        Http::assertNothingSent();
    }

    public function test_scoped_user_pull_links_other_department_events_to_their_employee(): void
    {
        Http::fake([
            '*AcsEvent*' => Http::response([
                'AcsEvent' => [
                    'searchID' => 'biocontrol-search',
                    'responseStatusStrg' => 'OK',
                    'numOfMatches' => 1,
                    'InfoList' => [
                        [
                            'major' => 5,
                            'minor' => 75,
                            'time' => '2026-07-21T09:05:00+05:00',
                            'employeeNoString' => '66001',
                            'name' => 'Boshqa Xodim',
                            'currentVerifyMode' => 'face',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $own = Department::factory()->create();
        $other = Department::factory()->create();
        $otherEmployee = Employee::factory()->create([
            'card' => '66001',
            'department_id' => $other->id,
        ]);

        $user = $this->createDepartmentUserWithPermissions($own->id, [
            config('menu_permissions.resources')['reports-pull'],
        ]);

        $device = Device::factory()->create([
            'user_id' => User::factory(),
            'category_id' => Category::factory(),
            'type' => Device::TYPE_ENTRY,
            'is_online' => true,
        ]);
        // Bo‘lim foydalanuvchisi faqat o‘ziga bog‘langan qurilmadan tortadi.
        $device->users()->attach($user->id);

        $this->actingAs($user)
            ->postJson(route('admin.reports.pull-one'), ['device_id' => $device->id, 'date' => '2026-07-21'])
            ->assertOk();

        $this->assertDatabaseCount('reports', 1);
        $this->assertDatabaseHas('reports', [
            'employee_id' => $otherEmployee->id,
            'department_id' => $other->id,
            'device_id' => $device->id,
        ]);
    }
}
