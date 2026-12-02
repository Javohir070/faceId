<?php

namespace Tests\Feature\Admin;

use App\Jobs\Hikvision\RemoveHikvisionUsersJob;
use App\Models\Department;
use App\Models\Device;
use App\Models\DeviceRemoval;
use App\Models\Employee;
use App\Models\User;
use App\Services\Hikvision\EmployeeSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class EmployeeDeleteFromDevicesTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Queue::fake();
    }

    public function test_deleting_employee_removes_it_from_devices_in_the_same_request(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $employee = $this->employeeOn([$this->device('Kirish'), $this->device('Chiqish')]);
        $this->device('Boshqa terminal');

        $this->actingAs($this->admin())
            ->delete(route('admin.employees.destroy', $employee))
            ->assertRedirect(route('admin.employees.index'))
            ->assertSessionHas('success', 'Xodim o‘chirildi. 2 ta terminaldan olib tashlandi.');

        $this->assertModelMissing($employee);
        $this->assertDatabaseCount('device_removals', 0);
        $this->assertCount(2, $this->deleteCalls());
        Queue::assertNothingPushed();
    }

    public function test_employee_without_devices_is_just_deleted(): void
    {
        Http::fake();
        $employee = Employee::factory()->create();

        $this->actingAs($this->admin())
            ->delete(route('admin.employees.destroy', $employee))
            ->assertSessionHas('success', 'Xodim o‘chirildi.');

        Http::assertNothingSent();
    }

    public function test_offline_device_does_not_stop_deletion_and_is_remembered(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $offline = $this->device('Kirish 2', ['is_online' => false]);
        $employee = $this->employeeOn([$this->device('Kirish 1'), $offline]);

        $this->actingAs($this->admin())
            ->delete(route('admin.employees.destroy', $employee))
            ->assertSessionHas('success', 'Xodim o‘chirildi. 1 ta terminaldan olib tashlandi. '
                .'1 tasidan hali olib tashlanmadi, tizim o‘zi qayta urinadi: Kirish 2.');

        $this->assertModelMissing($employee);
        $this->assertDatabaseHas('device_removals', [
            'device_id' => $offline->id,
            'employee_card' => $employee->card,
            'employee_name' => $employee->name,
        ]);
        $this->assertDatabaseCount('device_removals', 1);
    }

    public function test_scoped_user_deletes_from_hidden_devices_but_does_not_see_their_names(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $department = Department::factory()->create();
        $user = $this->createDepartmentUserWithPermissions($department->id);
        $mine = $this->device('Meniki', ['user_id' => $user->id, 'is_online' => false]);
        $hidden = $this->device('Yashirin', ['is_online' => false]);
        $hiddenOnline = $this->device('Yashirin onlayn');
        $employee = $this->employeeOn([$mine, $hidden, $hiddenOnline], ['department_id' => $department->id]);

        $this->actingAs($user)
            ->delete(route('admin.employees.destroy', $employee))
            ->assertSessionHas('success', 'Xodim o‘chirildi. 1 ta terminaldan olib tashlandi. '
                .'2 tasidan hali olib tashlanmadi, tizim o‘zi qayta urinadi: Meniki.');

        $this->assertCount(1, $this->deleteCalls());
        $this->assertEqualsCanonicalizing([$mine->id, $hidden->id], DeviceRemoval::query()->pluck('device_id')->all());
    }

    public function test_bulk_delete_removes_from_devices_and_reports_counts(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $online = $this->device('Kirish');
        $offline = $this->device('Chiqish', ['is_online' => false]);
        $first = $this->employeeOn([$online, $offline]);
        $second = $this->employeeOn([$online, $offline]);
        $kept = $this->employeeOn([$online]);

        $this->actingAs($this->admin())
            ->from(route('admin.employees.index'))
            ->post(route('admin.employees.bulk-destroy'), ['employee_ids' => [$first->id, $second->id]])
            ->assertRedirect(route('admin.employees.index'))
            ->assertSessionHas('success', '2 ta xodim o‘chirildi. Terminallardan 2 ta yozuv olib tashlandi. '
                .'2 tasi hali olib tashlanmadi, tizim o‘zi qayta urinadi: Chiqish.');

        $this->assertModelExists($kept);
        $this->assertDatabaseCount('device_removals', 2);
        $this->assertDatabaseHas('device_employee', ['employee_id' => $kept->id, 'device_id' => $online->id]);
    }

    public function test_failed_delete_leaves_no_removal_rows(): void
    {
        Http::fake();
        $employee = $this->employeeOn([$this->device('Kirish')]);
        Employee::deleting(fn () => throw new \RuntimeException('Baza xatosi'));

        $this->actingAs($this->admin())
            ->delete(route('admin.employees.destroy', $employee))
            ->assertStatus(500);

        $this->assertModelExists($employee);
        $this->assertDatabaseCount('device_removals', 0);
        Http::assertNothingSent();
    }

    /** Serverda navbatda qolib ketgan eski ish keyinroq bajarilsa, qayta qo‘shilgan xodimga tegmasin. */
    public function test_old_queued_job_does_not_touch_re_added_employee(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $device = $this->device('Kirish');
        $employee = $this->employeeOn([$device], ['card' => '30000000000011']);

        (new RemoveHikvisionUsersJob('30000000000011', [$device->id]))->handle(app(EmployeeSyncService::class));
        Http::assertNothingSent();
        $this->assertModelExists($employee);

        (new RemoveHikvisionUsersJob('30000000000022', [$device->id]))->handle(app(EmployeeSyncService::class));
        $this->assertCount(1, $this->deleteCalls());
    }

    private function admin(): User
    {
        return $this->createUserWithPermissions([config('menu_permissions.resources')['employees']]);
    }

    /** @param array<string, mixed> $attributes */
    private function device(string $name, array $attributes = []): Device
    {
        return Device::factory()->create(['name' => $name, 'is_online' => true, ...$attributes]);
    }

    /**
     * @param  list<Device>  $devices
     * @param  array<string, mixed>  $attributes
     */
    private function employeeOn(array $devices, array $attributes = []): Employee
    {
        $employee = Employee::factory()->create($attributes);
        $employee->devices()->attach(collect($devices)->pluck('id')->all(), ['synced_at' => now()]);

        return $employee;
    }

    /** @return list<string> */
    private function deleteCalls(): array
    {
        return Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'UserInfo/Delete'))
            ->map(fn (array $pair): string => $pair[0]->url())
            ->values()
            ->all();
    }
}
