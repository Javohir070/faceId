<?php

namespace Tests\Feature\Hikvision;

use App\Models\AccessControllerEvent;
use App\Models\Device;
use App\Models\Employee;
use App\Models\Report;
use App\Services\Erp\ErpAttendancePushService;
use App\Services\Hikvision\HikvisionEventPullService;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Xom eventlar (access_controller_events) saqlash muddatidan keyin o‘chiriladi. Kirish-chiqishlar (reports)
 * alohida jadvalda va tegilmaydi; dublikat reports bo‘yicha ham tekshirilgani uchun qayta tortish xavfsiz.
 */
class AccessControllerEventRetentionTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_12_04_100000_drop_unused_access_controller_event_indexes.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-04 00:30:00', 'Asia/Tashkent'));
    }

    public function test_prune_deletes_events_older_than_the_retention_period_and_keeps_the_boundary(): void
    {
        config(['hikvision.events_retention_days' => 60]);
        $cutoff = now($this->eventTimezone())->subDays(60);

        $old = $this->event($cutoff->copy()->subSecond());
        $boundary = $this->event($cutoff->copy());
        $recent = $this->event(now($this->eventTimezone())->subHour());
        $report = Report::factory()->create(['occurred_at' => $cutoff->copy()->subDays(10)]);

        $this->prune();

        $this->assertModelMissing($old);
        $this->assertModelExists($boundary);
        $this->assertModelExists($recent);
        $this->assertModelExists($report);
    }

    public function test_prune_deletes_old_events_without_a_time_by_when_they_were_received(): void
    {
        config(['hikvision.events_retention_days' => 60]);

        $old = $this->event(null, now()->subDays(61));
        $recent = $this->event(null, now()->subDays(59));

        $this->prune();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
    }

    public function test_events_erp_still_accepts_are_kept_even_when_a_shorter_period_is_configured(): void
    {
        config(['hikvision.events_retention_days' => 30]);
        $limit = now($this->eventTimezone())->subDays(ErpAttendancePushService::MAX_AGE_DAYS);

        // ERP birinchi yoqilganda shu muddatdagi yuborilmagan o‘tishlarni oladi (erp:push-attendance).
        $stillAccepted = $this->event($limit->copy()->addHour());
        $tooOld = $this->event($limit->copy()->subHour());

        $this->prune();

        $this->assertModelExists($stillAccepted);
        $this->assertModelMissing($tooOld);
    }

    public function test_prune_runs_every_night_before_the_reconciliation_and_the_backup(): void
    {
        $this->app->make(Kernel::class)->bootstrap();

        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'model:prune')
                && str_contains((string) $event->command, 'AccessControllerEvent'));

        $this->assertCount(1, $events);
        $this->assertSame('30 0 * * *', $events->first()->expression);
    }

    public function test_a_pruned_day_pulled_again_counts_existing_passes_as_duplicates_not_imports(): void
    {
        $device = Device::factory()->create([
            'ip_address' => '192.168.100.115',
            'port' => 80,
            'type' => Device::TYPE_ENTRY,
            'is_online' => true,
        ]);
        Employee::factory()->create(['card' => '12345678901234']);
        $this->fakeDevice('2026-10-01T09:00:00+05:00');

        $service = app(HikvisionEventPullService::class);
        $start = Carbon::parse('2026-10-01 00:00:00', $this->eventTimezone());
        $end = $start->copy()->endOfDay();

        $first = $service->pullDeviceRange($device, $start, $end);
        $this->prune();
        $this->assertSame(0, AccessControllerEvent::query()->count());
        $second = $service->pullDeviceRange($device, $start, $end);

        $this->assertSame(1, $first['imported']);
        $this->assertSame(0, $second['imported']);
        $this->assertSame(1, $second['skipped_duplicate']);
        $this->assertSame(1, Report::query()->withoutGlobalScopes()->count());
    }

    public function test_migration_drops_the_unused_card_number_index_and_keeps_the_ones_queries_use(): void
    {
        $this->assertSame(
            ['device_ip,event_time', 'employee_no,event_time', 'erp_sent_at,device_ip,id', 'event_time'],
            $this->eventIndexColumns(),
        );

        (require database_path('migrations/'.self::MIGRATION))->down();

        $this->assertContains('card_no,event_time', $this->eventIndexColumns());
    }

    private function prune(): void
    {
        $this->artisan('model:prune', ['--model' => [AccessControllerEvent::class]])->assertSuccessful();
    }

    private function event(?Carbon $eventTime, ?Carbon $receivedAt = null): AccessControllerEvent
    {
        $event = AccessControllerEvent::factory()->create([
            'event_time' => $eventTime?->format('Y-m-d H:i:s'),
        ]);

        if ($receivedAt !== null) {
            DB::table('access_controller_events')->where('id', $event->id)->update(['created_at' => $receivedAt]);
        }

        return $event;
    }

    /**
     * @return list<string>
     */
    private function eventIndexColumns(): array
    {
        return collect(Schema::getIndexes('access_controller_events'))
            ->reject(fn (array $index): bool => $index['primary'])
            ->map(fn (array $index): string => implode(',', $index['columns']))
            ->sort()
            ->values()
            ->all();
    }

    private function eventTimezone(): string
    {
        return (string) config('hikvision.event_timezone');
    }

    private function fakeDevice(string $eventTime): void
    {
        Http::fake(function (Request $request) use ($eventTime) {
            if (str_contains($request->url(), 'deviceInfo')) {
                return Http::response(['DeviceInfo' => ['localTime' => '2026-12-04T00:30:00+05:00']], 200);
            }

            return Http::response([
                'AcsEvent' => [
                    'responseStatusStrg' => 'OK',
                    'totalMatches' => 1,
                    'InfoList' => [[
                        'major' => 5,
                        'minor' => 75,
                        'time' => $eventTime,
                        'employeeNoString' => '12345678901234',
                        'currentVerifyMode' => 'face',
                    ]],
                ],
            ], 200);
        });
    }
}
