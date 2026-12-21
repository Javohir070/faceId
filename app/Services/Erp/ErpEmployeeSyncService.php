<?php

namespace App\Services\Erp;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Group;
use App\Models\Schedule;
use App\Services\Employees\EmployeeName;
use App\Services\Hikvision\EmployeeSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * ERP'dagi tashkilot xodimlarini faceId `employees` jadvaliga ko'chiradi: GET {url}/ext/att/v1/employees.
 *
 * - JSHSHIR (employees.card) = ERP pinfl. PINFL'siz xodim o'tkazib yuboriladi (logda faqat soni).
 * - Mavjud xodimning ismi va lavozimi yangilanadi; yangisi ERP_SYNC_DEPARTMENT_ID / ERP_SYNC_SCHEDULE_ID ga
 *   yoziladi. ERP bo'limi nomi guruh nomiga mos kelsa, xodim shu guruhga tushadi (yangisi guruh bo'limiga).
 * - Ro'yxatda yo'q, avval ERP'dan kelgan xodim o'chirilmaydi: amal qilish muddati shu daqiqada tugaydi
 *   (erp_deactivated_at) va ERP_SYNC_REMOVE_FROM_DEVICES bo'lsa u yozilgan terminallardan olib tashlanadi.
 *   Ro'yxatga qaytsa, muddati yana uzaytiriladi (terminalga qaytarish — Sinxronizatsiya orqali).
 * - Yuzga tegmaydi: yuz terminalda olinadi.
 *
 * Ro'yxat to'liq o'qilmasa (xato, sahifalar orasida jami o'zgardi, ro'yxat bo'sh) yoki ERP xodimlarining yarmidan
 * ko'pi birdan chiqib ketsa, hech kim deaktiv qilinmaydi. PINFL logga yozilmaydi.
 */
class ErpEmployeeSyncService
{
    public const BACKOFF_CHANNEL = 'employees';

    public const PAGE_SIZE = 500;

    /** ERP xodimlar ro'yxati uchun 10 so'rov/daqiqa: 9-sahifadan keyin so'rovlar orasida kutiladi. */
    private const FREE_PAGES = 9;

    private const PAGE_DELAY_SECONDS = 7;

    private const MAX_PAGES = 200;

    private const NEXT_RUN_KEY = 'erp:employees:next_run_at';

    private const MAX_DEACTIVATE_SHARE = 0.5;

    /** Kichik ro'yxatda bir-ikki kishining ketishi to'siqqa urilmasin. */
    private const MIN_DEACTIVATE_LIMIT = 3;

    private const REMOVAL_TIME_BUDGET_SECONDS = 30;

    public function __construct(
        private readonly ErpClient $client,
        private readonly ErpBackoff $backoff,
        private readonly EmployeeSyncService $deviceSync,
    ) {}

    public function isEnabled(): bool
    {
        return $this->client->isConfigured() && (bool) config('services.erp_att.sync_employees', true);
    }

    /**
     * @return array{status: string, created: int, updated: int, unchanged: int, reactivated: int, deactivated: int,
     *     skipped_no_pinfl: int, skipped_no_defaults: int, removed_from_devices: int, removal_failed: int}
     */
    public function sync(bool $force = false): array
    {
        $result = [
            'status' => 'ok',
            'created' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'reactivated' => 0,
            'deactivated' => 0,
            'skipped_no_pinfl' => 0,
            'skipped_no_defaults' => 0,
            'removed_from_devices' => 0,
            'removal_failed' => 0,
        ];

        if (! $this->isEnabled()) {
            return ['status' => 'disabled'] + $result;
        }

        if (! $force && ! $this->backoff->ready(self::BACKOFF_CHANNEL)) {
            return ['status' => 'waiting'] + $result;
        }

        if (! $force && ! $this->isDue()) {
            return ['status' => 'not_due'] + $result;
        }

        $fetched = $this->fetchAll();

        if ($fetched === null) {
            return ['status' => 'failed'] + $result;
        }

        $this->backoff->succeed(self::BACKOFF_CHANNEL);
        Cache::put(self::NEXT_RUN_KEY, now()->addMinutes($this->interval())->getTimestamp(), now()->addDay());

        $runAt = CarbonImmutable::now()->startOfSecond();
        $seenIds = $this->upsertAll($fetched['items'], $runAt, $result);

        foreach (array_chunk($seenIds, 500) as $ids) {
            Employee::withoutGlobalScopes()->whereIn('id', $ids)->update(['erp_synced_at' => $runAt]);
        }

        if ($fetched['complete'] && $seenIds !== []) {
            $result['deactivated'] = $this->deactivateMissing($runAt);
        } elseif (! $fetched['complete']) {
            Log::warning('ERP xodimlar: ro\'yxat o\'qish davomida o\'zgardi, bu safar hech kim deaktiv qilinmadi.');
        }

        if ($result['skipped_no_pinfl'] > 0) {
            Log::warning('ERP xodimlar: PINFL\'siz xodimlar o\'tkazib yuborildi.', ['count' => $result['skipped_no_pinfl']]);
        }

        if ($result['skipped_no_defaults'] > 0) {
            Log::warning('ERP xodimlar: yangi xodimlar yaratilmadi (ERP_SYNC_DEPARTMENT_ID va ERP_SYNC_SCHEDULE_ID ni tekshiring).', [
                'count' => $result['skipped_no_defaults'],
            ]);
        }

        if ((bool) config('services.erp_att.remove_from_devices', true)) {
            [$result['removed_from_devices'], $result['removal_failed']] = $this->removeDeactivatedFromDevices();
        }

        return $result;
    }

    private function isDue(): bool
    {
        $next = Cache::get(self::NEXT_RUN_KEY);

        return $next === null || CarbonImmutable::now()->getTimestamp() >= (int) $next;
    }

    private function interval(): int
    {
        return max(1, (int) config('services.erp_att.employees_interval', 10));
    }

    /**
     * Hamma sahifalar ketma-ket. Xatoda null (kutish ErpBackoff'da). complete = jami sahifalar orasida o'zgarmadi.
     *
     * @return array{items: list<array<string, mixed>>, complete: bool}|null
     */
    private function fetchAll(): ?array
    {
        $items = [];
        $complete = true;
        $total = null;
        $totalPages = 1;

        for ($page = 1; $page <= min($totalPages, self::MAX_PAGES); $page++) {
            if ($page > self::FREE_PAGES) {
                Sleep::for(self::PAGE_DELAY_SECONDS)->seconds();
            }

            $payload = $this->fetchPage($page);

            if ($payload === null) {
                return null;
            }

            foreach ((array) data_get($payload, 'items', []) as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }

            $pageTotal = data_get($payload, 'page.totalElements');
            $totalPages = max(1, (int) data_get($payload, 'page.totalPages', 1));

            if ($total !== null && $pageTotal !== $total) {
                $complete = false;
            }

            $total = $pageTotal;
        }

        if ($totalPages > self::MAX_PAGES || $items === []) {
            $complete = false;
        }

        return ['items' => $items, 'complete' => $complete];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchPage(int $page): ?array
    {
        try {
            $response = $this->client->get('employees', ['page' => $page, 'size' => self::PAGE_SIZE]);
        } catch (ConnectionException) {
            Log::warning('ERP xodimlar: ERP bilan aloqa yo\'q, keyinroq qayta uriniladi.', ['page' => $page]);
            $this->backoff->fail(self::BACKOFF_CHANNEL);

            return null;
        }

        if ($response->successful()) {
            $payload = $response->json('payload') ?? $response->json();

            if (is_array($payload) && is_array(data_get($payload, 'items'))) {
                return $payload;
            }

            Log::error('ERP xodimlar: javob kutilgan ko\'rinishda emas.', ['page' => $page, 'status' => $response->status()]);
            $this->backoff->fail(self::BACKOFF_CHANNEL);

            return null;
        }

        $context = ['page' => $page, 'status' => $response->status(), 'code' => ErpClient::errorCode($response)];

        if (in_array($response->status(), [401, 403], true)) {
            Log::error('ERP xodimlar: kalit qabul qilinmadi (ERP_ATT_KEY tashkilot shlyuz kaliti bo\'lishi kerak).', $context);
        } else {
            Log::warning('ERP xodimlar: ERP ro\'yxatni bermadi, keyinroq qayta uriniladi.', $context);
        }

        $this->backoff->fail(
            self::BACKOFF_CHANNEL,
            $response->status() === 429 ? ErpClient::retryAfterSeconds($response) : null,
        );

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $result
     * @return list<int> ro'yxatda bor xodimlar id'lari
     */
    private function upsertAll(array $items, CarbonImmutable $runAt, array &$result): array
    {
        $groups = $this->groupsByName();
        $defaults = $this->defaults();
        $seenPinfl = [];
        $seenIds = [];

        foreach ($items as $item) {
            $pinfl = data_get($item, 'pinfl');
            $personId = trim((string) data_get($item, 'personId', ''));

            if (! is_string($pinfl) || preg_match('/^\d{14}$/', $pinfl) !== 1 || $personId === '') {
                $result['skipped_no_pinfl']++;

                continue;
            }

            if (isset($seenPinfl[$pinfl])) {
                continue;
            }

            $seenPinfl[$pinfl] = true;

            $fullName = EmployeeName::clean(is_string(data_get($item, 'fullName')) ? data_get($item, 'fullName') : null);
            $position = $this->joined(data_get($item, 'positions'));
            $group = $this->matchGroup(data_get($item, 'departments'), $groups);

            $employee = Employee::withoutGlobalScopes()->where('card', $pinfl)->first();

            // PINFL asosiy kalit: shu personId boshqa xodimda qolgan bo'lsa (ERP'da PINFL tuzatilgan), undan olinadi.
            Employee::withoutGlobalScopes()
                ->where('erp_person_id', $personId)
                ->when($employee !== null, fn ($query) => $query->whereKeyNot($employee->id))
                ->update(['erp_person_id' => null]);

            if ($employee === null) {
                $created = $this->create($pinfl, $personId, $fullName, $position, $group, $defaults, $runAt);

                if ($created === null) {
                    $result['skipped_no_defaults']++;

                    continue;
                }

                $result['created']++;
                $seenIds[] = $created->id;

                continue;
            }

            $fill = ['erp_person_id' => $personId];

            if ($fullName !== null && $employee->name !== $fullName) {
                $fill += ['name' => $fullName, ...EmployeeName::split($fullName)];
            }

            if ($position !== null) {
                $fill['position'] = $position;
            }

            if ($group !== null && (int) $group->department_id === (int) $employee->department_id) {
                $fill['group_id'] = $group->id;
            }

            if ($employee->erp_deactivated_at !== null) {
                $fill['erp_deactivated_at'] = null;
                $fill['valid_to_dt'] = now()->addYears(10)->endOfDay();
                $result['reactivated']++;
            }

            $employee->fill($fill);

            if ($employee->isDirty()) {
                $employee->save();
                $result['updated']++;
            } else {
                $result['unchanged']++;
            }

            $seenIds[] = $employee->id;
        }

        return $seenIds;
    }

    /**
     * @param  array{department_id: ?int, schedule: ?Schedule}  $defaults
     */
    private function create(
        string $pinfl,
        string $personId,
        ?string $fullName,
        ?string $position,
        ?Group $group,
        array $defaults,
        CarbonImmutable $runAt,
    ): ?Employee {
        $schedule = $defaults['schedule'];
        $departmentId = $group?->department_id ?? $defaults['department_id'];

        // Bo'limga tegishli jadval faqat o'sha bo'lim xodimiga (AvailableSchedule qoidasi).
        if ($schedule !== null && $schedule->department_id !== null && (int) $schedule->department_id !== (int) $departmentId) {
            $departmentId = $defaults['department_id'];
            $group = null;
        }

        if ($schedule === null || $departmentId === null) {
            return null;
        }

        $name = $fullName ?? 'ERP xodimi';

        return Employee::query()->create([
            'name' => $name,
            ...EmployeeName::split($name),
            'card' => $pinfl,
            'position' => $position,
            'department_id' => $departmentId,
            'group_id' => $group !== null && (int) $group->department_id === (int) $departmentId ? $group->id : null,
            'schedule_id' => $schedule->id,
            'valid_from_dt' => now()->startOfDay(),
            'valid_to_dt' => now()->addYears(10)->endOfDay(),
            'erp_person_id' => $personId,
            'erp_synced_at' => $runAt,
        ]);
    }

    private function deactivateMissing(CarbonImmutable $runAt): int
    {
        $active = Employee::withoutGlobalScopes()
            ->whereNotNull('erp_person_id')
            ->whereNull('erp_deactivated_at');

        $total = (clone $active)->count();
        $missing = (clone $active)
            ->where(fn ($query) => $query->whereNull('erp_synced_at')->orWhere('erp_synced_at', '<', $runAt))
            ->get();

        if ($missing->isEmpty()) {
            return 0;
        }

        $limit = max(self::MIN_DEACTIVATE_LIMIT, (int) floor($total * self::MAX_DEACTIVATE_SHARE));

        if ($missing->count() > $limit) {
            Log::error('ERP xodimlar: ro\'yxatdan juda ko\'p xodim chiqib ketdi, bu safar hech kim deaktiv qilinmadi.', [
                'missing' => $missing->count(),
                'active' => $total,
            ]);

            return 0;
        }

        $now = now();

        foreach ($missing as $employee) {
            $employee->erp_deactivated_at = $now;

            if ($employee->valid_to_dt === null || $employee->valid_to_dt->greaterThan($now)) {
                $employee->valid_to_dt = $now;
            }

            $employee->save();
        }

        Log::info('ERP xodimlar: ro\'yxatda yo\'q xodimlar deaktiv qilindi.', ['count' => $missing->count()]);

        return $missing->count();
    }

    /**
     * Deaktiv xodimlar yozilgan onlayn terminallardan olib tashlanadi; ulgurilmagani keyingi safar takrorlanadi.
     *
     * @return array{0: int, 1: int}
     */
    private function removeDeactivatedFromDevices(): array
    {
        $startedAt = microtime(true);
        $removed = 0;
        $failed = 0;

        $employees = Employee::withoutGlobalScopes()
            ->whereNotNull('erp_deactivated_at')
            ->whereHas('devices', fn ($query) => $query->withoutGlobalScopes()->where('is_online', true))
            ->orderBy('id')
            ->get();

        foreach ($employees as $employee) {
            if (microtime(true) - $startedAt >= self::REMOVAL_TIME_BUDGET_SECONDS) {
                break;
            }

            $deviceIds = $employee->devices()
                ->withoutGlobalScopes()
                ->where('is_online', true)
                ->pluck('devices.id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $outcome = $this->deviceSync->removeFromLinkedDevices($employee, $deviceIds);
            $removed += $outcome['success'];
            $failed += $outcome['failed'];
        }

        if ($failed > 0) {
            Log::warning('ERP xodimlar: deaktiv xodimlarning bir qismi terminaldan olinmadi, keyingi safar takrorlanadi.', [
                'failed' => $failed,
            ]);
        }

        return [$removed, $failed];
    }

    /**
     * @return Collection<string, Group> kichik harfdagi nom → guruh (nomi takrorlangan guruhlar chiqariladi)
     */
    private function groupsByName(): Collection
    {
        return Group::withoutGlobalScopes()
            ->get(['id', 'name', 'department_id'])
            ->groupBy(fn (Group $group): string => mb_strtolower(trim((string) $group->name)))
            ->filter(fn (Collection $same): bool => $same->count() === 1)
            ->map(fn (Collection $same): Group => $same->first());
    }

    /**
     * @param  Collection<string, Group>  $groups
     */
    private function matchGroup(mixed $departments, Collection $groups): ?Group
    {
        foreach ((array) $departments as $department) {
            if (! is_string($department)) {
                continue;
            }

            $group = $groups->get(mb_strtolower(trim($department)));

            if ($group !== null) {
                return $group;
            }
        }

        return null;
    }

    private function joined(mixed $values): ?string
    {
        $joined = collect((array) $values)
            ->filter(fn ($value): bool => is_string($value) && trim($value) !== '')
            ->map(fn (string $value): string => trim($value))
            ->unique()
            ->implode(', ');

        return $joined === '' ? null : mb_substr($joined, 0, 255);
    }

    /**
     * @return array{department_id: ?int, schedule: ?Schedule}
     */
    private function defaults(): array
    {
        $departmentId = config('services.erp_att.department_id');
        $scheduleId = config('services.erp_att.schedule_id');

        $department = filled($departmentId) ? Department::query()->find((int) $departmentId) : null;
        $schedule = filled($scheduleId) ? Schedule::withoutGlobalScopes()->find((int) $scheduleId) : null;

        return ['department_id' => $department?->id, 'schedule' => $schedule];
    }
}
