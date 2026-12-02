<?php

namespace Tests\Feature\Console;

use App\Models\Device;
use App\Models\DeviceRemoval;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProcessDeviceRemovalsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_removes_due_people_from_online_devices(): void
    {
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response('', 200)]);
        $device = Device::factory()->create(['is_online' => true]);
        $due = $this->removal($device, now()->subMinute());
        $later = $this->removal($device, now()->addMinute());

        $this->artisan('devices:process-removals')
            ->expectsOutput('Terminallardan olib tashlash: 1 ta bajarildi, 0 ta xato.')
            ->assertSuccessful();

        $this->assertModelMissing($due);
        $this->assertModelExists($later);
    }

    public function test_command_is_silent_when_nothing_is_due(): void
    {
        Http::preventStrayRequests();

        $this->artisan('devices:process-removals')->doesntExpectOutputToContain('Terminallardan')->assertSuccessful();
    }

    public function test_command_runs_every_minute(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'devices:process-removals'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    private function removal(Device $device, \DateTimeInterface $nextAttemptAt): DeviceRemoval
    {
        return DeviceRemoval::query()->create([
            'device_id' => $device->id,
            'employee_card' => (string) random_int(30000000000000, 39999999999999),
            'employee_name' => 'Xodim',
            'next_attempt_at' => $nextAttemptAt,
        ]);
    }
}
