<?php

namespace App\Services\Hikvision;

use App\Models\Device;
use App\Models\DeviceRemoval;
use App\Models\Employee;
use App\Models\Scopes\AssignedDevicesScope;
use App\Models\User;
use App\Services\Telegram\TelegramNotifier;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Tizimdan o‘chirilgan xodimni (yoki uning yuzini) terminallardan o‘chirish. Ish avval bazaga yoziladi, keyin o‘chirgan so‘rovning o‘zida
 * bajariladi; ulgurmagani va javob bermagani `devices:process-removals` da (har daqiqa) takrorlanadi. Navbat (queue)
 * ishlatilmaydi: serverda worker bo‘lmasa, o‘chirilgan xodim terminalda qolib, eshikdan o‘taverardi.
 */
class DeviceRemovalService
{
    /** Panel so‘rovi: nginx odatda 60 soniya kutadi, oxirgi urinishga (2 ta so‘rov × 10 soniya) joy qoldirilgan. */
    private const REQUEST_SECONDS = 20;

    /** Cron har daqiqa ishga tushadi. */
    private const COMMAND_SECONDS = 40;

    /** Yangi yozuvni cron emas, uni yaratgan so‘rov bajaradi: ikkalasi bir vaqtda olmasin. */
    private const RETRY_MINUTES = 1;

    /** Terminal rad etsa, keyingi urinish shuncha daqiqadan keyin (1-, 2-, 3-rad etish; keyin oxirgisi). */
    private const REJECTED_RETRY_MINUTES = [1, 5, 15, 60];

    private const STUCK_RETRY_MINUTES = 1440;

    /** Login yoki parol noto‘g‘ri: har daqiqa urinish terminaldagi hisobni bloklab qo‘ymasin. */
    private const UNAUTHORIZED_RETRY_MINUTES = 15;

    /** Terminaldan olingan odam shuncha vaqt “Xodim tortish” ga tushmaydi: ro‘yxat undan oldin o‘qilgan bo‘lishi mumkin. */
    private const REMOVED_MEMORY_MINUTES = 60;

    /** Qurilma odamlari bilan o‘chirilayotgani shuncha eslanadi: bitta odamni yozish bundan ancha qisqa. */
    private const EMPTYING_MEMORY_MINUTES = 10;

    private const LOCK_SECONDS = 120;

    public function __construct(
        private readonly HikvisionUserService $userService,
        private readonly TelegramNotifier $notifier,
    ) {}

    /**
     * Xodim yozilgan har bir terminal uchun ish yozadi — o‘chirayotgan foydalanuvchiga ko‘rinmaydiganlari uchun ham.
     * Xodim bazadan o‘chirilishidan oldin, o‘sha tranzaksiyada chaqiriladi.
     *
     * @return list<int>
     */
    public function record(Employee $employee): array
    {
        return $this->recordFor($employee, $this->linkedDeviceIds($employee));
    }

    /**
     * Xodimning yuzi tizimdan olib tashlandi: u yozilgan terminallardan ham olinadi, xodimning o‘zi qoladi.
     *
     * @return list<int>
     */
    public function recordFace(Employee $employee): array
    {
        return $this->recordFor($employee, $this->linkedDeviceIds($employee), DeviceRemoval::KIND_FACE);
    }

    /**
     * @return list<int>
     */
    private function linkedDeviceIds(Employee $employee): array
    {
        return $employee->devices()
            ->withoutGlobalScope(AssignedDevicesScope::class)
            ->pluck('devices.id')
            ->all();
    }

    /**
     * @param  list<int>  $deviceIds
     * @return list<int>
     */
    public function recordFor(Employee $employee, array $deviceIds, string $kind = DeviceRemoval::KIND_USER): array
    {
        if ($deviceIds === []) {
            return [];
        }

        $card = (string) $employee->card;

        DeviceRemoval::query()->upsert(
            array_map(fn (int $deviceId): array => [
                'device_id' => $deviceId,
                'kind' => $kind,
                'employee_card' => $card,
                'employee_name' => (string) $employee->name,
                'department_id' => $employee->department_id,
                'attempts' => 0,
                'rejections' => 0,
                'last_error' => null,
                'next_attempt_at' => now()->addMinutes(self::RETRY_MINUTES)->toDateTimeString(),
            ], $deviceIds),
            ['device_id', 'employee_card', 'kind'],
            ['employee_name', 'department_id', 'attempts', 'rejections', 'last_error', 'next_attempt_at'],
        );

        return DeviceRemoval::query()
            ->where('kind', $kind)
            ->where('employee_card', $card)
            ->whereIn('device_id', $deviceIds)
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }

    /**
     * Yozilgan ishlarni hozir bajaradi (panel so‘rovi ichida).
     *
     * @param  list<int>  $ids
     * @param  CarbonInterface|null  $startedAt  so‘rov shu paytdan beri ishlayapti (ommaviy o‘chirishda yozuvlar ham vaqt oladi)
     * @return array{removed:int, pending:list<int>} pending — o‘chmagan yozuvlarning terminal id’lari
     */
    public function process(array $ids, ?CarbonInterface $startedAt = null): array
    {
        if ($ids === []) {
            return ['removed' => 0, 'pending' => []];
        }

        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }

        $removed = $this->run(DeviceRemoval::query()->whereKey($ids), self::REQUEST_SECONDS, $startedAt ?? now())['removed'];

        return [
            'removed' => $removed,
            'pending' => DeviceRemoval::query()->whereKey($ids)->orderBy('id')->pluck('device_id')->all(),
        ];
    }

    /**
     * Vaqti kelgan ishlar (har daqiqa).
     *
     * @return array{removed:int, failed:int}
     */
    public function processDue(): array
    {
        return $this->run(
            DeviceRemoval::query()->where('next_attempt_at', '<=', now()),
            self::COMMAND_SECONDS,
            now(),
        );
    }

    /** Xodim shu terminalga qayta yuborilyapti: eski ish uni yoki uning yangi yuzini o‘chirib yubormasin. */
    public function cancel(Device $device, string $card): void
    {
        $this->waiting($device, $card)->delete();
    }

    /**
     * @return Builder<DeviceRemoval>
     */
    private function waiting(Device $device, string $card): Builder
    {
        return DeviceRemoval::query()->where('device_id', $device->id)->where('employee_card', $card);
    }

    /**
     * Bu odamni terminaldan tizimga tortib bo‘lmaydi: o‘chirilgan, lekin hali terminaldan olinmagan yoki hozirgina
     * olingan. Tizimga qayta qo‘shilgan xodimga taalluqli emas.
     */
    public function blocksPull(Device $device, string $card): bool
    {
        $removal = $this->waiting($device, $card)->where('kind', DeviceRemoval::KIND_USER)->exists();

        return ($removal || Cache::has($this->removedKey($device->id, $card))) && ! $this->employeeExists($card);
    }

    /** Tizimdan olib tashlangan yuz terminaldan qaytib tortilmasin. */
    public function blocksFacePull(Device $device, string $card): bool
    {
        return $this->waiting($device, $card)->where('kind', DeviceRemoval::KIND_FACE)->exists();
    }

    /**
     * Qurilma o‘chirilishidan oldin, tashqi tizim shuni tanlasa (API, `remove_employees`): qurilmaga bog‘langan hamma odam
     * terminaldan olinadi. run() dan farqi: xodimlar tizimda qoladi, shuning uchun “JSHSHIR xodimga tegishli bo‘lsa
     * bajarilmaydi” qoidasi bu yerda ishlamaydi. Boshqa tizim yozgan, bizda bog‘lanishi yo‘q odamlarga tegilmaydi.
     *
     * Ko‘pi bilan 20 soniya; qolgani uchun chaqiruvchi qayta chaqiradi. Terminal javob bermasa yoki parolni qabul qilmasa
     * darhol to‘xtaydi: har bir odam uchun timeout kutilmaydi.
     *
     * @return array{removed:int, rejected:int, remaining:int, stopped:?\Throwable}
     */
    public function removeEveryone(Device $device): array
    {
        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }

        $startedAt = now();
        $result = ['removed' => 0, 'rejected' => 0, 'remaining' => 0, 'stopped' => null];
        Cache::put($this->emptyingKey($device), true, now()->addMinutes(self::EMPTYING_MEMORY_MINUTES));

        foreach ($this->cardsOn($device) as $card) {
            if ($startedAt->diffInSeconds(now()) >= self::REQUEST_SECONDS) {
                break;
            }

            $lock = $this->lock($device, $card);

            // Shu odam ayni paytda terminalga yozilyapti: keyingi chaqiruvda olinadi.
            if (! $lock->get()) {
                continue;
            }

            try {
                if (! $this->userService->removeUser($device, $card)) {
                    $result['rejected']++;

                    continue;
                }

                $this->forgetOn($device, $card);
                $result['removed']++;
            } catch (\Throwable $exception) {
                // Xato matnida terminal manzili va porti bor, shuning uchun faqat turi yoziladi.
                Log::warning('Hikvision: qurilma bo‘shatilmadi, terminal javob bermadi', [
                    'device_id' => $device->id,
                    'exception' => $exception::class,
                    'code' => $exception->getCode(),
                ]);
                $result['stopped'] = $exception;

                break;
            } finally {
                $lock->release();
            }
        }

        $result['remaining'] = $this->countOn($device);

        return $result;
    }

    /**
     * Qurilma odamlari bilan o‘chirilayotganda (removeEveryone) shu odam terminalga yozilayotgan edi: bog‘lanishi hali yo‘q
     * bo‘lgani uchun ro‘yxatga tushmagan, qurilma esa o‘chib bo‘lgan. Qaytarib olinmasa u eshikdan o‘taverardi va buni hech
     * kim bilmasdi. Qurilma odatdagidek (terminalga tegmasdan) o‘chirilgan bo‘lsa hech narsa qilinmaydi.
     *
     * Chaqiruvchi lock() ni ushlab turadi. `$device` bazada yo‘q, ulanish ma’lumotlari xotiradagi modelda.
     */
    public function takeBackIfEmptied(Device $device, Employee $employee): void
    {
        if (! Cache::has($this->emptyingKey($device))) {
            return;
        }

        $removed = false;

        try {
            $removed = $this->userService->removeUser($device, (string) $employee->card);
        } catch (\Throwable) {
            // Quyida jurnalga yoziladi: qurilma bazada yo‘q, qayta urinadigan navbat ham yo‘q.
        }

        Log::log($removed ? 'info' : 'error', 'Hikvision: o‘chirilgan qurilmaga yozilib qolgan odamni qaytarib olish', [
            'device_id' => $device->id,
            'employee_id' => $employee->id,
            'removed' => $removed,
        ]);
    }

    private function emptyingKey(Device $device): string
    {
        return 'hikvision.device.'.$device->id.'.emptying';
    }

    /** Tizimga bog‘langan nechta odam hali shu terminalda (o‘chirilishi kutilayotganlari ham). */
    public function countOn(Device $device): int
    {
        return count($this->cardsOn($device));
    }

    /**
     * Bo‘limidan qat’i nazar terminalga yozilgan xodimlar va o‘chirilib, hali terminaldan olinmaganlar.
     *
     * @return list<string>
     */
    private function cardsOn(Device $device): array
    {
        return $device->employees()->withoutGlobalScopes()->orderBy('employees.id')->pluck('employees.card')
            ->merge(DeviceRemoval::query()
                ->where('device_id', $device->id)
                ->where('kind', DeviceRemoval::KIND_USER)
                ->orderBy('id')
                ->pluck('employee_card'))
            ->map(fn (?string $card): string => (string) $card)
            ->filter(fn (string $card): bool => $card !== '')
            ->unique()
            ->values()
            ->all();
    }

    /** Odam terminaldan olindi: bog‘lanishi va kutilayotgan ishlari yopiladi. */
    private function forgetOn(Device $device, string $card): void
    {
        $device->employees()->detach(
            Employee::query()->withoutGlobalScopes()->where('card', $card)->pluck('id')->all(),
        );
        Cache::put($this->removedKey($device->id, $card), true, now()->addMinutes(self::REMOVED_MEMORY_MINUTES));
        $this->waiting($device, $card)->delete();
    }

    /**
     * Bitta odamni bitta terminalga yozish va undan o‘chirish bir vaqtda ketmasin: o‘chirish yangi yozilgan odamni yoki
     * uning yuzini olib tashlab qo‘yardi.
     */
    public function lock(Device $device, string $card): Lock
    {
        return Cache::lock('hikvision.user.'.$device->id.'.'.sha1($card), self::LOCK_SECONDS);
    }

    /**
     * Qurilma sahifasi uchun: kimlar hali terminaldan olinmagan. Bo‘limli foydalanuvchi faqat o‘z bo‘limi odamlarini ko‘radi.
     *
     * @return list<array{id:int, kind:string, name:string, last_error:?string, rejected:bool, readded:bool, created_at:?string}>
     */
    public function pendingFor(Device $device, User $user): array
    {
        $removals = DeviceRemoval::query()
            ->where('device_id', $device->id)
            ->when($user->isDepartmentScoped(), fn (Builder $query) => $query
                ->whereNotNull('department_id')
                ->where('department_id', $user->department_id))
            ->orderBy('id')
            ->get();

        $existing = Employee::query()->withoutGlobalScopes()
            ->whereIn('card', $removals->pluck('employee_card'))
            ->pluck('card')
            ->flip();

        return $removals
            ->map(fn (DeviceRemoval $removal): array => [
                'id' => $removal->id,
                'kind' => $removal->kind,
                'name' => $removal->employee_name,
                'last_error' => $removal->last_error,
                'rejected' => $removal->isRejected(),
                'readded' => ! $removal->isFace() && $existing->has($removal->employee_card),
                'created_at' => $removal->created_at?->format('Y-m-d H:i'),
            ])
            ->all();
    }

    /**
     * @param  Builder<DeviceRemoval>  $query
     * @return array{removed:int, failed:int}
     */
    private function run(Builder $query, int $seconds, CarbonInterface $startedAt): array
    {
        $result = ['removed' => 0, 'failed' => 0];

        $devices = $this->reachableDevices();
        $ids = $query->whereIn('device_id', $devices->keys())->orderBy('next_attempt_at')->orderBy('id')->pluck('device_id', 'id');

        foreach ($ids as $id => $deviceId) {
            // Javob bermagan terminallar ham vaqt oladi, shuning uchun har aylanishda tekshiriladi.
            if ($startedAt->diffInSeconds(now()) >= $seconds) {
                break;
            }

            $device = $devices->get($deviceId);
            $outcome = $device !== null ? $this->attempt($device, $id) : null;

            if ($outcome === 'removed') {
                $result['removed']++;
            } elseif ($outcome !== null) {
                $result['failed']++;
            }

            if ($outcome === 'unreachable') {
                $devices->forget($deviceId);
            }
        }

        return $result;
    }

    /**
     * @return 'removed'|'rejected'|'unreachable'|null null — hozir bajarilmaydi: bekor qilingan, xodim qayta qo‘shilgan
     *                                                 yoki shu paytda terminalga yozilyapti
     */
    private function attempt(Device $device, int $id): ?string
    {
        $card = DeviceRemoval::query()->whereKey($id)->value('employee_card');
        $lock = $card !== null ? $this->lock($device, $card) : null;

        if ($lock === null || ! $lock->get()) {
            return null;
        }

        try {
            // Qulf olinguncha xodim qayta yuborilgan bo‘lsa, yozuv bekor qilingan bo‘ladi.
            $removal = DeviceRemoval::query()->find($id);

            if ($removal === null || (! $removal->isFace() && $this->employeeExists($card))) {
                return null;
            }

            try {
                $done = $this->removeFromDevice($device, $removal);
            } catch (\Throwable $exception) {
                $this->markUnreachable($removal, $exception);

                return 'unreachable';
            }

            if (! $done) {
                $this->reject($device, $removal);

                return 'rejected';
            }

            if ($removal->isFace()) {
                $removal->delete();
            } else {
                Cache::put($this->removedKey($device->id, $card), true, now()->addMinutes(self::REMOVED_MEMORY_MINUTES));
                // Odam bilan yuzi ham ketdi: kutilayotgan yuz ishi ham yopiladi.
                $this->waiting($device, $card)->delete();
            }

            return 'removed';
        } finally {
            $lock->release();
        }
    }

    private function employeeExists(string $card): bool
    {
        return Employee::query()->withoutGlobalScopes()->where('card', $card)->exists();
    }

    private function removedKey(int $deviceId, string $card): string
    {
        return 'hikvision.removed.'.$deviceId.'.'.sha1($card);
    }

    /**
     * @return Collection<int, Device>
     */
    private function reachableDevices(): Collection
    {
        return Device::withoutGlobalScope(AssignedDevicesScope::class)
            ->where('is_online', true)
            ->get()
            ->filter(fn (Device $device): bool => $device->hasIsapiCredentials())
            ->keyBy('id');
    }

    /**
     * Yuz: o‘chirish manzili haqiqiy terminalda tasdiqlanmagan, shuning uchun “OK” javobidan keyin ham so‘raladi.
     */
    private function removeFromDevice(Device $device, DeviceRemoval $removal): bool
    {
        if ($removal->isFace()) {
            $deleted = $this->userService->deleteFace($device, $removal->employee_card);
            $exists = $this->userService->faceExists($device, $removal->employee_card);

            return $exists === false || ($deleted && $exists !== true);
        }

        return $this->userService->removeUser($device, $removal->employee_card);
    }

    /**
     * Terminal javob bermadi yoki parolni qabul qilmadi: uning qolgan ishlari ham suriladi, aks holda ular har daqiqa
     * birinchi bo‘lib kelib, ishlayotgan terminallarni kuttirib qo‘yardi.
     */
    private function markUnreachable(DeviceRemoval $removal, \Throwable $exception): void
    {
        $unauthorized = $exception->getCode() === 401;
        $minutes = $unauthorized ? self::UNAUTHORIZED_RETRY_MINUTES : self::RETRY_MINUTES;

        DeviceRemoval::query()
            ->where('device_id', $removal->device_id)
            ->where('next_attempt_at', '<', now()->addMinutes($minutes))
            ->update(['next_attempt_at' => now()->addMinutes($minutes)]);

        $this->postpone(
            $removal,
            $unauthorized ? 'Terminal login yoki paroli noto‘g‘ri' : 'Terminal javob bermadi',
            $minutes,
            $exception->getMessage(),
        );
    }

    private function reject(Device $device, DeviceRemoval $removal): void
    {
        $removal->rejections++;

        $minutes = $removal->isRejected()
            ? self::STUCK_RETRY_MINUTES
            : self::REJECTED_RETRY_MINUTES[$removal->rejections - 1] ?? 60;

        $this->postpone($removal, 'Terminal o‘chirishni rad etdi', $minutes);

        if ($removal->rejections === DeviceRemoval::REJECTION_LIMIT) {
            // Xabarni boshqa bo‘lim foydalanuvchilari ham oladi, shuning uchun ismsiz.
            $this->notifier->notifyDevice($device, implode("\n", [
                $removal->isFace()
                    ? "⚠️ {$device->name}: olib tashlangan yuz rasmi terminalda qolgan"
                    : "⚠️ {$device->name}: o‘chirilgan xodim terminalda qolgan",
                $removal->isFace()
                    ? 'Terminal yuzni o‘chirmayapti. Uni terminalning o‘zidan o‘chiring.'
                    : 'Terminal o‘chirishni rad etyapti, xodim eshikdan o‘tishi mumkin. Uni terminalning o‘zidan o‘chiring.',
                'Batafsil: Qurilmalar → '.$device->name,
            ]));
        }
    }

    /** $error sahifada ko‘rinadi, texnik tafsilot ($details) faqat jurnalga yoziladi. */
    private function postpone(DeviceRemoval $removal, string $error, int $minutes, ?string $details = null): void
    {
        $removal->attempts++;
        $removal->last_error = $error;
        $removal->next_attempt_at = now()->addMinutes($minutes);

        // Shu orada bekor qilingan (o‘chirilgan) yozuv qayta paydo bo‘lmaydi: save() faqat mavjudini yangilaydi.
        $removal->save();

        Log::warning('Hikvision: o‘chirilgan xodim yoki yuz terminaldan olinmadi', [
            'kind' => $removal->kind,
            'device_id' => $removal->device_id,
            'removal_id' => $removal->id,
            'attempts' => $removal->attempts,
            'rejections' => $removal->rejections,
            'message' => $details ?? $error,
        ]);
    }
}
