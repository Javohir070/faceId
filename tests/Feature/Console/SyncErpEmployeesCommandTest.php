<?php

namespace Tests\Feature\Console;

use App\Models\Department;
use App\Models\Device;
use App\Models\Employee;
use App\Models\Face;
use App\Models\Group;
use App\Models\Schedule;
use App\Services\Hikvision\EmployeeSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Mockery;
use Tests\TestCase;

/**
 * Barcha PINFL'lar sintetik (1..., 2... bilan boshlanadigan test raqamlari).
 */
class SyncErpEmployeesCommandTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://erp.test';

    private const KEY = 'erpk_secret-gateway-key-123';

    private Department $department;

    private Schedule $schedule;

    /** @var array<int, array{items: list<array<string, mixed>>, total: int, pages: int}|int> sahifa → javob yoki HTTP status */
    private array $pages = [];

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->department = Department::factory()->create();
        $this->schedule = Schedule::factory()->create();

        config([
            'services.erp_att.enabled' => true,
            'services.erp_att.url' => self::URL,
            'services.erp_att.key' => self::KEY,
            'services.erp_att.sync_employees' => true,
            'services.erp_att.employees_interval' => 10,
            'services.erp_att.department_id' => $this->department->id,
            'services.erp_att.schedule_id' => $this->schedule->id,
            'services.erp_att.remove_from_devices' => true,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-21 10:00:00'));
        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake([self::URL.'/*' => fn (Request $request) => $this->respond($request)]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_creates_updates_and_skips_employees_without_pinfl(): void
    {
        $this->spyLogs();
        $group = Group::factory()->create(['name' => 'Moliya bo‘limi', 'department_id' => $this->department->id]);
        $existing = Employee::factory()->create([
            'card' => '20000000000002',
            'name' => 'Eski Ism',
            'department_id' => $this->department->id,
            'position' => 'Eski lavozim',
        ]);
        Face::factory()->create(['employee_id' => $existing->id]);
        $faceBefore = $existing->face()->value('face');

        $this->page(1, [
            $this->item('p-1', '10000000000001', 'Aliyev Vali Karimovich', ['moliya BO‘LIMI'], ['Hisobchi', 'Kassir']),
            $this->item('p-2', '20000000000002', 'Yangi Ism Familiya', [], ['Bosh mutaxassis']),
            $this->item('p-3', null, 'PINFLsiz Xodim'),
        ]);

        $this->artisan('erp:sync-employees')->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && str_starts_with($request->url(), self::URL.'/ext/att/v1/employees?')
            && $request['page'] == 1 && $request['size'] == 500
            && $request->hasHeader('Authorization', 'Bearer '.self::KEY));

        $created = Employee::query()->where('card', '10000000000001')->firstOrFail();
        $this->assertSame('Aliyev Vali Karimovich', $created->name);
        $this->assertSame(['Aliyev', 'Vali', 'Karimovich'], [$created->last_name, $created->first_name, $created->middle_name]);
        $this->assertSame('Hisobchi, Kassir', $created->position);
        $this->assertSame($group->id, $created->group_id);
        $this->assertSame($this->department->id, $created->department_id);
        $this->assertSame($this->schedule->id, $created->schedule_id);
        $this->assertSame('p-1', $created->erp_person_id);
        $this->assertNull($created->face);

        $existing->refresh();
        $this->assertSame('Yangi Ism Familiya', $existing->name);
        $this->assertSame('Bosh mutaxassis', $existing->position);
        $this->assertSame('p-2', $existing->erp_person_id);
        $this->assertSame($faceBefore, $existing->face()->value('face'), 'Yuz o‘zgarmaydi');

        $this->assertSame(2, Employee::query()->count());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'PINFL')
            && $context === ['count' => 1]);
        $this->assertLogsNeverContain(['10000000000001', '20000000000002', self::KEY]);
    }

    public function test_reads_every_page_in_order(): void
    {
        $first = [];
        $second = [];

        for ($i = 1; $i <= 3; $i++) {
            $first[] = $this->item("a-{$i}", '1000000000000'.$i, "Birinchi {$i}");
            $second[] = $this->item("b-{$i}", '1000000000001'.$i, "Ikkinchi {$i}");
        }

        $this->page(1, $first, total: 6, pages: 2);
        $this->page(2, $second, total: 6, pages: 2);

        $this->artisan('erp:sync-employees')->assertSuccessful();

        $pages = collect(Http::recorded())->map(fn (array $pair): int => (int) $pair[0]['page'])->all();
        $this->assertSame([1, 2], $pages);
        $this->assertSame(6, Employee::query()->whereNotNull('erp_person_id')->count());
    }

    public function test_missing_employee_is_deactivated_and_removed_from_terminals_then_reactivated(): void
    {
        $online = Device::factory()->create(['is_online' => true]);
        $offline = Device::factory()->create(['is_online' => false]);
        $leaver = $this->erpEmployee('p-9', '10000000000009');
        $leaver->devices()->attach([$online->id, $offline->id]);
        $stays = [];

        foreach ([1, 2, 3, 4] as $i) {
            $stays[] = $this->erpEmployee("p-{$i}", '1000000000000'.$i);
        }

        $sync = $this->mock(EmployeeSyncService::class);
        $sync->shouldReceive('removeFromLinkedDevices')
            ->once()
            ->with(Mockery::on(fn (Employee $employee): bool => $employee->is($leaver)), [$online->id])
            ->andReturnUsing(function (Employee $employee, array $ids): array {
                $employee->devices()->detach($ids);

                return ['success' => 1, 'failed' => 0, 'errors' => []];
            });

        $this->page(1, collect($stays)->map(fn (Employee $e): array => $this->item($e->erp_person_id, $e->card, $e->name))->all());

        $this->artisan('erp:sync-employees')->assertSuccessful();

        $leaver->refresh();
        $this->assertNotNull($leaver->erp_deactivated_at);
        $this->assertTrue($leaver->valid_to_dt->lessThanOrEqualTo(now()));
        $this->assertSame(Employee::VALIDITY_EXPIRED, $leaver->validityStatus(now()->addSecond()));
        $this->assertSame([$offline->id], $leaver->devices()->pluck('devices.id')->all());

        foreach ($stays as $employee) {
            $this->assertNull($employee->refresh()->erp_deactivated_at);
        }

        // Ro'yxatga qaytdi: o'chirilmagan edi, muddati yana uzaytiriladi.
        Carbon::setTestNow(now()->addMinutes(11));
        $this->page(1, [
            ...collect($stays)->map(fn (Employee $e): array => $this->item($e->erp_person_id, $e->card, $e->name))->all(),
            $this->item('p-9', '10000000000009', $leaver->name),
        ]);

        $this->artisan('erp:sync-employees')->assertSuccessful();

        $leaver->refresh();
        $this->assertNull($leaver->erp_deactivated_at);
        $this->assertTrue($leaver->valid_to_dt->greaterThan(now()->addYears(9)));
    }

    public function test_nobody_is_deactivated_when_most_disappear_or_list_is_empty_or_changes(): void
    {
        $this->mock(EmployeeSyncService::class)->shouldNotReceive('removeFromLinkedDevices');
        $employees = collect(range(1, 8))->map(fn (int $i): Employee => $this->erpEmployee("p-{$i}", '1000000000000'.$i));

        // 8 tadan 1 tasi qoldi: ERP xatosi deb hisoblanadi.
        $this->page(1, [$this->item('p-1', '10000000000001', 'Bir')]);
        $this->artisan('erp:sync-employees --force')->assertSuccessful();
        $this->assertSame(0, Employee::query()->whereNotNull('erp_deactivated_at')->count());

        // Bo'sh ro'yxat.
        $this->page(1, [], total: 0);
        $this->artisan('erp:sync-employees --force')->assertSuccessful();
        $this->assertSame(0, Employee::query()->whereNotNull('erp_deactivated_at')->count());

        // Sahifalar orasida jami o'zgardi.
        $this->page(1, $employees->take(4)->map(fn (Employee $e): array => $this->item($e->erp_person_id, $e->card, $e->name))->all(), total: 7, pages: 2);
        $this->page(2, [], total: 6, pages: 2);
        $this->artisan('erp:sync-employees --force')->assertSuccessful();
        $this->assertSame(0, Employee::query()->whereNotNull('erp_deactivated_at')->count());
    }

    public function test_without_default_department_and_schedule_only_existing_employees_are_updated(): void
    {
        config(['services.erp_att.department_id' => null, 'services.erp_att.schedule_id' => null]);
        $existing = Employee::factory()->create(['card' => '20000000000002']);

        $this->page(1, [
            $this->item('p-1', '10000000000001', 'Yangi Xodim'),
            $this->item('p-2', '20000000000002', 'Mavjud Xodim'),
        ]);

        $this->artisan('erp:sync-employees')
            ->expectsOutputToContain('yaratilmadi 1')
            ->assertSuccessful();

        $this->assertNull(Employee::query()->where('card', '10000000000001')->first());
        $this->assertSame('Mavjud Xodim', $existing->refresh()->name);
    }

    public function test_unauthorized_and_rate_limited_responses_back_off_without_changes(): void
    {
        $this->spyLogs();
        $employee = $this->erpEmployee('p-1', '10000000000001');

        $this->pages = [1 => 401];
        $this->artisan('erp:sync-employees')->assertFailed();
        $this->assertNull($employee->refresh()->erp_deactivated_at);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $context['status'] === 401);

        // Kutish davrida so'rov ketmaydi.
        $this->artisan('erp:sync-employees')->expectsOutputToContain('kutilmoqda')->assertSuccessful();
        Http::assertSentCount(1);

        $this->pages = [1 => 429];
        $this->artisan('erp:sync-employees --force')->assertFailed();
        Http::assertSentCount(2);
        $this->assertNull($employee->refresh()->erp_deactivated_at);

        // ERP aytgan vaqt (Retry-After: 300) o'tgach yana uriniladi.
        Carbon::setTestNow(now()->addMinutes(6));
        $this->page(1, [$this->item('p-1', '10000000000001', 'Tiklandi')]);
        $this->artisan('erp:sync-employees')->assertSuccessful();
        $this->assertSame('Tiklandi', $employee->refresh()->name);

        $this->assertLogsNeverContain(['10000000000001', self::KEY]);
    }

    public function test_runs_once_per_interval(): void
    {
        $this->page(1, [$this->item('p-1', '10000000000001', 'Bir')]);

        $this->artisan('erp:sync-employees')->assertSuccessful();
        Carbon::setTestNow(now()->addMinutes(5));
        $this->artisan('erp:sync-employees')->assertSuccessful();
        Http::assertSentCount(1);

        Carbon::setTestNow(now()->addMinutes(6));
        $this->artisan('erp:sync-employees')->assertSuccessful();
        Http::assertSentCount(2);
    }

    public function test_does_nothing_when_disabled(): void
    {
        config(['services.erp_att.sync_employees' => false]);

        $this->artisan('erp:sync-employees')->expectsOutputToContain('o‘chiq')->assertSuccessful();

        Http::assertNothingSent();
    }

    private function erpEmployee(string $personId, string $pinfl): Employee
    {
        return Employee::factory()->create([
            'card' => $pinfl,
            'erp_person_id' => $personId,
            'department_id' => $this->department->id,
            'valid_to_dt' => now()->addYear(),
        ]);
    }

    /**
     * @param  list<string>  $departments
     * @param  list<string>  $positions
     * @return array<string, mixed>
     */
    private function item(string $personId, ?string $pinfl, string $fullName, array $departments = [], array $positions = []): array
    {
        return compact('personId', 'pinfl', 'fullName', 'departments', 'positions');
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function page(int $number, array $items, ?int $total = null, int $pages = 1): void
    {
        $this->pages[$number] = ['items' => $items, 'total' => $total ?? count($items), 'pages' => $pages];
    }

    private function respond(Request $request)
    {
        $page = (int) $request['page'];
        $data = $this->pages[$page] ?? ['items' => [], 'total' => 0, 'pages' => 1];

        if (is_int($data)) {
            return Http::response(['error' => ['code' => 'ERR']], $data, $data === 429 ? ['Retry-After' => '300'] : []);
        }

        return Http::response(['payload' => [
            'items' => $data['items'],
            'page' => ['number' => $page, 'size' => 500, 'totalElements' => $data['total'], 'totalPages' => $data['pages']],
            'asOf' => '2026-12-21',
        ]]);
    }

    /** Log::spy + har log yozuvini matn sifatida yig'ish (PINFL va kalit tekshiruvi uchun). */
    private function spyLogs(): void
    {
        Log::spy()
            ->shouldReceive('debug', 'info', 'notice', 'warning', 'error', 'critical')
            ->andReturnUsing(function (...$args): void {
                $this->logged[] = json_encode($args, JSON_UNESCAPED_UNICODE);
            });
    }

    /**
     * @param  list<string>  $secrets
     */
    private function assertLogsNeverContain(array $secrets): void
    {
        $this->assertNotEmpty($this->logged, 'Tekshirish uchun kamida bitta log yozuvi bo‘lishi kerak');

        foreach ($this->logged as $line) {
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, $line);
            }
        }
    }
}
