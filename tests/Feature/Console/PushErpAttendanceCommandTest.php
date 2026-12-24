<?php

namespace Tests\Feature\Console;

use App\Models\AccessControllerEvent;
use App\Models\Department;
use App\Models\Device;
use App\Models\Employee;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PushErpAttendanceCommandTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://erp.test';

    private const KEY = 'erpk_secret-gateway-key-123';

    /** Sintetik JSHSHIR: haqiqiy shaxsga tegishli emas. */
    private const PINFL = '10000000000001';

    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();

        $this->department = Department::factory()->create(['name' => 'Axborot markazi']);

        config([
            'services.erp_att.enabled' => true,
            'services.erp_att.url' => self::URL.'/',
            'services.erp_att.key' => self::KEY,
            'services.erp_att.timeout' => 5,
            'services.erp_att.attendance_department_id' => $this->department->id,
            'hikvision.event_timezone' => 'Asia/Tashkent',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-21 10:00:00', 'Asia/Tashkent'));
        Http::preventStrayRequests();
        Employee::factory()->create(['card' => self::PINFL, 'department_id' => $this->department->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_sends_only_successful_face_passes_with_mapping(): void
    {
        Device::factory()->create(['ip_address' => '10.0.0.1', 'type' => Device::TYPE_ENTRY]);
        $face = $this->event(['device_ip' => '10.0.0.1', 'event_time' => '2026-12-21 08:55:12']);
        $door = $this->event(['device_ip' => '10.0.0.1', 'major_event_type' => 5, 'sub_event_type' => 21]);
        $alarm = $this->event(['device_ip' => '10.0.0.1', 'major_event_type' => 1, 'sub_event_type' => 75]);
        $unknown = $this->event(['device_ip' => '10.0.0.1', 'employee_no' => null]);
        $empty = $this->event(['device_ip' => '10.0.0.1', 'employee_no' => '']);
        $old = $this->event(['device_ip' => '10.0.0.1', 'event_time' => '2026-11-01 09:00:00']);
        // Terminal boshqa tizim bilan umumiy: tizimda yo'q raqam va PINFL bo'lmagan qisqa raqam yuborilmaydi.
        $stranger = $this->event(['device_ip' => '10.0.0.1', 'employee_no' => '10000000000999']);
        Employee::factory()->create(['card' => '4501', 'department_id' => $this->department->id]);
        $short = $this->event(['device_ip' => '10.0.0.1', 'employee_no' => '4501']);
        $this->fakeErp();

        $this->artisan('erp:push-attendance')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($face): bool {
            return $request->url() === self::URL.'/ext/att/v1/events'
                && $request->hasHeader('Authorization', 'Bearer '.self::KEY)
                && $request->hasHeader('X-Request-ID')
                && $request->data() === [
                    'deviceExternalId' => '10.0.0.1',
                    'events' => [[
                        'externalEventId' => (string) $face->id,
                        'personCode' => self::PINFL,
                        'occurredAt' => '2026-12-21T08:55:12+05:00',
                        'direction' => 'IN',
                    ]],
                ];
        });

        $face->refresh();
        $this->assertSame('accepted', $face->erp_status);
        $this->assertNotNull($face->erp_sent_at);

        foreach ([$door, $alarm, $unknown, $empty, $old, $stranger, $short] as $skipped) {
            $this->assertNull($skipped->refresh()->erp_sent_at);
        }
    }

    /** ERP kaliti bitta tashkilotniki: umumiy eshikdan o'tgan boshqa bo'lim xodimi unga yuborilmaydi. */
    public function test_sends_only_the_chosen_departments_passes(): void
    {
        $other = Employee::factory()->create([
            'card' => '10000000000002',
            'department_id' => Department::factory()->create()->id,
        ]);
        $own = $this->event(['device_ip' => '10.0.0.1']);
        $foreign = $this->event(['device_ip' => '10.0.0.1', 'employee_no' => $other->card]);
        $this->fakeErp();

        $this->artisan('erp:push-attendance')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->body(), $other->card));
        $this->assertSame('accepted', $own->refresh()->erp_status);
        $this->assertNull($foreign->refresh()->erp_sent_at);
        $this->assertNull($foreign->erp_status);

        // Belgi qo'yilmagani uchun o'sha bo'lim keyin tanlansa, o'tishi yo'qolmaydi.
        config(['services.erp_att.attendance_department_id' => $other->department_id]);
        $this->artisan('erp:push-attendance')->assertSuccessful();
        $this->assertSame('accepted', $foreign->refresh()->erp_status);
    }

    public function test_reports_an_unknown_department_and_an_empty_queue(): void
    {
        $this->artisan('erp:push-attendance')->expectsOutputToContain('Axborot markazi')->assertSuccessful();

        config(['services.erp_att.attendance_department_id' => 999999]);
        $this->artisan('erp:push-attendance')->expectsOutputToContain('999999')->assertFailed();

        Http::assertNothingSent();
    }

    public function test_direction_follows_device_type_and_is_omitted_for_both(): void
    {
        Device::factory()->create(['ip_address' => '10.0.0.2', 'type' => Device::TYPE_EXIT]);
        Device::factory()->create(['ip_address' => '10.0.0.3', 'type' => Device::TYPE_BOTH]);
        $this->event(['device_ip' => '10.0.0.2']);
        $this->event(['device_ip' => '10.0.0.3']);
        $this->event(['device_ip' => '10.0.0.4']);
        $this->fakeErp();

        $this->artisan('erp:push-attendance')->assertSuccessful();

        $directions = collect(Http::recorded())->mapWithKeys(fn (array $pair): array => [
            $pair[0]->data()['deviceExternalId'] => $pair[0]->data()['events'][0]['direction'] ?? null,
        ]);
        $this->assertSame(['10.0.0.2' => 'OUT', '10.0.0.3' => null, '10.0.0.4' => null], $directions->sortKeys()->all());
    }

    public function test_groups_by_device_and_limits_batches_to_500_in_id_order(): void
    {
        $this->events(501, '10.0.0.1');
        $this->events(2, '10.0.0.2');
        $this->fakeErp();

        $this->artisan('erp:push-attendance')->assertSuccessful();

        $batches = collect(Http::recorded())->map(fn (array $pair): array => $pair[0]->data());
        $this->assertCount(3, $batches);

        foreach ($batches as $batch) {
            $this->assertLessThanOrEqual(500, count($batch['events']));
            $ids = array_map('intval', array_column($batch['events'], 'externalEventId'));
            $sorted = $ids;
            sort($sorted);
            $this->assertSame($sorted, $ids);
            $this->assertSame(
                [$batch['deviceExternalId']],
                AccessControllerEvent::query()->whereIn('id', $ids)->distinct()->pluck('device_ip')->all(),
            );
        }

        // Har aylanishda har qurilmadan bitta to'plam: 10.0.0.1 (500), 10.0.0.2 (2), keyin 10.0.0.1 qoldig'i (1).
        $this->assertSame([500, 2, 1], $batches->map(fn (array $b): int => count($b['events']))->all());
        $this->assertSame(0, AccessControllerEvent::query()->whereNull('erp_sent_at')->count());
    }

    public function test_marks_each_event_by_207_item_status_and_never_resends_them(): void
    {
        $accepted = $this->event(['device_ip' => '10.0.0.1']);
        $duplicate = $this->event(['device_ip' => '10.0.0.1']);
        $rejected = $this->event(['device_ip' => '10.0.0.1']);
        $missing = $this->event(['device_ip' => '10.0.0.1']);

        Http::fake([self::URL.'/*' => Http::response(['payload' => [
            'summary' => ['total' => 4, 'accepted' => 1, 'duplicate' => 1, 'rejected' => 1],
            'items' => [
                ['index' => 0, 'externalEventId' => (string) $accepted->id, 'status' => 'accepted'],
                ['index' => 1, 'externalEventId' => (string) $duplicate->id, 'status' => 'duplicate'],
                ['index' => 2, 'externalEventId' => (string) $rejected->id, 'status' => 'rejected', 'code' => 'EVENT_TIME_OUT_OF_RANGE'],
            ],
        ]], 207)]);

        $this->artisan('erp:push-attendance')->assertSuccessful();

        $this->assertSame('accepted', $accepted->refresh()->erp_status);
        $this->assertSame('duplicate', $duplicate->refresh()->erp_status);
        $this->assertSame('rejected', $rejected->refresh()->erp_status);
        $this->assertNotNull($rejected->erp_sent_at);
        $this->assertNull($missing->refresh()->erp_sent_at);

        // Keyingi ishga tushishda faqat belgilanmagan hodisa ketadi.
        Http::fake([self::URL.'/*' => fn (Request $request) => $this->okFor($request)]);
        $this->artisan('erp:push-attendance')->assertSuccessful();

        $last = collect(Http::recorded())->last()[0]->data();
        $this->assertSame([(string) $missing->id], array_column($last['events'], 'externalEventId'));
    }

    public function test_rate_limit_and_server_errors_leave_events_unmarked(): void
    {
        foreach ([429, 500, 503] as $status) {
            $event = $this->event(['device_ip' => '10.0.0.1']);
            Http::fake([self::URL.'/*' => Http::response(['error' => ['code' => 'X']], $status)]);

            $this->artisan('erp:push-attendance --force')->assertFailed();

            $this->assertNull($event->refresh()->erp_sent_at, "HTTP {$status}");
            $event->delete();
        }
    }

    public function test_connection_error_leaves_events_unmarked(): void
    {
        $event = $this->event(['device_ip' => '10.0.0.1']);
        Http::fake([self::URL.'/*' => Http::failedConnection()]);

        $this->artisan('erp:push-attendance')->assertFailed();

        $this->assertNull($event->refresh()->erp_sent_at);
    }

    public function test_waits_with_backoff_after_rate_limit_and_force_sends_anyway(): void
    {
        $event = $this->event(['device_ip' => '10.0.0.1']);
        $limited = true;
        // Http::fake'da birinchi mos stub ustun: javob bitta yopilish ichida almashtiriladi.
        Http::fake([self::URL.'/*' => function (Request $request) use (&$limited) {
            return $limited
                ? Http::response(['error' => ['code' => 'RATE_LIMITED']], 429, ['Retry-After' => '120'])
                : $this->okFor($request);
        }]);

        $this->artisan('erp:push-attendance')->assertFailed();
        Http::assertSentCount(1);

        // ERP aytgan 2 daqiqa ichida so'rov yuborilmaydi.
        $limited = false;
        Carbon::setTestNow(now()->addMinute());
        $this->artisan('erp:push-attendance')->expectsOutputToContain('kutilmoqda')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertNull($event->refresh()->erp_sent_at);

        $this->artisan('erp:push-attendance --force')->assertSuccessful();
        $this->assertSame('accepted', $event->refresh()->erp_status);

        // Muvaffaqiyatdan keyin kutish yo'q.
        $next = $this->event(['device_ip' => '10.0.0.1']);
        $this->artisan('erp:push-attendance')->assertSuccessful();
        $this->assertSame('accepted', $next->refresh()->erp_status);
    }

    public function test_batch_errors_are_logged_without_the_key_and_leave_events_unmarked(): void
    {
        Log::spy();
        $event = $this->event(['device_ip' => '10.0.0.1']);

        foreach ([401, 403, 422] as $status) {
            Http::fake([self::URL.'/*' => Http::response(['error' => ['code' => 'VALIDATION_FAILED']], $status)]);

            $this->artisan('erp:push-attendance --force')->assertFailed();

            $this->assertNull($event->refresh()->erp_sent_at, "HTTP {$status}");
        }

        Log::shouldHaveReceived('error')->times(3)->withArgs(function (string $message, array $context): bool {
            return ! str_contains($message.json_encode($context), self::KEY);
        });
    }

    public function test_unprocessable_device_does_not_block_other_devices(): void
    {
        $bad = $this->event(['device_ip' => '10.0.0.1']);
        $good = $this->event(['device_ip' => '10.0.0.2']);
        Http::fake([self::URL.'/*' => function (Request $request) {
            return $request->data()['deviceExternalId'] === '10.0.0.1'
                ? Http::response(['error' => ['code' => 'VALIDATION_FAILED']], 422)
                : $this->okFor($request);
        }]);

        $this->artisan('erp:push-attendance')->assertFailed();

        $this->assertNull($bad->refresh()->erp_sent_at);
        $this->assertSame('accepted', $good->refresh()->erp_status);
    }

    public function test_does_nothing_when_disabled_or_not_configured(): void
    {
        $event = $this->event(['device_ip' => '10.0.0.1']);
        $this->fakeErp();

        foreach ([
            ['services.erp_att.enabled' => false],
            ['services.erp_att.enabled' => true, 'services.erp_att.key' => ''],
            ['services.erp_att.key' => self::KEY, 'services.erp_att.url' => null],
            // Kalit bitta tashkilotniki: bo'lim belgilanmasa hamma bo'lim o'tishlari unga ketib qolardi.
            ['services.erp_att.url' => self::URL, 'services.erp_att.attendance_department_id' => null],
        ] as $config) {
            config($config);

            $this->artisan('erp:push-attendance')
                ->expectsOutputToContain('o‘chiq')
                ->assertSuccessful();
        }

        Http::assertNothingSent();
        $this->assertNull($event->refresh()->erp_sent_at);
    }

    public function test_command_is_scheduled_every_minute_only_when_enabled(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'erp:push-attendance'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);

        config(['services.erp_att.enabled' => false]);
        $this->assertFalse($event->filtersPass($this->app));

        config(['services.erp_att.enabled' => true]);
        $this->assertTrue($event->filtersPass($this->app));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function event(array $attributes = []): AccessControllerEvent
    {
        return AccessControllerEvent::factory()->create($attributes + [
            'employee_no' => self::PINFL,
            'event_time' => '2026-12-21 09:00:00',
            'major_event_type' => 5,
            'sub_event_type' => 75,
        ]);
    }

    private function events(int $count, string $ip): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->event(['device_ip' => $ip]);
        }
    }

    private function fakeErp(): void
    {
        Http::fake([self::URL.'/*' => fn (Request $request) => $this->okFor($request)]);
    }

    private function okFor(Request $request)
    {
        $items = collect($request->data()['events'])->values()->map(fn (array $event, int $index): array => [
            'index' => $index,
            'externalEventId' => $event['externalEventId'],
            'status' => 'accepted',
        ])->all();

        return Http::response(['payload' => [
            'summary' => ['total' => count($items), 'accepted' => count($items), 'duplicate' => 0, 'rejected' => 0],
            'items' => $items,
        ]], 207);
    }
}
