<?php

namespace Tests\Feature\Admin;

use App\Enums\NoteType;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Note;
use App\Models\Report;
use App\Models\Schedule;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class AttendancePageTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-23 12:00:00'));
    }

    public function test_page_requires_attendance_permission(): void
    {
        $this->assertTrue(Permission::query()->where('name', 'Davomat')->exists());

        $user = $this->createUserWithPermissions([config('menu_permissions.resources')['reports']]);

        $this->actingAs($user)->get(route('admin.attendance.index'))->assertForbidden();
    }

    public function test_page_renders_grid_and_stats(): void
    {
        $employee = $this->employee();
        $this->punch($employee, '2026-10-22 08:00', 'in');
        $this->punch($employee, '2026-10-22 18:00', 'out');

        $this->actingAs($this->admin())
            ->get(route('admin.attendance.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Attendance/Index')
                ->where('period.label', '12.10 – 23.10.2026')
                ->where('period.type', '2weeks')
                ->has('days', 10)
                ->has('rows.data', 1)
                ->has('rows.data.0.cells', 10)
                ->where('rows.data.0.name', $employee->name)
                ->where('stats.on_time', 1)
                ->where('department_counts.'.$employee->department_id, 1)
                ->where('day', null));
    }

    public function test_filters_by_department_and_search(): void
    {
        $it = Department::factory()->create(['name' => 'IT']);
        $hr = Department::factory()->create(['name' => 'Kadrlar']);
        $this->employee(['name' => 'Ali Valiyev', 'department_id' => $it->id]);
        $this->employee(['name' => 'Olim Karimov', 'department_id' => $hr->id]);

        $admin = $this->admin();

        $this->actingAs($admin)
            ->get(route('admin.attendance.index', ['department_id' => $hr->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows.data', 1)
                ->where('rows.data.0.name', 'Olim Karimov'));

        $this->actingAs($admin)
            ->get(route('admin.attendance.index', ['search' => 'Vali']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows.data', 1)
                ->where('rows.data.0.name', 'Ali Valiyev'));
    }

    public function test_rows_are_paginated_by_fifty(): void
    {
        $department = Department::factory()->create();
        $schedule = $this->schedule();
        Employee::factory()->count(51)->create([
            'department_id' => $department->id,
            'schedule_id' => $schedule->id,
            'valid_from_dt' => '2026-01-01 00:00:00',
            'valid_to_dt' => '2027-12-31 00:00:00',
        ]);

        $admin = $this->admin();

        $this->actingAs($admin)
            ->get(route('admin.attendance.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows.data', 50)
                ->where('rows.total', 51)
                ->where('stats.absent', 51 * 9));

        $this->actingAs($admin)
            ->get(route('admin.attendance.index', ['page' => 2]))
            ->assertInertia(fn (Assert $page) => $page->has('rows.data', 1));
    }

    public function test_page_change_and_search_reuse_totals_and_read_only_page_punches(): void
    {
        $department = Department::factory()->create();
        $schedule = $this->schedule();
        Employee::factory()->count(50)->create([
            'department_id' => $department->id,
            'schedule_id' => $schedule->id,
            'valid_from_dt' => '2026-01-01 00:00:00',
            'valid_to_dt' => '2027-12-31 00:00:00',
        ]);
        $target = $this->employee(['name' => 'Zzz Qidiruvov', 'department_id' => $department->id]);
        $this->punch($target, '2026-10-22 08:00', 'in');
        $this->punch($target, '2026-10-22 18:00', 'out');

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.attendance.index'))->assertOk();

        // Keyingi so‘rovlarda o‘tishlar faqat sahifadagi xodimlar uchun o‘qiladi; statistika keshdagi hissalardan.
        $punchQueries = [];
        DB::listen(function (QueryExecuted $query) use (&$punchQueries): void {
            if (str_contains($query->sql, 'from "reports"')) {
                $punchQueries[] = array_slice($query->bindings, 0, -2);
            }
        });

        $this->actingAs($admin)
            ->get(route('admin.attendance.index', ['page' => 2]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows.data', 1)
                ->where('rows.data.0.id', $target->id)
                ->where('rows.total', 51)
                ->where('stats.absent', 50 * 9 + 8)
                ->where('stats.on_time', 1)
                ->where('department_counts.'.$department->id, 51));
        $this->assertSame([[$target->id]], $punchQueries);

        $punchQueries = [];
        $this->actingAs($admin)
            ->get(route('admin.attendance.index', ['search' => 'Qidiruv']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows.data', 1)
                ->where('rows.total', 1)
                ->where('stats.absent', 8)
                ->where('stats.on_time', 1)
                ->where('department_counts', [$department->id => 1]));
        $this->assertSame([[$target->id]], $punchQueries);
    }

    public function test_new_note_is_counted_without_waiting_for_cache(): void
    {
        $employee = $this->employee();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get(route('admin.attendance.index'))
            ->assertInertia(fn (Assert $page) => $page->where('stats.absent', 9)->where('stats.excused', 0));

        Note::factory()->create(['employee_id' => $employee->id, 'dt' => '2026-10-21', 'type' => NoteType::Absent]);

        $this->actingAs($admin)
            ->get(route('admin.attendance.index'))
            ->assertInertia(fn (Assert $page) => $page->where('stats.absent', 8)->where('stats.excused', 1));
    }

    public function test_other_period_of_same_type_is_not_served_from_cache(): void
    {
        $this->employee(['valid_from_dt' => '2026-10-12 00:00:00']);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get(route('admin.attendance.index'))
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)->where('stats.absent', 9));

        $this->actingAs($admin)
            ->get(route('admin.attendance.index', ['date' => '2026-10-09']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('period.label', '28.09 – 09.10.2026')
                ->where('rows.total', 0)
                ->where('stats.absent', 0));
    }

    public function test_department_user_does_not_get_cached_totals_of_all_departments(): void
    {
        $own = Department::factory()->create();
        $other = Department::factory()->create();
        $this->employee(['department_id' => $own->id]);
        $this->employee(['department_id' => $other->id]);

        $this->actingAs($this->admin())
            ->get(route('admin.attendance.index'))
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 2)->where('stats.absent', 18));

        $user = $this->createDepartmentUserWithPermissions($own->id, [config('menu_permissions.resources')['attendance']]);

        $this->actingAs($user)
            ->get(route('admin.attendance.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.total', 1)
                ->where('stats.absent', 9)
                ->where('department_counts', [$own->id => 1]));
    }

    public function test_department_user_sees_only_own_department(): void
    {
        $own = Department::factory()->create();
        $other = Department::factory()->create();
        $this->employee(['name' => 'O‘zimniki', 'department_id' => $own->id]);
        $this->employee(['name' => 'Begona', 'department_id' => $other->id]);

        $user = $this->createDepartmentUserWithPermissions($own->id, [config('menu_permissions.resources')['attendance']]);

        $this->actingAs($user)
            ->get(route('admin.attendance.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows.data', 1)
                ->where('rows.data.0.name', 'O‘zimniki'));
    }

    public function test_day_detail_is_returned_for_requested_cell(): void
    {
        $employee = $this->employee();
        $this->punch($employee, '2026-10-22 08:00', 'in');

        $this->actingAs($this->admin())
            ->get(route('admin.attendance.index', ['day_employee_id' => $employee->id, 'day_date' => '2026-10-22']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('day.in', '08:00')
                ->where('day.employee.id', $employee->id));
    }

    public function test_day_detail_has_face_url_only_with_employees_permission(): void
    {
        // Yuz rasmi `admin.employees.face` orqali keladi va u faqat Xodimlar ruxsatini qabul qiladi.
        $employee = $this->employee();
        $employee->face()->create(['face' => base64_encode('rasm')]);
        $query = ['day_employee_id' => $employee->id, 'day_date' => '2026-10-22'];

        $this->actingAs($this->admin())
            ->get(route('admin.attendance.index', $query))
            ->assertInertia(fn (Assert $page) => $page->where('day.employee.face_url', null));

        $this->actingAs($this->createUserWithPermissions([
            config('menu_permissions.resources')['attendance'],
            config('menu_permissions.resources')['employees'],
        ]))
            ->get(route('admin.attendance.index', $query))
            ->assertInertia(fn (Assert $page) => $page->where(
                'day.employee.face_url',
                fn (?string $url): bool => $url !== null && str_contains($url, '/employees/'.$employee->id.'/face?v='),
            ));
    }

    public function test_day_detail_face_url_is_null_without_face(): void
    {
        $employee = $this->employee();

        $this->actingAs($this->createUserWithPermissions([
            config('menu_permissions.resources')['attendance'],
            config('menu_permissions.resources')['employees'],
        ]))
            ->get(route('admin.attendance.index', ['day_employee_id' => $employee->id, 'day_date' => '2026-10-22']))
            ->assertInertia(fn (Assert $page) => $page->where('day.employee.face_url', null));
    }

    public function test_day_detail_respects_department_scope(): void
    {
        $own = Department::factory()->create();
        $other = Department::factory()->create();
        $foreign = $this->employee(['department_id' => $other->id]);
        $this->employee(['department_id' => $own->id]);

        $user = $this->createDepartmentUserWithPermissions($own->id, [config('menu_permissions.resources')['attendance']]);

        $this->actingAs($user)
            ->get(route('admin.attendance.index', ['day_employee_id' => $foreign->id, 'day_date' => '2026-10-22']))
            ->assertInertia(fn (Assert $page) => $page->where('day', null));
    }

    public function test_notes_tab_lists_period_notes(): void
    {
        $employee = $this->employee();
        Note::factory()->create(['employee_id' => $employee->id, 'dt' => '2026-10-16', 'type' => NoteType::LeftEarly]);
        Note::factory()->create(['employee_id' => $employee->id, 'dt' => '2026-09-01', 'type' => NoteType::Absent]);

        $this->actingAs($this->admin())
            ->get(route('admin.attendance.index', ['tab' => 'notes']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('notes.data', 1)
                ->where('notes.data.0.dt', '2026-10-16')
                ->where('notes.data.0.type_label', 'Erta ketdi'));
    }

    public function test_notes_tab_has_own_pagination_and_skips_grid(): void
    {
        $employee = $this->employee();
        // (xodim, sana, tur) unikal — 11 sana × 2 tur
        Note::factory()->count(21)->sequence(fn ($s) => [
            'dt' => '2026-10-'.(12 + $s->index % 11),
            'type' => $s->index < 11 ? NoteType::LeftEarly : NoteType::CameLate,
        ])->create(['employee_id' => $employee->id]);

        $this->actingAs($this->admin())
            ->get(route('admin.attendance.index', ['tab' => 'notes', 'notes_page' => 2]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('notes.current_page', 2)
                ->has('notes.data', 1)
                ->where('rows', null)
                ->where('stats', null));
    }

    public function test_notes_tab_respects_department_and_group_filters(): void
    {
        $it = Department::factory()->create();
        $hr = Department::factory()->create();
        $mine = $this->employee(['department_id' => $it->id]);
        $other = $this->employee(['department_id' => $hr->id]);
        Note::factory()->create(['employee_id' => $mine->id, 'dt' => '2026-10-16', 'type' => NoteType::LeftEarly]);
        Note::factory()->create(['employee_id' => $other->id, 'dt' => '2026-10-16', 'type' => NoteType::Absent]);

        $this->actingAs($this->admin())
            ->get(route('admin.attendance.index', ['tab' => 'notes', 'department_id' => $it->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('notes.data', 1)
                ->where('notes.data.0.employee.id', $mine->id));
    }

    public function test_pagination_links_drop_day_parameters(): void
    {
        $department = Department::factory()->create();
        $schedule = $this->schedule();
        $employees = Employee::factory()->count(51)->create([
            'department_id' => $department->id,
            'schedule_id' => $schedule->id,
            'valid_from_dt' => '2026-01-01 00:00:00',
            'valid_to_dt' => '2027-12-31 00:00:00',
        ]);

        $this->actingAs($this->admin())
            ->get(route('admin.attendance.index', ['day_employee_id' => $employees[0]->id, 'day_date' => '2026-10-22']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.next_page_url', fn (string $url) => ! str_contains($url, 'day_employee_id') && ! str_contains($url, 'day_date')));
    }

    public function test_department_user_cannot_add_note_for_other_department(): void
    {
        $own = Department::factory()->create();
        $other = Department::factory()->create();
        $foreign = $this->employee(['department_id' => $other->id]);
        $user = $this->createDepartmentUserWithPermissions($own->id, [
            config('menu_permissions.resources')['attendance'],
            config('menu_permissions.resources')['notes'],
        ]);

        $this->actingAs($user)
            ->post(route('admin.attendance.notes.store'), [
                'employee_id' => $foreign->id,
                'type' => NoteType::CameLate->value,
                'dt' => '2026-10-21',
                'note' => 'Tirbandlik',
            ])
            ->assertSessionHasErrors('employee_id');

        $this->assertFalse(Note::query()->where('employee_id', $foreign->id)->exists());
    }

    public function test_store_note_redirects_back_with_success(): void
    {
        $employee = $this->employee();
        $from = route('admin.attendance.index', ['date' => '2026-10-23']);

        $this->actingAs($this->admin())
            ->from($from)
            ->post(route('admin.attendance.notes.store'), [
                'employee_id' => $employee->id,
                'type' => NoteType::CameLate->value,
                'dt' => '2026-10-21',
                'note' => 'Tirbandlik',
            ])
            ->assertRedirect($from)
            ->assertSessionHas('success');

        $this->assertTrue(Note::query()->where('employee_id', $employee->id)->whereDate('dt', '2026-10-21')->exists());
    }

    public function test_store_note_requires_notes_permission(): void
    {
        $employee = $this->employee();
        $user = $this->createUserWithPermissions([config('menu_permissions.resources')['attendance']]);

        $this->actingAs($user)
            ->post(route('admin.attendance.notes.store'), [
                'employee_id' => $employee->id,
                'type' => NoteType::CameLate->value,
                'dt' => '2026-10-21',
                'note' => 'Tirbandlik',
            ])
            ->assertForbidden();
    }

    private function admin(): User
    {
        return $this->createUserWithPermissions([
            config('menu_permissions.resources')['attendance'],
            config('menu_permissions.resources')['notes'],
        ]);
    }

    private function schedule(): Schedule
    {
        return Schedule::factory()->create(['enter_time' => '09:00', 'exit_time' => '18:00']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function employee(array $attributes = []): Employee
    {
        return Employee::factory()->create(array_merge([
            'schedule_id' => $this->schedule()->id,
            'valid_from_dt' => '2026-01-01 00:00:00',
            'valid_to_dt' => '2027-12-31 00:00:00',
        ], $attributes));
    }

    /**
     * ReportFactory har yozuvga yangi xodim yaratadi — jadvalda ortiqcha qator chiqmasligi uchun to‘g‘ridan-to‘g‘ri yoziladi.
     */
    private function punch(Employee $employee, string $at, string $direction): void
    {
        Report::query()->create([
            'employee_id' => $employee->id,
            'department_id' => $employee->department_id,
            'employee_name' => $employee->name,
            'type' => $direction === 'in' ? Report::TYPE_ENTRY : Report::TYPE_EXIT,
            'occurred_at' => $at,
        ]);
    }
}
