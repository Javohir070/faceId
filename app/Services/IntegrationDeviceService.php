<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Device;
use App\Models\Employee;
use App\Models\User;
use App\Services\Hikvision\DeviceRemovalService;
use App\Services\Hikvision\EmployeeSyncService;
use App\Services\Hikvision\HikvisionDeviceService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tashqi tizim uchun qurilmalar (docs/tashqi-tizim-integratsiyasi.md): ro'yxat, qo'shish, tahrirlash, aloqani
 * tekshirish, o'chirish va bo'lim xodimlarini terminalga yuborish.
 *
 * So'rov davomida foydalanuvchi tizimga kirgan (`api.user`), shuning uchun AssignedDevicesScope o'z holicha: u faqat
 * o'zi qo'shgan va unga biriktirilgan terminallarni ko'radi. Terminallar boshqa tizimlar bilan umumiy: event manzili
 * (HTTP Listening) hech qachon yozilmaydi, port, login va parol javobga chiqmaydi.
 */
class IntegrationDeviceService
{
    /** API dagi `type` ↔ `devices.type`. */
    public const TURLAR = [
        'entry' => Device::TYPE_ENTRY,
        'exit' => Device::TYPE_EXIT,
        'both' => Device::TYPE_BOTH,
    ];

    /** API maydoni → `devices` ustuni. */
    private const USTUNLAR = [
        'name' => 'name',
        'category_id' => 'category_id',
        'ip' => 'ip_address',
        'port' => 'port',
        'use_https' => 'use_https',
        'login' => 'user',
        'password' => 'password',
        'type' => 'type',
    ];

    /** Shulardan biri o'zgarsa, oldingi onlayn holati eskiradi. */
    private const ULANISH_USTUNLARI = ['ip_address', 'port', 'use_https', 'user', 'password'];

    /** Bitta sinxronlash so'rovi: nginx odatda 60 soniya kutadi, oxirgi xodimga joy qoldirilgan. */
    private const SYNC_SECONDS = 20;

    public function __construct(
        private readonly DeviceService $devices,
        private readonly HikvisionDeviceService $terminals,
        private readonly DeviceRemovalService $removals,
        private readonly EmployeeSyncService $sync,
    ) {}

    /**
     * @return list<array{id: int, name: string}>
     */
    public function categories(): array
    {
        return $this->devices->getCategoriesForForm()
            ->map(fn (Category $category): array => ['id' => $category->id, 'name' => (string) $category->name])
            ->values()
            ->all();
    }

    /**
     * API foydalanuvchisining terminallari (GET /api/devices): u qo'shgan yoki unga biriktirilganlar
     * (AssignedDevicesScope) — xodim aynan shularga yoziladi. IP manzil beriladi (tashqi tizim terminalni o'zida
     * ro'yxatga olishi uchun); port, login va parol berilmaydi: terminallar boshqa tizimlar bilan umumiy.
     *
     * @return list<array<string, mixed>>
     */
    public function devices(): array
    {
        return Device::query()
            ->with('category:id,name')
            ->orderBy('id')
            ->get()
            ->map(fn (Device $device): array => $this->payload($device))
            ->values()
            ->all();
    }

    /**
     * Bitta terminal (GET /api/devices/{id}) — ro'yxatdagi maydonlar. Foydalanuvchiniki bo'lmasa (AssignedDevicesScope)
     * yoki yo'q bo'lsa `null` — API 404.
     *
     * @return array<string, mixed>|null
     */
    public function device(int $id): ?array
    {
        $device = Device::query()->with('category:id,name')->find($id);

        return $device ? $this->payload($device) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(Device $device): array
    {
        return [
            'id' => $device->id,
            'name' => (string) $device->name,
            'type' => array_search((int) $device->type, self::TURLAR, true) ?: 'entry',
            'type_label' => $device->typeLabel(),
            'category' => $device->category ? ['id' => $device->category->id, 'name' => $device->category->name] : null,
            'ip' => filled($device->ip_address) ? (string) $device->ip_address : null,
            'is_online' => (bool) $device->is_online,
            'last_ping_at' => $device->last_ping_at?->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Qurilma API foydalanuvchisiniki bo'ladi va darhol tekshiriladi. Terminal javob bermasa ham saqlanadi: u hali
     * yoqilmagan yoki tarmoqqa ulanmagan bo'lishi mumkin.
     *
     * @param  array<string, mixed>  $data  StoreIntegrationDeviceRequest::validated()
     * @return array{device: Device, connection: array{status: string, code: ?string, message: string}}
     */
    public function create(User $user, array $data): array
    {
        $ustunlar = [
            'port' => 80,
            'use_https' => false,
            ...$this->ustunlar($data),
            'user_id' => $user->id,
            // true bo'lsa panel saqlashda connect() ni chaqirib, terminalning event manzilini almashtirardi.
            'autoconnect' => false,
        ];

        $device = $this->manzilQulfi(function () use ($ustunlar): Device {
            $this->takrorBolmasin((string) $ustunlar['ip_address'], (int) $ustunlar['port']);

            return $this->devices->create($ustunlar);
        });

        return ['device' => $device, 'connection' => $this->terminals->checkConnection($device)];
    }

    /**
     * Faqat yuborilgan maydonlar o'zgaradi. Ulanish maydoni o'zgarsa, qurilma oflayn deb belgilanib qayta tekshiriladi;
     * aks holda terminalga murojaat yo'q (`connection: null`).
     *
     * @param  array<string, mixed>  $data  UpdateIntegrationDeviceRequest::validated()
     * @return array{device: Device, connection: array{status: string, code: ?string, message: string}|null}
     */
    public function update(Device $device, array $data): array
    {
        $ustunlar = $this->ustunlar($data);
        $ulanishOzgardi = $device->fill($ustunlar)->isDirty(self::ULANISH_USTUNLARI);

        if ($ulanishOzgardi) {
            $ustunlar['is_online'] = false;
        }

        $device = $this->manzilQulfi(function () use ($device, $ustunlar): Device {
            if ($device->isDirty(['ip_address', 'port'])) {
                $this->takrorBolmasin((string) $device->ip_address, (int) $device->port, $device->id);
            }

            return $this->devices->update($device, $ustunlar);
        });

        return [
            'device' => $device,
            'connection' => $ulanishOzgardi ? $this->terminals->checkConnection($device) : null,
        ];
    }

    /**
     * Terminal javob beradimi — faqat o'qiydi (HikvisionDeviceService::checkConnection).
     *
     * @return array{status: string, code: ?string, message: string}
     */
    public function connect(Device $device): array
    {
        return $this->terminals->checkConnection($device);
    }

    /**
     * Sukut bo'yicha terminalga murojaat yo'q: qurilma faqat tizimdan o'chadi (paneldagidek), odamlar terminalda qoladi va
     * eshikdan o'taveradi — `remaining` ularning soni. Terminaldan boshqa tizim ham foydalanishi mumkin, shuning uchun
     * odamlarni olib tashlashni tashqi tizim har safar o'zi tanlaydi.
     *
     * `$removeEmployees` — avval tizimga bog'langan odamlar terminaldan olinadi, keyin qurilma o'chadi. Biror odam qolsa
     * qurilma ham qoladi: aks holda qolganini o'chiradigan hech kim bo'lmasdi. Ko'p odamda ish 20 soniyalik bo'laklarda.
     *
     * @return array{deleted: bool, removed: int, remaining: int, error: array{code: string, message: string}|null}
     */
    public function delete(Device $device, bool $removeEmployees = false): array
    {
        if (! $removeEmployees) {
            $qolgan = $this->removals->countOn($device);
            $this->devices->delete($device);

            return ['deleted' => true, 'removed' => 0, 'remaining' => $qolgan, 'error' => null];
        }

        $natija = $this->removals->removeEveryone($device);
        $javob = ['deleted' => false, 'removed' => $natija['removed'], 'remaining' => $natija['remaining'], 'error' => null];

        if ($natija['remaining'] === 0) {
            $javob['remaining'] = $this->ochirBoshBolsa($device);

            return [...$javob, 'deleted' => $javob['remaining'] === 0];
        }

        if ($natija['stopped'] !== null) {
            return [...$javob, 'error' => $this->terminals->failure($natija['stopped'])];
        }

        if ($natija['rejected'] > 0) {
            return [...$javob, 'error' => [
                'code' => 'TERMINAL_ERROR',
                'message' => 'Terminal ba’zi odamlarni o‘chirishni rad etdi, qurilma o‘chirilmadi. Keyinroq qayta urinib ko‘ring.',
            ]];
        }

        return $javob;
    }

    /**
     * Oxirgi sanash va o'chirish orasida boshqa so'rov yana odam yozib ulgurmasin: qator qulfi ostida bog'lanish
     * qo'shilmaydi (tashqi kalit qurilma qatorini kutadi).
     *
     * @return int terminalda qolganlar; 0 — qurilma o'chirildi
     */
    private function ochirBoshBolsa(Device $device): int
    {
        return DB::transaction(function () use ($device): int {
            Device::query()->whereKey($device->id)->lockForUpdate()->first();
            $qolgan = $this->removals->countOn($device);

            if ($qolgan === 0) {
                $this->devices->delete($device);
            }

            return $qolgan;
        });
    }

    /**
     * Foydalanuvchi bo'limi xodimlarini (BelongsToDepartmentScope) `id` tartibida shu terminalga yozadi. Muddati tugagan va
     * ERP o'chirgan xodimlar yuborilmaydi: birinchisi baribir kira olmaydi, ikkinchisini ERP yana olib tashlardi.
     *
     * Ko'pi bilan 20 soniya, keyin mijoz `next_after` bilan davom ettiradi. Terminal o'rtada o'chib qolsa darhol to'xtaydi,
     * yozilmagan xodim hisobga kirmaydi — davom ettirilganda birinchi bo'lib yuboriladi.
     *
     * @return array{done: bool, next_after: ?int, success: int, failed: int, skipped: int, remaining: int, problems: list<array{employee_id: int, status: string, message: string}>, error: array{code: string, message: string}|null}
     */
    public function sync(Device $device, int $after = 0): array
    {
        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }

        $boshlandi = now();
        $idlar = Employee::query()
            ->where('id', '>', $after)
            ->whereNull('erp_deactivated_at')
            ->where(fn ($query) => $query->whereNull('valid_to_dt')->orWhere('valid_to_dt', '>=', now()))
            ->orderBy('id')
            ->pluck('id');

        $soni = ['success' => 0, 'failed' => 0, 'skipped' => 0];
        $muammolar = [];
        $oxirgi = $after;
        $korildi = 0;
        $xato = $device->is_online || $idlar->isEmpty() ? null : [
            'code' => 'TERMINAL_OFFLINE',
            'message' => 'Terminal oflayn. Avval POST /api/devices/{id}/connect bilan aloqani tekshiring.',
        ];

        foreach ($xato === null ? $idlar : [] as $id) {
            if ($korildi > 0 && $boshlandi->diffInSeconds(now()) >= self::SYNC_SECONDS) {
                break;
            }

            $employee = Employee::query()->with('face')->find($id);

            // Ro'yxat o'qilgandan keyin o'chirilgan.
            if ($employee !== null) {
                // transferOne() rasmsiz xodimni ham bog'lab qo'yadi; u terminalga yozilmagan, o'chirishda sanalmasin.
                $natija = blank($employee->face?->face)
                    ? ['status' => 'skipped', 'message' => 'Yuz rasmi yo‘q']
                    : $this->sync->transferOne($device, $employee);

                if ($natija['status'] === 'failed' && ! Device::query()->whereKey($device->id)->exists()) {
                    $xato = ['code' => 'NOT_FOUND', 'message' => 'Qurilma shu orada o‘chirildi, qolgan xodimlar yuborilmadi.'];

                    break;
                }

                if ($natija['status'] === 'failed') {
                    // Sabab xodimda (rasmi) yoki terminalda: o'chib qolgan bo'lsa, qolganlarini kutish befoyda.
                    $aloqa = $this->terminals->checkConnection($device);

                    if ($aloqa['status'] !== 'success') {
                        $xato = ['code' => (string) $aloqa['code'], 'message' => $aloqa['message']];

                        break;
                    }
                }

                $soni[$natija['status']]++;

                if ($natija['status'] !== 'success') {
                    $muammolar[] = ['employee_id' => $employee->id, 'status' => $natija['status'], 'message' => (string) $natija['message']];
                }
            }

            $korildi++;
            $oxirgi = (int) $id;
        }

        $qoldi = $idlar->count() - $korildi;

        return [
            'done' => $qoldi === 0,
            'next_after' => $qoldi > 0 && $oxirgi > 0 ? $oxirgi : null,
            ...$soni,
            'remaining' => $qoldi,
            'problems' => $muammolar,
            'error' => $xato,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function ustunlar(array $data): array
    {
        $ustunlar = [];

        foreach (self::USTUNLAR as $maydon => $ustun) {
            if (array_key_exists($maydon, $data)) {
                $ustunlar[$ustun] = $maydon === 'type' ? self::TURLAR[$data[$maydon]] : $data[$maydon];
            }
        }

        return $ustunlar;
    }

    /**
     * Bitta terminal ikki marta qo'shilsa, har bir o'tish ikki marta hisobga olinardi. IP yolg'iz yetmaydi: NAT ortida
     * bir IP'da bir nechta terminal turishi mumkin. Foydalanuvchiga ko'rinmaydigan qurilmalar ham tekshiriladi.
     */
    private function takrorBolmasin(string $ip, int $port, ?int $ozi = null): void
    {
        $bor = Device::query()
            ->withoutGlobalScopes()
            ->where('ip_address', $ip)
            ->where('port', $port)
            ->when($ozi !== null, fn ($query) => $query->whereKeyNot($ozi))
            ->exists();

        if ($bor) {
            throw ValidationException::withMessages([
                'ip' => 'Bu IP va portdagi qurilma tizimda allaqachon bor.',
            ]);
        }
    }

    /**
     * Mijoz javobni kutmay qayta yuborgan ikki so'rov bir vaqtda tekshiruvdan o'tib ketmasin.
     *
     * @param  \Closure(): Device  $ish
     */
    private function manzilQulfi(\Closure $ish): Device
    {
        return Cache::lock('api.devices.address', 10)->block(5, $ish);
    }
}
