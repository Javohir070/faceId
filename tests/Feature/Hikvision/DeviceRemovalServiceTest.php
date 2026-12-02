<?php

namespace Tests\Feature\Hikvision;

use App\Models\Department;
use App\Models\Device;
use App\Models\DeviceRemoval;
use App\Models\Employee;
use App\Models\Face;
use App\Services\Hikvision\DeviceRemovalService;
use App\Services\Hikvision\EmployeePullService;
use App\Services\Hikvision\EmployeeSyncService;
use App\Services\Telegram\TelegramNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Mockery\MockInterface;
use Tests\TestCase;

class DeviceRemovalServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->freezeSecond();
    }

    public function test_record_creates_row_for_each_linked_device_only(): void
    {
        $department = Department::factory()->create();
        $employee = Employee::factory()->create(['card' => '30000000000001', 'department_id' => $department->id]);
        $linked = [$this->device('Kirish'), $this->device('Chiqish')];
        $this->device('Begona');
        $employee->devices()->attach([$linked[0]->id, $linked[1]->id]);

        $ids = $this->service()->record($employee);

        $this->assertCount(2, $ids);
        $this->assertDatabaseCount('device_removals', 2);
        $this->assertDatabaseHas('device_removals', [
            'device_id' => $linked[0]->id,
            'employee_card' => '30000000000001',
            'employee_name' => $employee->name,
            'department_id' => $department->id,
            'attempts' => 0,
        ]);
    }

    public function test_record_again_resets_the_same_row(): void
    {
        $device = $this->device();
        $old = $this->removal($device, ['rejections' => 9, 'attempts' => 9, 'last_error' => 'eski']);
        $employee = Employee::factory()->create(['card' => $old->employee_card]);
        $employee->devices()->attach($device->id);

        $this->assertSame([$old->id], $this->service()->record($employee));

        $old->refresh();
        $this->assertSame([0, 0, null], [$old->attempts, $old->rejections, $old->last_error]);
    }

    public function test_new_rows_are_left_to_the_request_for_a_minute(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $device = $this->device();
        $employee = Employee::factory()->create();
        $employee->devices()->attach($device->id);
        $this->service()->record($employee);
        $employee->delete();

        $this->assertSame(['removed' => 0, 'failed' => 0], $this->service()->processDue());
        Http::assertNothingSent();

        $this->travel(61)->seconds();
        $this->assertSame(['removed' => 1, 'failed' => 0], $this->service()->processDue());
    }

    public function test_success_deletes_the_person_from_device_and_the_row(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $removal = $this->removal($this->device());

        $this->assertSame(['removed' => 1, 'pending' => []], $this->service()->process([$removal->id]));

        $this->assertDatabaseCount('device_removals', 0);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'UserInfo/Delete')
            && data_get($request->data(), 'UserInfoDelCond.EmployeeNoList.0.employeeNo') === $removal->employee_card);
    }

    public function test_offline_device_is_not_called_and_keeps_the_row(): void
    {
        Http::fake();
        $device = $this->device('Kirish', ['is_online' => false]);
        $removal = $this->removal($device);

        $this->assertSame(['removed' => 0, 'pending' => [$device->id]], $this->service()->process([$removal->id]));

        Http::assertNothingSent();
        $this->assertSame(0, $removal->refresh()->attempts);
    }

    public function test_device_without_credentials_is_not_called(): void
    {
        Http::fake();
        $device = $this->device('Kirish', ['user' => '', 'password' => '']);

        $this->assertSame([$device->id], $this->service()->process([$this->removal($device)->id])['pending']);
        Http::assertNothingSent();
    }

    public function test_connection_error_retries_in_a_minute_and_skips_the_rest_of_that_device(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls): void {
            $calls++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        });
        $device = $this->device();
        $first = $this->removal($device);
        $second = $this->removal($device);

        $result = $this->service()->process([$first->id, $second->id]);

        $this->assertSame(['removed' => 0, 'pending' => [$device->id, $device->id]], $result);
        $this->assertSame(1, $calls);
        $first->refresh();
        $this->assertSame([1, 0], [$first->attempts, $first->rejections]);
        $this->assertSame('Terminal javob bermadi', $first->last_error);
        $this->assertTrue($first->next_attempt_at->equalTo(now()->addMinute()));
        $this->assertSame(0, $second->refresh()->attempts);
    }

    public function test_rejections_are_retried_less_and_less_often(): void
    {
        $this->rejectingTerminal(exists: true);
        $removal = $this->removal($this->device());
        $delays = [];

        for ($i = 1; $i <= 10; $i++) {
            $removal->update(['next_attempt_at' => now()]);
            $this->service()->processDue();
            $delays[] = (int) now()->diffInMinutes($removal->refresh()->next_attempt_at);
        }

        $this->assertSame([1, 5, 15, 60, 60, 60, 60, 60, 60, 1440], $delays);
        $this->assertSame(10, $removal->rejections);
        $this->assertNotNull($removal->last_error);
    }

    public function test_telegram_is_notified_once_when_rejection_limit_is_reached(): void
    {
        $this->rejectingTerminal(exists: true);
        $device = $this->device('Kirish 2');
        $removal = $this->removal($device, ['rejections' => 8, 'employee_name' => 'Ali Valiyev']);

        $this->mock(TelegramNotifier::class, function (MockInterface $mock): void {
            $mock->shouldReceive('notifyDevice')->once()->withArgs(
                // Xabarni boshqa bo‘lim foydalanuvchisi ham oladi: ism ham, JSHSHIR ham yo‘q.
                fn (Device $device, string $text): bool => str_contains($text, 'Kirish 2')
                    && ! str_contains($text, 'Ali') && ! preg_match('/\d{14}/', $text),
            );
        });

        for ($i = 0; $i < 3; $i++) {
            $removal->refresh()->update(['next_attempt_at' => now()]);
            $this->service()->processDue();
        }

        $this->assertSame(11, $removal->refresh()->rejections);
    }

    public function test_person_already_missing_on_device_counts_as_removed(): void
    {
        $this->rejectingTerminal(exists: false);
        $removal = $this->removal($this->device());

        $this->assertSame(['removed' => 1, 'pending' => []], $this->service()->process([$removal->id]));
        $this->assertDatabaseCount('device_removals', 0);
    }

    public function test_request_stops_after_twenty_seconds(): void
    {
        Http::fake(function () {
            $this->travel(6)->seconds();

            return Http::response('', 200);
        });
        $device = $this->device();
        $ids = collect(range(1, 5))->map(fn (): int => $this->removal($device)->id)->all();

        // Har odam 12 soniya (odam + yuz): ikkinchisidan keyin 24 > 20.
        $result = $this->service()->process($ids);

        $this->assertSame(2, $result['removed']);
        $this->assertCount(3, $result['pending']);
        $this->assertDatabaseCount('device_removals', 3);
    }

    public function test_cancelled_row_is_not_sent(): void
    {
        Http::fake();
        $device = $this->device();
        $removal = $this->removal($device);

        $this->service()->cancel($device, $removal->employee_card);

        $this->assertSame(['removed' => 0, 'pending' => []], $this->service()->process([$removal->id]));
        Http::assertNothingSent();
    }

    public function test_process_due_takes_only_due_rows_of_online_devices(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $online = $this->device('Kirish');
        $due = $this->removal($online);
        $later = $this->removal($online, ['next_attempt_at' => now()->addMinute()]);
        $offline = $this->removal($this->device('Chiqish', ['is_online' => false]));

        $this->assertSame(['removed' => 1, 'failed' => 0], $this->service()->processDue());

        $this->assertModelMissing($due);
        $this->assertModelExists($later);
        $this->assertModelExists($offline);
    }

    public function test_sending_employee_again_cancels_pending_removal(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $device = $this->device();
        $employee = Employee::factory()->create(['card' => '30000000000077']);
        Face::query()->create(['employee_id' => $employee->id, 'face' => base64_encode('rasm')]);
        $removal = $this->removal($device, ['employee_card' => '30000000000077']);
        $other = $this->removal($this->device('Boshqa'), ['employee_card' => '30000000000077']);

        app(EmployeeSyncService::class)->transferOne($device, $employee);

        $this->assertModelMissing($removal);
        $this->assertModelExists($other);
    }

    public function test_pending_person_is_not_pulled_back_from_that_device(): void
    {
        Http::fake([
            '*UserInfo/Search*' => Http::response(['UserInfoSearch' => [
                'responseStatusStrg' => 'OK',
                'UserInfo' => [
                    ['employeeNo' => '30000000000088', 'name' => 'O‘chirilgan Xodim'],
                    ['employeeNo' => '30000000000099', 'name' => 'Boshqa Xodim'],
                ],
            ]], 200),
            '*' => Http::response('', 404),
        ]);
        $device = $this->device();
        $this->removal($device, ['employee_card' => '30000000000088']);

        $result = app(EmployeePullService::class)->pullDevice($device);

        $this->assertSame([1, 1], [$result['created'], $result['skipped']]);
        $this->assertDatabaseMissing('employees', ['card' => '30000000000088']);

        $this->assertSame(1, app(EmployeePullService::class)->pullDevice($this->device('Boshqa'))['created']);
    }

    /** Xato o‘chirilib, qayta qo‘shilgan xodim: terminalga hali yuborilmagan bo‘lsa ham undan o‘chirilmaydi. */
    public function test_re_added_employee_is_not_removed_until_deleted_again(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $device = $this->device();
        $removal = $this->removal($device, ['employee_card' => '30000000000055']);
        $employee = Employee::factory()->create(['card' => '30000000000055', 'department_id' => Department::factory()]);

        $this->assertSame(['removed' => 0, 'pending' => [$device->id]], $this->service()->process([$removal->id]));
        $this->assertSame(['removed' => 0, 'failed' => 0], $this->service()->processDue());
        Http::assertNothingSent();
        $this->assertModelExists($removal);

        $employee->delete();
        $this->assertSame(['removed' => 1, 'failed' => 0], $this->service()->processDue());
    }

    public function test_re_added_employee_can_be_pulled_from_that_device(): void
    {
        $this->terminalWithUser('30000000000088');
        $device = $this->device();
        $this->removal($device, ['employee_card' => '30000000000088']);
        $employee = Employee::factory()->create(['card' => '30000000000088']);

        app(EmployeePullService::class)->pullDevice($device);

        $this->assertTrue($device->employees()->whereKey($employee->id)->exists());
    }

    /** Ro‘yxat o‘qilgandan keyin terminaldan olingan odam ham tizimga qaytmasin. */
    public function test_just_removed_person_is_not_pulled_back(): void
    {
        $this->terminalWithUser('30000000000088');
        $device = $this->device();
        $this->service()->process([$this->removal($device, ['employee_card' => '30000000000088'])->id]);
        $this->assertDatabaseCount('device_removals', 0);

        app(EmployeePullService::class)->pullDevice($device);
        $this->assertDatabaseMissing('employees', ['card' => '30000000000088']);

        $this->travel(2)->hours();
        app(EmployeePullService::class)->pullDevice($device);
        $this->assertDatabaseHas('employees', ['card' => '30000000000088']);
    }

    public function test_running_sync_does_not_write_already_deleted_employee(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $device = $this->device();
        $employee = $this->employeeWithFace('30000000000066');
        $removal = $this->removal($device, ['employee_card' => '30000000000066']);
        Employee::query()->whereKey($employee->id)->delete();

        $result = app(EmployeeSyncService::class)->transferOne($device, $employee);

        $this->assertSame('failed', $result['status']);
        Http::assertNothingSent();
        $this->assertModelExists($removal);
    }

    public function test_employee_deleted_while_being_written_is_removed_again(): void
    {
        $device = $this->device();
        $employee = $this->employeeWithFace('30000000000066');
        // Birinchi marta yuborilyapti: hali bog‘lanish yo‘q, shuning uchun o‘chirish bu terminal uchun ish yozmaydi.
        Http::fake(function () use ($employee) {
            Employee::query()->whereKey($employee->id)->delete();

            return Http::response('', 200);
        });

        $this->assertSame('failed', app(EmployeeSyncService::class)->transferOne($device, $employee)['status']);

        $this->assertDatabaseHas('device_removals', [
            'device_id' => $device->id,
            'employee_card' => '30000000000066',
            'employee_name' => $employee->name,
        ]);
    }

    public function test_employee_without_face_deleted_meanwhile_does_not_crash_sync(): void
    {
        Http::fake();
        $device = $this->device();
        $employee = Employee::factory()->create();
        Employee::query()->whereKey($employee->id)->delete();

        $this->assertSame('skipped', app(EmployeeSyncService::class)->transferOne($device, $employee)['status']);
    }

    public function test_removal_and_push_of_same_person_do_not_overlap(): void
    {
        $device = $this->device();
        $employee = $this->employeeWithFace('30000000000044');
        $removal = $this->removal($device);
        $held = [];
        Http::fake(function () use ($device, $removal, &$held) {
            foreach (['30000000000044', $removal->employee_card] as $card) {
                $lock = $this->service()->lock($device, $card);
                $held[] = $lock->get() ? 'bo‘sh' : $card;
                $lock->release();
            }

            return Http::response('', 200);
        });

        $this->service()->process([$removal->id]);
        $this->assertContains($removal->employee_card, $held);
        $this->assertNotContains('30000000000044', $held);

        $held = [];
        app(EmployeeSyncService::class)->transferOne($device, $employee);
        $this->assertContains('30000000000044', $held);

        // Ikkalasi ham tugagach qulf bo‘shaydi.
        $this->assertTrue($this->service()->lock($device, '30000000000044')->get());
        $this->assertTrue($this->service()->lock($device, $removal->employee_card)->get());
    }

    public function test_removal_waits_when_person_is_being_written(): void
    {
        Http::fake();
        $device = $this->device();
        $removal = $this->removal($device);
        $this->service()->lock($device, $removal->employee_card)->get();

        $this->assertSame(['removed' => 0, 'pending' => [$device->id]], $this->service()->process([$removal->id]));
        Http::assertNothingSent();
        $this->assertSame(0, $removal->refresh()->attempts);
    }

    public function test_push_fails_cleanly_when_removal_takes_too_long(): void
    {
        Http::fake();
        Sleep::fake(syncWithCarbon: true);
        $device = $this->device();
        $employee = $this->employeeWithFace('30000000000044');
        $this->service()->lock($device, '30000000000044')->get();

        $result = app(EmployeeSyncService::class)->transferOne($device, $employee);

        $this->assertSame('failed', $result['status']);
        $this->assertStringContainsString('qayta urinib', $result['message']);
        Http::assertNothingSent();
    }

    public function test_time_limit_also_counts_devices_that_do_not_answer(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls): void {
            $calls++;
            $this->travel(8)->seconds();

            throw new ConnectionException('cURL error 28: Operation timed out');
        });
        $ids = collect(range(1, 15))->map(fn (int $n): int => $this->removal($this->device('T'.$n))->id)->all();

        $result = $this->service()->process($ids);

        // 8 + 8 + 8 = 24 > 20.
        $this->assertSame(3, $calls);
        $this->assertCount(15, $result['pending']);
    }

    public function test_time_spent_before_processing_counts(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $device = $this->device();
        $ids = [$this->removal($device)->id, $this->removal($device)->id];
        $startedAt = now();
        $this->travel(21)->seconds();

        $this->assertSame(['removed' => 0, 'pending' => [$device->id, $device->id]], $this->service()->process($ids, $startedAt));
        Http::assertNothingSent();
    }

    public function test_dead_device_does_not_stay_first_in_the_queue(): void
    {
        Http::fake(['*' => fn () => throw new ConnectionException('cURL error 28: Operation timed out')]);
        $dead = $this->device();
        $rows = collect(range(1, 3))->map(fn (): DeviceRemoval => $this->removal($dead, ['next_attempt_at' => now()->subHour()]));

        $this->service()->processDue();

        $rows->each(fn (DeviceRemoval $row) => $this->assertTrue($row->refresh()->next_attempt_at->equalTo(now()->addMinute())));
        $this->assertSame([1, 0, 0], $rows->pluck('attempts')->all());
    }

    public function test_wrong_password_is_not_counted_as_rejection(): void
    {
        Http::fake(['*' => Http::response('', 401)]);
        $device = $this->device();
        $first = $this->removal($device);
        $second = $this->removal($device);

        $this->service()->process([$first->id, $second->id]);

        $first->refresh();
        $this->assertSame([1, 0, 'Terminal login yoki paroli noto‘g‘ri'], [$first->attempts, $first->rejections, $first->last_error]);
        $this->assertTrue($first->next_attempt_at->equalTo(now()->addMinutes(15)));
        $this->assertSame(0, $second->refresh()->attempts);
        $this->assertTrue($second->next_attempt_at->equalTo(now()->addMinutes(15)));
    }

    private function terminalWithUser(string $card): void
    {
        Http::fake([
            '*UserInfo/Search*' => Http::response(['UserInfoSearch' => [
                'responseStatusStrg' => 'OK',
                'UserInfo' => [['employeeNo' => $card, 'name' => 'Ali Valiyev']],
            ]], 200),
            '*UserInfo/Delete*' => Http::response('', 200),
            '*FDDelete*' => Http::response('', 200),
            '*' => Http::response('', 404),
        ]);
    }

    private function employeeWithFace(string $card): Employee
    {
        $employee = Employee::factory()->create(['card' => $card]);
        Face::query()->create(['employee_id' => $employee->id, 'face' => base64_encode('rasm')]);

        return $employee->load('face');
    }

    /** Terminal o‘chirishni rad etadi; $exists — odam terminalda bormi. */
    private function rejectingTerminal(bool $exists): void
    {
        Http::fake([
            '*UserInfo/Delete*' => Http::response(['statusString' => 'Invalid Operation'], 400),
            '*UserInfo/Search*' => fn (Request $request) => Http::response(['UserInfoSearch' => $exists
                ? ['responseStatusStrg' => 'OK', 'totalMatches' => 1, 'UserInfo' => [
                    ['employeeNo' => data_get($request->data(), 'UserInfoSearchCond.EmployeeNoList.0.employeeNo')],
                ]]
                : ['responseStatusStrg' => 'NO MATCH', 'totalMatches' => 0]], 200),
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function device(string $name = 'Kirish', array $attributes = []): Device
    {
        return Device::factory()->create(['name' => $name, 'is_online' => true, ...$attributes]);
    }

    /** @param array<string, mixed> $attributes */
    private function removal(Device $device, array $attributes = []): DeviceRemoval
    {
        return DeviceRemoval::query()->create([
            'device_id' => $device->id,
            'employee_card' => (string) random_int(30000000000000, 39999999999999),
            'employee_name' => 'Xodim',
            'next_attempt_at' => now(),
            ...$attributes,
        ]);
    }

    private function service(): DeviceRemovalService
    {
        return app(DeviceRemovalService::class);
    }
}
