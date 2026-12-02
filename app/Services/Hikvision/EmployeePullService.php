<?php

namespace App\Services\Hikvision;

use App\Models\Department;
use App\Models\Device;
use App\Models\Employee;
use App\Models\Face;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Employees\EmployeeName;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class EmployeePullService
{
    /**
     * Qo‘lda tortishda bitta so‘rovning vaqt chegarasi (nginx odatda 60 soniya kutadi). Xodimlar orasida tekshiriladi:
     * bitta xodimning yuzi eng yomon holatda 5 ta so‘rov × 10 soniya kutishi mumkin.
     */
    private const MANUAL_PULL_SECONDS = 10;

    private const EMPTY_COUNTS = ['created' => 0, 'updated' => 0, 'linked' => 0, 'skipped' => 0, 'failed' => 0, 'faces' => 0];

    public function __construct(
        private readonly HikvisionUserService $userService,
        private readonly DeviceRemovalService $removals,
    ) {}

    /**
     * @return array{created:int, updated:int, linked:int, skipped:int, failed:int, faces:int}
     */
    public function pullAllDevices(): array
    {
        $created = 0;
        $updated = 0;
        $linked = 0;
        $skipped = 0;
        $failed = 0;
        $faces = 0;

        Device::query()
            ->where('is_online', true)
            ->orderBy('id')
            ->each(function (Device $device) use (&$created, &$updated, &$linked, &$skipped, &$failed, &$faces): void {
                if (! $device->hasIsapiCredentials()) {
                    $failed++;

                    return;
                }

                try {
                    $result = $this->pullDevice($device);
                    $created += $result['created'];
                    $updated += $result['updated'];
                    $linked += $result['linked'];
                    $skipped += $result['skipped'];
                    $faces += $result['faces'];
                } catch (\Throwable $exception) {
                    $failed++;
                    Log::warning('Hikvision: xodimlarni tortib olishda xatolik', [
                        'device_id' => $device->id,
                        'message' => $exception->getMessage(),
                    ]);
                }
            });

        if ($created + $updated + $linked + $faces > 0) {
            Log::info('Hikvision: xodimlar tortib olindi', compact(
                'created',
                'updated',
                'linked',
                'skipped',
                'failed',
                'faces',
            ));
        }

        return compact('created', 'updated', 'linked', 'skipped', 'failed', 'faces');
    }

    /**
     * Qo‘lda tortishning bitta qadami: qurilmadagi xodimlarning $position dan boshlangan bitta sahifasi. Hammasi bitta
     * so‘rovda tortilsa, yuz rasmlari sababli nginx 504 qaytarardi. `next_position` null bo‘lguncha qayta chaqiriladi.
     *
     * @return array{status:'success'|'failed', device_id:int, device_name:string, device_ip:?string, created:int, updated:int, linked:int, skipped:int, failed:int, faces:int, position:int, total:int, next_position:?int, message:?string}
     */
    public function pullPage(Device $device, int $position = 0): array
    {
        $answer = [
            'status' => 'failed',
            'device_id' => $device->id,
            'device_name' => $device->name,
            'device_ip' => $device->ip_address,
            ...self::EMPTY_COUNTS,
            'position' => $position,
            'total' => 0,
            'next_position' => null,
            'message' => null,
        ];

        if (! $device->hasIsapiCredentials()) {
            return [...$answer, 'message' => 'Login/parol sozlanmagan'];
        }

        $startedAt = now();

        try {
            $page = $this->userService->fetchUsersPage($device, $position);
        } catch (\Throwable $exception) {
            Log::warning('Hikvision: qo‘lda xodim tortishda xatolik', [
                'device_id' => $device->id,
                'position' => $position,
                'message' => $exception->getMessage(),
            ]);

            return [...$answer, 'message' => Str::limit($exception->getMessage(), 250)];
        }

        $department = $this->resolveImportDepartment();
        $schedule = $this->resolveImportSchedule();
        $counts = self::EMPTY_COUNTS;
        $done = 0;

        foreach ($page['users'] as $user) {
            $this->importUser($device, $user, $department, $schedule, $counts);
            $done++;

            if ($startedAt->diffInSeconds(now()) >= self::MANUAL_PULL_SECONDS) {
                break;
            }
        }

        $reached = $position + $done;

        return [
            ...$answer,
            ...$counts,
            'status' => 'success',
            'position' => $reached,
            'total' => max($page['total'], $reached),
            'next_position' => $done < count($page['users']) || $page['more'] ? $reached : null,
        ];
    }

    /**
     * @return array{created:int, updated:int, linked:int, skipped:int, failed:int, faces:int}
     */
    public function pullDevice(Device $device): array
    {
        $counts = self::EMPTY_COUNTS;

        if (! $device->hasIsapiCredentials()) {
            return $counts;
        }

        $users = $this->userService->fetchAllUsers($device);
        $department = $this->resolveImportDepartment();
        $schedule = $this->resolveImportSchedule();

        foreach ($users as $user) {
            $this->importUser($device, $user, $department, $schedule, $counts);
        }

        return $counts;
    }

    /**
     * Bitta xodimni saqlaydi va natijani $counts ga qo‘shadi; xato bo‘lsa qolganlari to‘xtamaydi.
     *
     * @param  array{employeeNo:string, name:string, beginTime:?string, endTime:?string, picURL?:?string}  $user
     * @param  array{created:int, updated:int, linked:int, skipped:int, failed:int, faces:int}  $counts
     */
    private function importUser(Device $device, array $user, Department $department, Schedule $schedule, array &$counts): void
    {
        $employeeNo = trim((string) ($user['employeeNo'] ?? ''));

        // Tizimdan o‘chirilgan xodim terminaldan qaytib tizimga tushmasin.
        if ($employeeNo === '' || $this->removals->blocksPull($device, $employeeNo)) {
            $counts['skipped']++;

            return;
        }

        try {
            $result = DB::transaction(fn (): array => $this->upsertAndLink($device, $user, $employeeNo, $department, $schedule));
        } catch (\Throwable $exception) {
            $counts['failed']++;
            Log::warning('Hikvision: xodim import xatoligi', [
                'device_id' => $device->id,
                'employee_no' => $employeeNo,
                'message' => $exception->getMessage(),
            ]);

            return;
        }

        $counts[$result['outcome']]++;

        if ($result['face_saved']) {
            $counts['faces']++;
        }
    }

    /**
     * @param  array{employeeNo:string, name:string, beginTime:?string, endTime:?string, picURL?:?string}  $user
     * @return array{outcome:'created'|'updated'|'linked'|'skipped', face_saved:bool}
     */
    private function upsertAndLink(
        Device $device,
        array $user,
        string $employeeNo,
        Department $department,
        Schedule $schedule,
    ): array {
        // JSHSHIR (card) butun tizimda unikal: boshqa bo‘lim xodimi ham topilishi kerak (aks holda dublikat
        // yaratishga urinib xato beradi), lekin bo‘limga cheklangan foydalanuvchi uni o‘zgartirmaydi.
        $existing = Employee::query()->withoutGlobalScopes()->where('card', $employeeNo)->first();

        if ($existing !== null && ! Employee::query()->whereKey($existing->id)->exists()) {
            return ['outcome' => 'skipped', 'face_saved' => false];
        }

        $name = trim((string) ($user['name'] ?? ''));
        $name = $name !== '' ? $name : 'Xodim '.$employeeNo;
        $validFrom = $this->parseDeviceTime($user['beginTime'] ?? null) ?? now()->startOfDay();
        $validTo = $this->parseDeviceTime($user['endTime'] ?? null) ?? now()->addYears(10)->endOfDay();
        $gender = $this->mapDeviceGender($user['gender'] ?? null);

        if ($existing === null) {
            $employee = Employee::query()->create([
                'name' => $name,
                ...EmployeeName::split($name),
                'card' => $employeeNo,
                'gender' => $gender,
                'department_id' => $department->id,
                'schedule_id' => $schedule->id,
                'valid_from_dt' => $validFrom,
                'valid_to_dt' => $validTo,
            ]);
            $outcome = 'created';
        } else {
            $employee = $existing;
            $fill = [
                'name' => $name,
                'valid_from_dt' => $validFrom,
                'valid_to_dt' => $validTo,
            ];

            // Ism o‘zgarmagan bo‘lsa, formada ajratilgan Familiya / Ism / Otasining ismi saqlanadi.
            if ($existing->name !== $name) {
                $fill += EmployeeName::split($name);
            }

            if ($gender !== null) {
                $fill['gender'] = $gender;
            }

            $employee->fill($fill);
            $wasChanged = $employee->isDirty();
            $employee->save();
            $outcome = $wasChanged ? 'updated' : null;
        }

        $alreadyLinked = $device->employees()
            ->where('employees.id', $employee->id)
            ->exists();

        $device->employees()->syncWithoutDetaching([
            $employee->id => [
                'synced_at' => now(),
                'sync_error' => null,
            ],
        ]);

        $faceSaved = $this->syncPulledFace(
            $device,
            $employee,
            $employeeNo,
            $user['picURL'] ?? null,
        );

        if ($outcome === null) {
            $outcome = $alreadyLinked ? 'skipped' : 'linked';
        }

        // Faqat yuz yangilandi — "skipped" o‘rniga updated
        if ($faceSaved && $outcome === 'skipped') {
            $outcome = 'updated';
        }

        return [
            'outcome' => $outcome,
            'face_saved' => $faceSaved,
        ];
    }

    private function syncPulledFace(
        Device $device,
        Employee $employee,
        string $employeeNo,
        ?string $picUrl,
    ): bool {
        if ($this->removals->blocksFacePull($device, $employeeNo)) {
            return false;
        }

        try {
            $base64 = $this->userService->downloadFaceBase64($device, $employeeNo, $picUrl);
        } catch (\Throwable $exception) {
            Log::warning('Hikvision: yuz tortib olishda xatolik', [
                'device_id' => $device->id,
                'employee_no' => $employeeNo,
                'message' => $exception->getMessage(),
            ]);

            return false;
        }

        if ($base64 === null || $base64 === '') {
            return false;
        }

        $existingFace = $employee->face;

        if ($existingFace instanceof Face && hash_equals((string) $existingFace->face, $base64)) {
            return false;
        }

        Face::query()->updateOrCreate(
            ['employee_id' => $employee->id],
            ['face' => $base64],
        );

        return true;
    }

    private function resolveImportDepartment(): Department
    {
        // Bo‘limga cheklangan foydalanuvchi tortgan yangi xodimlar uning bo‘limiga tushadi — aks holda ularni ko‘rmaydi.
        $user = auth()->user();

        if ($user instanceof User && $user->isDepartmentScoped() && $user->department !== null) {
            return $user->department;
        }

        $name = (string) config('hikvision.employees_pull_department', 'Qurilmadan');

        return Department::query()->firstOrCreate(['name' => $name]);
    }

    private function resolveImportSchedule(): Schedule
    {
        $name = (string) config('hikvision.employees_pull_schedule', 'Standart');

        // Import jadvali umumiy bo‘ladi: uni tortgan foydalanuvchi yoki bo‘limga bog‘liq emas.
        return Schedule::query()->withoutGlobalScopes()->whereNull('department_id')->firstOrCreate(
            ['name' => $name],
            [
                'enter_time' => '09:00',
                'exit_time' => '18:00',
            ],
        );
    }

    private function parseDeviceTime(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function mapDeviceGender(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $normalized = strtolower(trim((string) $value));

        return match ($normalized) {
            '1', 'male', 'man', 'erkak' => Employee::GENDER_MALE,
            '2', 'female', 'woman', 'ayol' => Employee::GENDER_FEMALE,
            default => null,
        };
    }
}
