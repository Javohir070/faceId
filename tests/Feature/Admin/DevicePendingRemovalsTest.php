<?php

namespace Tests\Feature\Admin;

use App\Models\Department;
use App\Models\Device;
use App\Models\DeviceRemoval;
use App\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class DevicePendingRemovalsTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    public function test_device_page_lists_people_waiting_for_removal_without_numbers(): void
    {
        $admin = $this->createUserWithPermissions([config('menu_permissions.resources')['devices']]);
        $device = Device::factory()->create();
        $waiting = $this->removal($device, 'Ali Valiyev', ['last_error' => 'Qurilma javob bermadi']);
        $this->removal($device, 'Vali Aliyev', ['rejections' => DeviceRemoval::REJECTION_LIMIT]);
        $this->removal(Device::factory()->create(), 'Boshqa terminaldagi');

        $this->actingAs($admin)
            ->get(route('admin.devices.show', $device))
            ->assertOk()
            ->assertDontSee($waiting->employee_card)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Devices/Show')
                ->has('pendingRemovals', 2)
                ->where('pendingRemovals.0.name', 'Ali Valiyev')
                ->where('pendingRemovals.0.last_error', 'Qurilma javob bermadi')
                ->where('pendingRemovals.0.rejected', false)
                ->where('pendingRemovals.1.rejected', true)
                ->missing('pendingRemovals.0.employee_card'));
    }

    public function test_re_added_person_is_marked(): void
    {
        $admin = $this->createUserWithPermissions([config('menu_permissions.resources')['devices']]);
        $device = Device::factory()->create();
        Employee::factory()->create(['card' => $this->removal($device, 'Qayta qo‘shilgan')->employee_card]);
        $this->removal($device, 'Ketgan');

        $this->actingAs($admin)
            ->get(route('admin.devices.show', $device))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pendingRemovals.0.readded', true)
                ->where('pendingRemovals.1.readded', false));
    }

    public function test_scoped_user_sees_only_own_department_people(): void
    {
        $own = Department::factory()->create();
        $user = $this->createDepartmentUserWithPermissions($own->id, [config('menu_permissions.resources')['devices']]);
        $device = Device::factory()->create(['user_id' => $user->id]);
        $this->removal($device, 'O‘zimizniki', ['department_id' => $own->id]);
        $this->removal($device, 'Boshqa bo‘lim', ['department_id' => Department::factory()->create()->id]);
        $this->removal($device, 'Bo‘limsiz');

        $this->actingAs($user)
            ->get(route('admin.devices.show', $device))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('pendingRemovals', 1)
                ->where('pendingRemovals.0.name', 'O‘zimizniki'));
    }

    /** @param array<string, mixed> $attributes */
    private function removal(Device $device, string $name, array $attributes = []): DeviceRemoval
    {
        return DeviceRemoval::query()->create([
            'device_id' => $device->id,
            'employee_card' => (string) random_int(30000000000000, 39999999999999),
            'employee_name' => $name,
            'next_attempt_at' => now(),
            ...$attributes,
        ]);
    }
}
