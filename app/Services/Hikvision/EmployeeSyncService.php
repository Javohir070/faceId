<?php

namespace App\Services\Hikvision;

use App\Jobs\Hikvision\ClearDeviceUsersJob;
use App\Jobs\Hikvision\RemoveHikvisionUsersJob;
use App\Jobs\Hikvision\SyncDeviceEmployeesJob;
use App\Jobs\Hikvision\SyncEmployeeJob;
use App\Jobs\Hikvision\TransferEmployeesJob;
use App\Models\Device;
use App\Models\DeviceRemoval;
use App\Models\Employee;
use App\Models\Scopes\AssignedDevicesScope;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class EmployeeSyncService
{
    /** Shu odam ayni paytda terminaldan o‘chirilayotgan bo‘lsa, tugashini shuncha soniya kutadi. */
    private const PUSH_WAIT_SECONDS = 30;

    public function __construct(
        private readonly HikvisionUserService $userService,
        private readonly DeviceRemovalService $removals,
    ) {}

    /**
     * @param  list<int>  $deviceIds
     * @param  list<int>  $employeeIds
     */
    public function queueTransfer(array $deviceIds, array $employeeIds): void
    {
        TransferEmployeesJob::dispatch($deviceIds, $employeeIds);
    }

    public function queueSyncEmployee(Employee $employee, ?Device $device = null): void
    {
        SyncEmployeeJob::dispatch(
            $employee->id,
            $device !== null ? [$device->id] : null,
        );
    }

    public function queueSyncAllEmployees(Device $device): void
    {
        SyncDeviceEmployeesJob::dispatch($device->id);
    }

    /**
     * @param  list<int>  $deviceIds
     */
    public function queueRemoveFromDevices(Employee $employee, array $deviceIds): void
    {
        if ($deviceIds === []) {
            return;
        }

        RemoveHikvisionUsersJob::dispatch($employee->card, $deviceIds, $employee->id);
    }

    /**
     * @param  list<int>  $employeeIds
     */
    public function queueRemoveEmployeesFromDevice(Device $device, array $employeeIds): void
    {
        if ($employeeIds === []) {
            return;
        }

        $employees = Employee::query()
            ->whereIn('id', $employeeIds)
            ->whereHas(
                'devices',
                fn ($query) => $query->where('devices.id', $device->id),
            )
            ->get(['id', 'card']);

        foreach ($employees as $employee) {
            $this->queueRemoveFromDevices($employee, [$device->id]);
        }
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array{success:int, failed:int}
     */
    public function removeEmployeesFromDevice(Device $device, array $employeeIds): array
    {
        if ($employeeIds === []) {
            return ['success' => 0, 'failed' => 0];
        }

        $employees = Employee::query()
            ->whereIn('id', $employeeIds)
            ->whereHas(
                'devices',
                fn ($query) => $query->where('devices.id', $device->id),
            )
            ->get();

        $success = 0;
        $failed = 0;

        foreach ($employees as $employee) {
            $result = $this->removeFromDevices($employee, [$device->id]);
            $success += $result['success'];
            $failed += $result['failed'];
        }

        return ['success' => $success, 'failed' => $failed];
    }

    public function queueClearDeviceUsers(Device $device): void
    {
        ClearDeviceUsersJob::dispatch($device->id);
    }

    /**
     * @param  list<int>  $deviceIds
     * @param  list<int>  $employeeIds
     * @return array{success:int, failed:int, skipped:int}
     */
    public function transfer(array $deviceIds, array $employeeIds): array
    {
        $devices = Device::query()->whereIn('id', $deviceIds)->get()
            ->filter(fn (Device $device): bool => $device->hasIsapiCredentials())
            ->values();
        $employees = Employee::query()->with('face')->whereIn('id', $employeeIds)->get();

        $success = 0;
        $failed = 0;
        $skipped = 0;

        if ($devices->isEmpty() || $employees->isEmpty()) {
            return [
                'success' => 0,
                'failed' => 0,
                'skipped' => max($employees->count(), 1),
            ];
        }

        $onlineDevices = $devices->filter(fn (Device $device): bool => $device->is_online)->values();
        $offlineDevices = $devices->filter(fn (Device $device): bool => ! $device->is_online)->values();

        // Online bor bo‘lsa faqat ular — offline timeoutdan saqlaydi.
        // Hammasi offline bo‘lsa (eski holat) baribir uriniladi.
        if ($onlineDevices->isNotEmpty()) {
            $targetDevices = $onlineDevices;
            $skipped = $offlineDevices->count() * $employees->count();
        } else {
            $targetDevices = $devices;
        }

        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }

        foreach ($employees as $employee) {
            if (! $this->hasUsableFace($employee)) {
                foreach ($targetDevices as $device) {
                    $this->markSkippedNoFace($employee, $device);
                    $skipped++;
                }

                continue;
            }

            foreach ($targetDevices as $device) {
                $synced = $this->pushToDevice($employee, $device);
                $synced ? $success++ : $failed++;
            }
        }

        Log::info('Hikvision: sinxron yuborish yakunlandi', [
            'devices' => $deviceIds,
            'employees' => $employeeIds,
            'success' => $success,
            'failed' => $failed,
            'skipped' => $skipped,
        ]);

        return ['success' => $success, 'failed' => $failed, 'skipped' => $skipped];
    }

    /**
     * Bitta xodimni bitta qurilmaga yuborish (progress modal uchun).
     *
     * @return array{
     *     status: 'success'|'failed'|'skipped',
     *     message: string,
     *     device_id: int,
     *     device_ip: string,
     *     device_name: string,
     *     employee_id: int,
     *     employee_name: string,
     *     employee_card: string
     * }
     */
    public function transferOne(Device $device, Employee $employee): array
    {
        $employee->loadMissing('face');

        $base = [
            'device_id' => $device->id,
            'device_ip' => (string) $device->ip_address,
            'device_name' => (string) $device->name,
            'employee_id' => $employee->id,
            'employee_name' => (string) $employee->name,
            'employee_card' => (string) $employee->card,
        ];

        if (! $device->hasIsapiCredentials()) {
            return [
                ...$base,
                'status' => 'failed',
                'message' => 'Login/parol sozlanmagan',
            ];
        }

        if (! $device->is_online) {
            return [
                ...$base,
                'status' => 'skipped',
                'message' => 'device disconnected',
            ];
        }

        if (! $this->hasUsableFace($employee)) {
            $this->markSkippedNoFace($employee, $device);

            return [
                ...$base,
                'status' => 'skipped',
                'message' => 'Yuz rasmi yo‘q',
            ];
        }

        try {
            $synced = $this->pushToDevice($employee, $device);
        } catch (\Throwable $exception) {
            return [
                ...$base,
                'status' => 'failed',
                'message' => $exception->getMessage(),
            ];
        }

        if ($synced) {
            return [
                ...$base,
                'status' => 'success',
                'message' => 'OK',
            ];
        }

        $error = $employee->devices()
            ->where('devices.id', $device->id)
            ->first()
            ?->pivot
            ?->sync_error;

        return [
            ...$base,
            'status' => 'failed',
            'message' => $error ?: 'ISAPI javob bermadi',
        ];
    }

    public function syncEmployee(Employee $employee, ?Device $device = null): void
    {
        foreach ($this->resolveDevices($employee, $device) as $target) {
            if (! $this->hasUsableFace($employee)) {
                $this->markSkippedNoFace($employee, $target);

                continue;
            }

            $this->pushToDevice($employee, $target);
        }
    }

    public function removeEmployee(Employee $employee, ?Device $device = null): void
    {
        if ($device !== null) {
            $this->removeFromDevices($employee, [$device->id]);

            return;
        }

        $this->removeFromDevices($employee, $employee->devices()->pluck('devices.id')->all());
    }

    /**
     * Foydalanuvchi tanlagan terminallardan olib tashlash. AssignedDevicesScope saqlanadi: kirgan foydalanuvchiga
     * biriktirilmagan terminal id’si (soxta so‘rov) jim tushib qoladi — terminallar boshqa tizimlar bilan umumiy.
     *
     * @param  list<int>  $deviceIds
     * @return array{success:int, failed:int, errors:list<array{ip:string, message:string}>}
     */
    public function removeFromDevices(Employee $employee, array $deviceIds): array
    {
        return $this->removeFromDeviceModels($employee, Device::query()->whereIn('id', $deviceIds)->get());
    }

    /**
     * Xodim yozilgan terminallardan tizim darajasida olib tashlash (Integratsiya API da xodimni o‘chirish).
     * Id’lar chaqiruvchida faqat xodimning `device_employee` bog‘lanishlaridan olinadi; AssignedDevicesScope ataylab
     * olib tashlanadi — API foydalanuvchisiga biriktirilmagan terminal tushib qolsa, xodim o‘sha terminalda qolib,
     * eshikdan o‘taverardi. Panel tanlovidan kelgan id’lar uchun ishlatmang.
     *
     * @param  list<int>  $deviceIds
     * @return array{success:int, failed:int, errors:list<array{ip:string, message:string}>}
     */
    public function removeFromLinkedDevices(Employee $employee, array $deviceIds): array
    {
        $linked = $employee->devices()->withoutGlobalScopes()->pluck('devices.id')->all();

        return $this->removeFromDeviceModels(
            $employee,
            Device::withoutGlobalScope(AssignedDevicesScope::class)
                ->whereIn('id', array_values(array_intersect($deviceIds, $linked)))
                ->get(),
        );
    }

    /**
     * @param  Collection<int, Device>  $devices
     * @return array{success:int, failed:int, errors:list<array{ip:string, message:string}>}
     */
    private function removeFromDeviceModels(Employee $employee, Collection $devices): array
    {
        $success = 0;
        $failed = 0;
        $errors = [];

        foreach ($devices as $device) {
            try {
                if ($this->userService->removeUser($device, $employee->card)) {
                    $employee->devices()->detach($device->id);
                    $success++;
                } else {
                    $failed++;
                    $errors[] = ['ip' => (string) $device->ip_address, 'message' => 'Terminal xodimni o‘chirmadi'];
                }
            } catch (\Throwable $exception) {
                $failed++;
                $errors[] = ['ip' => (string) $device->ip_address, 'message' => $this->failureMessage($exception)];
                Log::error('Hikvision: xodim qurilmadan o‘chirish xatoligi', [
                    'device_id' => $device->id,
                    'employee_id' => $employee->id,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return ['success' => $success, 'failed' => $failed, 'errors' => $errors];
    }

    /**
     * Xodim DB dan o‘chirilgandan keyin qurilmadan o‘chirish.
     *
     * @param  list<int>  $deviceIds
     * @return array{success:int, failed:int}
     */
    public function removeCardFromDevices(string $employeeCard, array $deviceIds): array
    {
        $devices = Device::query()->whereIn('id', $deviceIds)->get();
        $success = 0;
        $failed = 0;

        foreach ($devices as $device) {
            try {
                if ($this->userService->deleteUser($device, $employeeCard)) {
                    $success++;
                } else {
                    $failed++;
                }
            } catch (\Throwable $exception) {
                $failed++;
                Log::error('Hikvision: xodim (card) qurilmadan o‘chirish xatoligi', [
                    'device_id' => $device->id,
                    'employee_card' => $employeeCard,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return ['success' => $success, 'failed' => $failed];
    }

    /**
     * Sync only employees already linked to this device (HTTP request ichida).
     *
     * @return array{success:int, failed:int, skipped:int}
     */
    public function syncAllEmployees(Device $device): array
    {
        $success = 0;
        $failed = 0;
        $skipped = 0;

        if (! $device->hasIsapiCredentials()) {
            return ['success' => 0, 'failed' => 0, 'skipped' => 0];
        }

        // Ko‘p xodim + ISAPI chaqiriqlari PHP limitidan oshishi mumkin.
        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }

        $device->employees()
            ->with('face')
            ->orderBy('employees.id')
            ->chunkById(50, function ($employees) use ($device, &$success, &$failed, &$skipped): void {
                foreach ($employees as $employee) {
                    if (! $this->hasUsableFace($employee)) {
                        $this->markSkippedNoFace($employee, $device);
                        $skipped++;

                        continue;
                    }

                    if ($this->pushToDevice($employee, $device)) {
                        $success++;
                    } else {
                        $failed++;
                    }
                }
            }, 'employees.id', 'id');

        Log::info('Hikvision: qurilmaga ulangan xodimlar sync qilindi', [
            'device_id' => $device->id,
            'success' => $success,
            'failed' => $failed,
            'skipped' => $skipped,
        ]);

        return compact('success', 'failed', 'skipped');
    }

    public function removeFace(Employee $employee, ?Device $device = null): void
    {
        $this->removeCardFacesFromDevices(
            $employee->card,
            $this->resolveDevices($employee, $device)->pluck('id')->all(),
        );
    }

    /**
     * @param  list<int>  $deviceIds
     */
    public function removeCardFacesFromDevices(string $employeeCard, array $deviceIds): void
    {
        $devices = Device::query()->whereIn('id', $deviceIds)->get();

        foreach ($devices as $device) {
            try {
                $this->userService->deleteFace($device, $employeeCard);
            } catch (\Throwable $exception) {
                Log::error('Hikvision: yuz o‘chirish sync xatoligi', [
                    'device_id' => $device->id,
                    'employee_card' => $employeeCard,
                    'message' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * @return array{success:int, failed:int}
     */
    public function clearDeviceUsers(Device $device): array
    {
        $success = 0;
        $failed = 0;

        foreach ($device->employees()->get() as $employee) {
            try {
                if ($this->userService->deleteUser($device, $employee->card)) {
                    $device->employees()->detach($employee->id);
                    $success++;
                } else {
                    $failed++;
                }
            } catch (\Throwable $exception) {
                $failed++;
                Log::error('Hikvision: qurilmani tozalash xatoligi', [
                    'device_id' => $device->id,
                    'employee_id' => $employee->id,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return ['success' => $success, 'failed' => $failed];
    }

    private function pushToDevice(Employee $employee, Device $device): bool
    {
        if (! $this->hasUsableFace($employee)) {
            $this->markSkippedNoFace($employee, $device);

            return false;
        }

        try {
            return $this->removals->lock($device, (string) $employee->card)
                ->block(self::PUSH_WAIT_SECONDS, fn (): bool => $this->pushLocked($employee, $device));
        } catch (LockTimeoutException) {
            $this->saveLink($employee, $device, null, 'Terminal band, birozdan keyin qayta urinib ko‘ring');

            return false;
        }
    }

    /**
     * Xodim yuborish davomida (boshqa so‘rovda) o‘chirilishi mumkin: u terminalda unutilib qolmasin.
     */
    private function pushLocked(Employee $employee, Device $device): bool
    {
        if (! $this->stillExists($employee)) {
            return false;
        }

        // Ro‘yxat o‘qilgandan keyin yuz olib tashlangan yoki almashgan bo‘lishi mumkin: eskisi yozilmaydi.
        $employee->load('face');

        if (! $this->hasUsableFace($employee)) {
            $this->markSkippedNoFace($employee, $device);

            return false;
        }

        // Shu JSHSHIR oldin o‘chirilib, terminaldan olinishi kutilayotgan bo‘lsa: endi u yana kerak.
        $this->removals->cancel($device, (string) $employee->card);

        $error = null;
        $details = null;

        try {
            if (! $this->userService->addOrUpdateUser($device, $employee)) {
                $error = 'ISAPI javob bermadi';
            }
        } catch (\Throwable $exception) {
            $error = $this->failureMessage($exception);
            $details = $exception->getMessage();
        }

        if ($error !== null) {
            Log::error('Hikvision: xodim sync xatoligi', [
                'device_id' => $device->id,
                'employee_id' => $employee->id,
                'message' => $details ?? $error,
            ]);
        }

        if (! $this->saveLink($employee, $device, $error === null ? now() : null, $error)) {
            $this->removals->recordFor($employee, [$device->id]);

            return false;
        }

        // Yuborish davomida yuz tizimdan olib tashlangan: terminalga yozilgani ham olinadi.
        if (! $employee->face()->exists()) {
            $this->removals->recordFor($employee, [$device->id], DeviceRemoval::KIND_FACE);
        }

        return $error === null;
    }

    private function stillExists(Employee $employee): bool
    {
        return Employee::query()->withoutGlobalScopes()->whereKey($employee->id)->exists();
    }

    /**
     * @return bool false — xodim shu orada tizimdan o‘chirilgan, bog‘lanish yozilmadi
     */
    private function saveLink(Employee $employee, Device $device, ?CarbonInterface $syncedAt, ?string $error): bool
    {
        if (! $this->stillExists($employee)) {
            return false;
        }

        try {
            $employee->devices()->syncWithoutDetaching([
                $device->id => ['synced_at' => $syncedAt, 'sync_error' => $error],
            ]);
        } catch (QueryException $exception) {
            // Tekshiruvdan keyin o‘chirilgan: tashqi kalit xatosi.
            if ($this->stillExists($employee)) {
                throw $exception;
            }

            return false;
        }

        return true;
    }

    /**
     * Panelda va API javobida ko‘rinadigan sabab; to‘liq matn faqat jurnalga yoziladi.
     *
     * ConnectionException matnida terminal manzili bor: u tashqi tizimga chiqmasin. IsapiClient javobni o‘zi exception
     * qilmaydi, shuning uchun RequestException faqat aloqa uzilganda chiqadi. Uning matnida terminalning birinchi
     * Digest javobi (401) turadi va parol xatodek ko‘rinadi.
     */
    private function failureMessage(\Throwable $exception): string
    {
        if ($exception instanceof ConnectionException) {
            return preg_match('/cURL error (\d+)/', $exception->getMessage(), $matches) === 1
                ? sprintf('Terminal javob bermadi (cURL %d)', $matches[1])
                : 'Terminal javob bermadi';
        }

        if (! $exception instanceof RequestException) {
            return $exception->getMessage();
        }

        $curlError = $exception->response->transferStats?->getHandlerErrorData();

        return is_int($curlError) && $curlError > 0
            ? sprintf('Terminal bilan aloqa uzildi (cURL %d)', $curlError)
            : 'Terminal bilan aloqa uzildi';
    }

    private function hasUsableFace(Employee $employee): bool
    {
        $employee->loadMissing('face');
        $face = $employee->face?->face;

        return is_string($face) && trim($face) !== '';
    }

    private function markSkippedNoFace(Employee $employee, Device $device): void
    {
        $this->saveLink($employee, $device, null, 'Yuz rasmi yo‘q — sinxronlanmadi');

        Log::info('Hikvision: yuzsiz xodim sinxronlanmadi', [
            'device_id' => $device->id,
            'employee_id' => $employee->id,
            'employee_no' => $employee->card,
        ]);
    }

    /**
     * Faqat aniq berilgan yoki allaqachon bog‘langan qurilmalar.
     * Yangi xodim avtomatik qurilmaga yuborilmaydi — Sync sahifasi kerak.
     *
     * @return Collection<int, Device>
     */
    public function resolveDevices(Employee $employee, ?Device $device = null): Collection
    {
        if ($device !== null) {
            return collect([$device]);
        }

        return $employee->devices()->get();
    }
}
