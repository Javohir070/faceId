<?php

namespace Tests\Feature\Hikvision;

use App\Jobs\Hikvision\RemoveHikvisionFacesJob;
use App\Models\Department;
use App\Models\Device;
use App\Models\DeviceRemoval;
use App\Models\Employee;
use App\Models\Face;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Hikvision\DeviceRemovalService;
use App\Services\Hikvision\EmployeePullService;
use App\Services\Hikvision\EmployeeSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class DeviceFaceRemovalTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    private const CARD = '30000000000001';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Queue::fake();
        $this->freezeSecond();
    }

    public function test_clearing_face_removes_it_from_devices_in_the_same_request(): void
    {
        $this->terminal(faceLeft: false);
        $employee = $this->employeeOn([$this->device('Kirish'), $this->device('Chiqish')]);

        $this->clearFace($employee)->assertSessionHas('success', 'Xodim muvaffaqiyatli yangilandi. '
            .'Yuzi 2 ta terminaldan olib tashlandi. '
            .'O‘zgarishni qurilmaga yuborish uchun Sinxronizatsiya sahifasidan foydalaning.');

        $this->assertDatabaseCount('faces', 0);
        $this->assertDatabaseCount('device_removals', 0);
        $this->assertSame(2, $this->sent('FDDelete'));
        // Xodimning o‘zi terminalda qoladi.
        $this->assertSame(0, $this->sent('UserInfo/Delete'));
        $this->assertSame(2, $employee->devices()->count());
        Queue::assertNothingPushed();
    }

    public function test_offline_device_is_remembered_and_done_later(): void
    {
        $this->terminal(faceLeft: false);
        $offline = $this->device('Kirish 2', ['is_online' => false]);
        $employee = $this->employeeOn([$offline]);

        $this->clearFace($employee)->assertSessionHas('success', 'Xodim muvaffaqiyatli yangilandi. '
            .'Yuzi 1 tasidan hali olib tashlanmadi, tizim o‘zi qayta urinadi: Kirish 2. '
            .'O‘zgarishni qurilmaga yuborish uchun Sinxronizatsiya sahifasidan foydalaning.');
        $this->assertDatabaseHas('device_removals', ['device_id' => $offline->id, 'kind' => 'face']);

        // Xodim tizimda bor bo‘lsa ham yuz o‘chiriladi: bu xodimning o‘zini o‘chirish emas.
        $offline->update(['is_online' => true]);
        $this->travel(61)->seconds();
        $this->assertSame(['removed' => 1, 'failed' => 0], $this->service()->processDue());
        $this->assertSame(0, $this->sent('UserInfo/Delete'));
    }

    public function test_update_without_clearing_face_does_not_touch_devices(): void
    {
        Http::fake();
        $employee = $this->employeeOn([$this->device('Kirish')]);

        $this->clearFace($employee, remove: false)->assertSessionHas('success', 'Xodim muvaffaqiyatli yangilandi. '
            .'O‘zgarishni qurilmaga yuborish uchun Sinxronizatsiya sahifasidan foydalaning.');

        Http::assertNothingSent();
        $this->assertDatabaseCount('faces', 1);
    }

    /** Terminal “OK” desa ham yuz qolgan bo‘lishi mumkin: qayta so‘rab ishonch hosil qilinadi. */
    public function test_face_still_on_device_counts_as_rejected(): void
    {
        $this->terminal(faceLeft: true);
        $removal = $this->faceRemoval($this->device('Kirish'));

        $this->assertSame(0, $this->service()->process([$removal->id])['removed']);
        $this->assertSame(1, $removal->refresh()->rejections);
    }

    public function test_face_already_missing_counts_as_removed_even_if_device_rejects(): void
    {
        $this->terminal(faceLeft: false, deleteStatus: 400);
        $removal = $this->faceRemoval($this->device('Kirish'));

        $this->assertSame(1, $this->service()->process([$removal->id])['removed']);
    }

    public function test_wrong_password_waits_like_for_people(): void
    {
        Http::fake(['*' => Http::response('', 401)]);
        $removal = $this->faceRemoval($this->device('Kirish'));

        $this->service()->process([$removal->id]);

        $this->assertSame([0, 'Terminal login yoki paroli noto‘g‘ri'], [$removal->refresh()->rejections, $removal->last_error]);
    }

    public function test_device_that_does_not_answer_is_retried(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28'));
        $removal = $this->faceRemoval($this->device('Kirish'));

        $this->service()->process([$removal->id]);

        $this->assertTrue($removal->refresh()->next_attempt_at->equalTo(now()->addMinute()));
    }

    public function test_sending_employee_with_new_face_cancels_face_removal(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $device = $this->device('Kirish');
        $employee = $this->employeeOn([$device]);
        $removal = $this->faceRemoval($device);

        $this->assertSame('success', app(EmployeeSyncService::class)->transferOne($device, $employee)['status']);

        $this->assertModelMissing($removal);
    }

    public function test_running_sync_does_not_write_back_a_cleared_face(): void
    {
        Http::fake();
        $device = $this->device('Kirish');
        $employee = $this->employeeOn([$device])->load('face');
        Face::query()->delete();

        app(EmployeeSyncService::class)->transferOne($device, $employee);

        Http::assertNothingSent();
    }

    public function test_face_cleared_while_being_written_is_removed_again(): void
    {
        $device = $this->device('Kirish');
        $employee = $this->employeeOn([]);
        Http::fake(function () {
            Face::query()->delete();

            return Http::response('', 200);
        });

        app(EmployeeSyncService::class)->transferOne($device, $employee);

        $this->assertDatabaseHas('device_removals', ['device_id' => $device->id, 'employee_card' => self::CARD, 'kind' => 'face']);
    }

    public function test_pull_does_not_bring_back_a_face_waiting_for_removal(): void
    {
        Http::fake([
            '*UserInfo/Search*' => Http::response(['UserInfoSearch' => [
                'responseStatusStrg' => 'OK',
                'UserInfo' => [['employeeNo' => self::CARD, 'name' => 'Ali Valiyev', 'faceURL' => '/LOCALS/face.jpg']],
            ]], 200),
            '*/LOCALS/face.jpg' => Http::response("\xFF\xD8\xFF\xE0".str_repeat('rasm', 10)."\xFF\xD9", 200, ['Content-Type' => 'image/jpeg']),
        ]);
        $device = $this->device('Kirish');
        $employee = $this->employeeOn([$device]);
        $employee->face()->delete();
        $removal = $this->faceRemoval($device);

        app(EmployeePullService::class)->pullDevice($device);
        $this->assertDatabaseCount('faces', 0);

        $removal->delete();
        app(EmployeePullService::class)->pullDevice($device);
        $this->assertDatabaseCount('faces', 1);
    }

    public function test_deleting_employee_closes_waiting_face_removal_too(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $device = $this->device('Kirish');
        $employee = $this->employeeOn([$device]);
        $this->faceRemoval($device);

        $ids = $this->service()->record($employee);
        $this->assertDatabaseCount('device_removals', 2);
        $employee->delete();
        $this->service()->process($ids);

        $this->assertDatabaseCount('device_removals', 0);
    }

    public function test_old_queued_face_job_does_not_remove_a_new_face(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $device = $this->device('Kirish');
        $employee = $this->employeeOn([$device]);
        $job = new RemoveHikvisionFacesJob(self::CARD, [$device->id]);

        $job->handle(app(EmployeeSyncService::class));
        Http::assertNothingSent();

        $employee->face()->delete();
        $job->handle(app(EmployeeSyncService::class));
        $this->assertSame(1, $this->sent('FDDelete'));
    }

    public function test_device_page_shows_waiting_face_as_face(): void
    {
        Http::fake();
        $device = $this->device('Kirish');
        $this->employeeOn([$device]);
        $this->faceRemoval($device);

        $this->actingAs($this->admin())
            ->get(route('admin.devices.show', $device))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pendingRemovals.0.kind', 'face')
                // Yuzda “qayta qo‘shilgan” degan holat yo‘q: xodim tizimda turibdi.
                ->where('pendingRemovals.0.readded', false));
    }

    /** Yuzni o‘chirish va “yuz bormi?” so‘roviga javob beradigan terminal. */
    private function terminal(bool $faceLeft, int $deleteStatus = 200): void
    {
        Http::fake([
            '*FDDelete*' => Http::response('', $deleteStatus),
            '*FDSearch*' => fn (Request $request) => Http::response($faceLeft
                ? ['responseStatusStrg' => 'OK', 'totalMatches' => 1, 'MatchList' => [['FPID' => data_get($request->data(), 'FPID')]]]
                : ['responseStatusStrg' => 'NO MATCH', 'totalMatches' => 0], 200),
        ]);
    }

    private function clearFace(Employee $employee, bool $remove = true): TestResponse
    {
        return $this->actingAs($this->admin())->put(route('admin.employees.update', $employee), [
            'last_name' => $employee->last_name ?: 'Valiyev',
            'first_name' => $employee->first_name ?: 'Ali',
            'card' => $employee->card,
            'gender' => Employee::GENDER_MALE,
            'department_id' => $employee->department_id,
            'schedule_id' => $employee->schedule_id,
            'valid_from_dt' => '2026-01-01 00:00:00',
            'valid_to_dt' => '2030-01-01 00:00:00',
            'remove_face' => $remove,
        ])->assertSessionHasNoErrors();
    }

    private function admin(): User
    {
        return $this->createUserWithPermissions([
            config('menu_permissions.resources')['employees'],
            config('menu_permissions.resources')['devices'],
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function device(string $name, array $attributes = []): Device
    {
        return Device::factory()->create(['name' => $name, 'is_online' => true, ...$attributes]);
    }

    /** @param list<Device> $devices */
    private function employeeOn(array $devices): Employee
    {
        $employee = Employee::factory()->create([
            'card' => self::CARD,
            'department_id' => Department::factory(),
            'schedule_id' => Schedule::factory(),
        ]);
        Face::query()->create(['employee_id' => $employee->id, 'face' => base64_encode('rasm')]);
        $employee->devices()->attach(collect($devices)->pluck('id')->all(), ['synced_at' => now()]);

        return $employee;
    }

    private function faceRemoval(Device $device): DeviceRemoval
    {
        return DeviceRemoval::query()->create([
            'device_id' => $device->id,
            'kind' => DeviceRemoval::KIND_FACE,
            'employee_card' => self::CARD,
            'employee_name' => 'Ali Valiyev',
            'next_attempt_at' => now(),
        ]);
    }

    private function sent(string $path): int
    {
        return Http::recorded(fn (Request $request): bool => str_contains($request->url(), $path))->count();
    }

    private function service(): DeviceRemovalService
    {
        return app(DeviceRemovalService::class);
    }
}
