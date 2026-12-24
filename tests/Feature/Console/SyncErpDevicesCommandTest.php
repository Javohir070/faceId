<?php

namespace Tests\Feature\Console;

use App\Models\AccessControllerEvent;
use App\Models\Category;
use App\Models\Department;
use App\Models\Device;
use App\Models\Employee;
use App\Models\ErpDeviceSync;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class SyncErpDevicesCommandTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://erp.test';

    private const KEY = 'erpk_secret-gateway-key-123';

    /** Sintetik JSHSHIR: haqiqiy shaxsga tegishli emas. */
    private const PINFL = '10000000000001';

    protected function setUp(): void
    {
        parent::setUp();

        $department = Department::factory()->create();
        Employee::factory()->create(['card' => self::PINFL, 'department_id' => $department->id]);

        config([
            'services.erp_att.attendance_department_id' => $department->id,
            'services.erp_att.enabled' => true,
            'services.erp_att.url' => self::URL,
            'services.erp_att.key' => self::KEY,
            'services.erp_att.sync_devices' => true,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-21 10:00:00'));
        Http::preventStrayRequests();

        foreach (['10.0.0.1', '10.0.0.2', '10.0.0.9'] as $ip) {
            $this->passThrough($ip, self::PINFL);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_new_device_is_registered_with_put(): void
    {
        $category = Category::factory()->create(['name' => 'Bosh bino']);
        Device::factory()->create([
            'name' => 'Bosh kirish',
            'ip_address' => '10.0.0.1',
            'type' => Device::TYPE_ENTRY,
            'category_id' => $category->id,
        ]);
        $this->fakeErp();

        $this->artisan('erp:sync-devices')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === self::URL.'/ext/att/v1/devices/10.0.0.1'
            && $request->hasHeader('Authorization', 'Bearer '.self::KEY)
            && $request->data() === [
                'name' => 'Bosh kirish',
                'kind' => 'FACE_TERMINAL',
                'direction' => 'IN',
                'status' => 'ACTIVE',
                'location' => 'Bosh bino',
            ]);
        $this->assertNotNull(ErpDeviceSync::query()->where('external_id', '10.0.0.1')->value('synced_at'));

        // Yuborilgan qurilma keyingi safar qayta yuborilmaydi.
        $this->artisan('erp:sync-devices')->assertSuccessful();
        Http::assertSentCount(1);
    }

    /** ERP kaliti bitta tashkilotniki: boshqa tashkilotlarning terminallari unga ko'rinmaydi. */
    public function test_registers_only_terminals_used_by_the_chosen_department(): void
    {
        $other = Employee::factory()->create([
            'card' => '10000000000002',
            'department_id' => Department::factory()->create()->id,
        ]);
        Device::factory()->create(['ip_address' => '10.0.0.1', 'name' => 'Umumiy eshik']);
        Device::factory()->create(['ip_address' => '10.0.0.50', 'name' => 'Boshqa tashkilot eshigi']);
        $this->passThrough('10.0.0.1', $other->card);
        $this->passThrough('10.0.0.50', $other->card);
        $this->fakeErp();

        $this->artisan('erp:sync-devices')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->data()['name'] === 'Umumiy eshik');

        // Bo'lim xodimi birinchi marta o'tgach, terminal o'zi ro'yxatga olinadi.
        $this->passThrough('10.0.0.50', self::PINFL);
        $this->artisan('erp:sync-devices')->assertSuccessful();
        Http::assertSentCount(2);
    }

    public function test_first_run_registers_every_existing_device_once(): void
    {
        Device::factory()->create(['ip_address' => '10.0.0.1', 'type' => Device::TYPE_EXIT]);
        Device::factory()->create(['ip_address' => '10.0.0.2', 'type' => Device::TYPE_BOTH]);
        // Integratsiyadan oldin qo'shilgan qurilmalar: jadvalda hali yozuv yo'q.
        ErpDeviceSync::query()->delete();
        $this->fakeErp();

        $this->artisan('erp:sync-devices')->assertSuccessful();

        $sent = collect(Http::recorded())->mapWithKeys(fn (array $pair): array => [
            $pair[0]->url() => $pair[0]->data()['direction'],
        ])->sortKeys()->all();
        $this->assertSame([
            self::URL.'/ext/att/v1/devices/10.0.0.1' => 'OUT',
            self::URL.'/ext/att/v1/devices/10.0.0.2' => 'BOTH',
        ], $sent);

        $this->artisan('erp:sync-devices')->assertSuccessful();
        Http::assertSentCount(2);
    }

    public function test_relevant_change_resends_but_ping_does_not(): void
    {
        $device = Device::factory()->create(['ip_address' => '10.0.0.1', 'name' => 'Eski nom']);
        $this->fakeErp();
        $this->artisan('erp:sync-devices')->assertSuccessful();

        $device->update(['is_online' => true, 'last_ping_at' => now()]);
        $this->artisan('erp:sync-devices')->assertSuccessful();
        Http::assertSentCount(1);

        $device->update(['name' => 'Yangi nom']);
        $this->artisan('erp:sync-devices')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertSame('Yangi nom', collect(Http::recorded())->last()[0]->data()['name']);
    }

    public function test_changed_ip_disables_the_old_id_and_deleted_device_is_disabled(): void
    {
        $device = Device::factory()->create(['ip_address' => '10.0.0.1', 'name' => 'Kirish']);
        $this->fakeErp();
        $this->artisan('erp:sync-devices')->assertSuccessful();

        $device->update(['ip_address' => '10.0.0.9']);
        $this->artisan('erp:sync-devices')->assertSuccessful();

        $last = collect(Http::recorded())->slice(1)->mapWithKeys(fn (array $pair): array => [
            $pair[0]->url() => $pair[0]->data()['status'],
        ])->sortKeys()->all();
        $this->assertSame([
            self::URL.'/ext/att/v1/devices/10.0.0.1' => 'DISABLED',
            self::URL.'/ext/att/v1/devices/10.0.0.9' => 'ACTIVE',
        ], $last);

        $device->delete();
        $this->artisan('erp:sync-devices')->assertSuccessful();

        $deleted = collect(Http::recorded())->last()[0];
        $this->assertSame(self::URL.'/ext/att/v1/devices/10.0.0.9', $deleted->url());
        $this->assertSame(['name' => 'Kirish', 'kind' => 'FACE_TERMINAL', 'direction' => 'BOTH', 'status' => 'DISABLED'], $deleted->data());
    }

    public function test_unauthorized_key_stops_logs_without_key_and_backs_off(): void
    {
        Log::spy();
        Device::factory()->create(['ip_address' => '10.0.0.1']);
        Device::factory()->create(['ip_address' => '10.0.0.2']);
        Http::fake([self::URL.'/*' => Http::response(['error' => ['code' => 'UNAUTHORIZED']], 401)]);

        $this->artisan('erp:sync-devices')->assertFailed();

        Http::assertSentCount(1);
        $this->assertSame(0, ErpDeviceSync::query()->whereNotNull('synced_at')->count());
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => ! str_contains($message.json_encode($context), self::KEY));

        // Kutish davrida ERP'ga so'rov ketmaydi.
        $this->artisan('erp:sync-devices')->expectsOutputToContain('kutilmoqda')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_rate_limit_stops_and_rejected_device_does_not_block_others(): void
    {
        Device::factory()->create(['ip_address' => '10.0.0.1']);
        Device::factory()->create(['ip_address' => '10.0.0.2']);
        $mode = 'limited';
        Http::fake([self::URL.'/*' => function (Request $request) use (&$mode) {
            if ($mode === 'limited') {
                return Http::response(['error' => ['code' => 'RATE_LIMITED']], 429, ['Retry-After' => '60']);
            }

            return str_ends_with($request->url(), '/10.0.0.1')
                ? Http::response(['error' => ['code' => 'VALIDATION_FAILED']], 422)
                : Http::response(['payload' => ['created' => true]], 201);
        }]);

        $this->artisan('erp:sync-devices')->assertFailed();
        Http::assertSentCount(1);

        $mode = 'validation';
        Carbon::setTestNow(now()->addMinutes(2));
        $this->artisan('erp:sync-devices')->assertFailed();

        $bad = ErpDeviceSync::query()->where('external_id', '10.0.0.1')->first();
        $this->assertNull($bad->synced_at);
        $this->assertSame('VALIDATION_FAILED', $bad->last_error);
        $this->assertTrue($bad->next_attempt_at->isFuture());
        $this->assertNotNull(ErpDeviceSync::query()->where('external_id', '10.0.0.2')->value('synced_at'));

        // Rad etilgan qurilma o'z vaqti kelguncha qayta yuborilmaydi.
        $count = count(Http::recorded());
        $this->artisan('erp:sync-devices')->assertSuccessful();
        $this->assertCount($count, Http::recorded());
    }

    public function test_does_nothing_when_disabled(): void
    {
        Device::factory()->create(['ip_address' => '10.0.0.1']);

        foreach ([['services.erp_att.enabled' => false], ['services.erp_att.enabled' => true, 'services.erp_att.sync_devices' => false], ['services.erp_att.sync_devices' => true, 'services.erp_att.attendance_department_id' => null]] as $config) {
            config($config);

            $this->artisan('erp:sync-devices')->expectsOutputToContain('o‘chiq')->assertSuccessful();
        }

        Http::assertNothingSent();
    }

    public function test_device_and_employee_syncs_are_scheduled_every_minute_only_when_enabled(): void
    {
        foreach (['erp:sync-devices' => 'services.erp_att.sync_devices', 'erp:sync-employees' => 'services.erp_att.sync_employees'] as $command => $toggle) {
            $event = collect(app(Schedule::class)->events())
                ->first(fn (Event $event): bool => str_contains((string) $event->command, $command));

            $this->assertNotNull($event, $command);
            $this->assertSame('* * * * *', $event->expression);
            $this->assertTrue($event->withoutOverlapping);

            config(['services.erp_att.enabled' => true, $toggle => true]);
            $this->assertTrue($event->filtersPass($this->app));

            config([$toggle => false]);
            $this->assertFalse($event->filtersPass($this->app));

            config(['services.erp_att.enabled' => false, $toggle => true]);
            $this->assertFalse($event->filtersPass($this->app));
        }
    }

    private function passThrough(string $ip, string $card): void
    {
        AccessControllerEvent::factory()->create([
            'device_ip' => $ip,
            'employee_no' => $card,
            'event_time' => '2026-12-21 08:55:00',
            'major_event_type' => 5,
            'sub_event_type' => 75,
        ]);
    }

    private function fakeErp(): void
    {
        Http::fake([self::URL.'/*' => Http::response(['payload' => ['created' => true]], 201)]);
    }
}
