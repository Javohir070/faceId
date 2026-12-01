<?php

namespace App\Services;

use App\Models\Device;
use App\Models\Employee;
use App\Models\Schedule;
use App\Models\User;
use App\Rules\Base64Image;
use App\Services\Hikvision\EmployeeSyncService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;

/**
 * Integratsiya API (docs/integration-api.md): tashqi tizim panel foydalanuvchisi nomidan xodim qo'shadi,
 * tahrirlaydi, o'chiradi.
 *
 * So'rov davomida foydalanuvchi tizimga kirgan (`api.user`), shuning uchun global scope’lar o'z holicha ishlaydi:
 * xodim — faqat foydalanuvchi bo'limidan, terminal — faqat foydalanuvchiga biriktirilganlari (AssignedDevicesScope).
 *
 * Bu “xodim terminalga faqat Sinxronizatsiya orqali boradi” qoidasidan ataylab qilingan istisno: foydalanuvchi
 * qarori bilan xodim terminallarga darhol yoziladi.
 */
class IntegrationEmployeeService
{
    public const LIMIT_DEFAULT = 200;

    public const LIMIT_MAX = 1000;

    public function __construct(
        private readonly EmployeeService $employees,
        private readonly EmployeeSyncService $sync,
    ) {}

    /**
     * Foydalanuvchi bo'limi xodimlari (BelongsToDepartmentScope o'z holicha), `id` bo'yicha, sahifalab.
     * `search` — FISH yoki JSHSHIR ichida; `status` — muddat holati, paneldagi filtr bilan bir xil
     * (Employee::scopeValidity, `Employee::VALIDITIES`).
     *
     * @return array{total: int, page: int, limit: int, has_more: bool, items: list<array<string, mixed>>}
     */
    public function list(
        ?string $search = null,
        int $limit = self::LIMIT_DEFAULT,
        int $page = 1,
        ?string $status = null,
        ?int $departmentId = null,
        ?int $groupId = null,
    ): array {
        $limit = max(1, min($limit, self::LIMIT_MAX));
        $page = max(1, $page);
        $search = trim((string) $search);

        $query = Employee::query()
            ->when($search !== '', fn (Builder $q) => $q->where(
                fn (Builder $w) => $w->where('name', 'like', '%'.$search.'%')
                    ->orWhere('card', 'like', '%'.$search.'%'),
            ))
            ->when($status !== null, fn (Builder $q) => $q->validity($status))
            ->when($departmentId !== null, fn (Builder $q) => $q->where('department_id', $departmentId))
            ->when($groupId !== null, fn (Builder $q) => $q->where('group_id', $groupId))
            ->orderBy('id');

        $total = (clone $query)->toBase()->getCountForPagination();

        return [
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'has_more' => $page * $limit < $total,
            'items' => $query->forPage($page, $limit)->get()
                ->map(fn (Employee $employee): array => $this->employeePayload($employee))
                ->values()
                ->all(),
        ];
    }

    /**
     * `list()` — ListIntegrationEmployeesRequest::validated() dan (sukut qiymatlari bilan).
     *
     * `group_id` so'rovdan kelmaydi (qoidalarda yo'q) — faqat `GET /api/groups/{id}` o'zi qo'yadi.
     *
     * @param  array{search?: ?string, status?: ?string, limit?: int|string|null, page?: int|string|null, department_id?: int|string|null, group_id?: int|null}  $filtr
     * @return array{total: int, page: int, limit: int, has_more: bool, items: list<array<string, mixed>>}
     */
    public function listFiltered(array $filtr): array
    {
        return $this->list(
            $filtr['search'] ?? null,
            (int) ($filtr['limit'] ?? self::LIMIT_DEFAULT),
            (int) ($filtr['page'] ?? 1),
            $filtr['status'] ?? null,
            isset($filtr['department_id']) ? (int) $filtr['department_id'] : null,
            isset($filtr['group_id']) ? (int) $filtr['group_id'] : null,
        );
    }

    /**
     * Sozlangan jadval — umumiy yoki foydalanuvchi bo'limiga tegishli bo'lsa. Aks holda `null` (API 503).
     */
    public function scheduleId(User $user): ?int
    {
        $id = config('integration_api.schedule_id');

        if ($id === null) {
            return null;
        }

        $topildi = Schedule::withoutGlobalScopes()
            ->whereKey((int) $id)
            ->where(fn ($q) => $q->whereNull('department_id')->orWhere('department_id', $user->department_id))
            ->value('id');

        return $topildi !== null ? (int) $topildi : null;
    }

    /**
     * @param  array<string, mixed>  $data  StoreIntegrationEmployeeRequest::validated()
     * @return array{employee: Employee, terminals: list<array{id: int, name: string, status: string, message: string}>}
     */
    public function create(User $user, array $data, int $scheduleId): array
    {
        $rasm = $this->rasmFayli((string) $data['face']);

        try {
            $employee = $this->employees->create([
                'last_name' => $data['last_name'],
                'first_name' => $data['first_name'],
                'middle_name' => $data['middle_name'] ?? null,
                'card' => (string) $data['jshshir'],
                'gender' => (int) $data['gender'],
                'position' => $data['position'] ?? null,
                'schedule_id' => $scheduleId,
                'department_id' => $user->department_id,
                'group_id' => $data['group_id'] ?? null,
                'valid_from_dt' => $this->sana($data['valid_from']),
                'valid_to_dt' => $this->sana($data['valid_to']),
                'face' => $rasm,
            ]);
        } finally {
            @unlink($rasm->getPathname());
        }

        return ['employee' => $employee, 'terminals' => $this->pushToTerminals($employee)];
    }

    /**
     * Faqat yuborilgan maydonlar o'zgaradi. Ismning berilmagan qismlari bazadagidek qoladi — to'liq ism
     * EmployeeService da qismlardan qayta yig'iladi. Keyin xodim terminallarga qayta yoziladi.
     *
     * @param  array<string, mixed>  $data  UpdateIntegrationEmployeeRequest::validated()
     * @return array{employee: Employee, terminals: list<array{id: int, name: string, status: string, message: string}>}
     */
    public function update(Employee $employee, array $data): array
    {
        $yangi = [
            'last_name' => array_key_exists('last_name', $data) ? $data['last_name'] : $employee->last_name,
            'first_name' => array_key_exists('first_name', $data) ? $data['first_name'] : $employee->first_name,
            'middle_name' => array_key_exists('middle_name', $data) ? $data['middle_name'] : $employee->middle_name,
        ];

        foreach (['gender', 'position', 'group_id'] as $maydon) {
            if (array_key_exists($maydon, $data)) {
                $yangi[$maydon] = $data[$maydon];
            }
        }

        if (array_key_exists('valid_from', $data)) {
            $yangi['valid_from_dt'] = $this->sana($data['valid_from']);
        }

        if (array_key_exists('valid_to', $data)) {
            $yangi['valid_to_dt'] = $this->sana($data['valid_to']);
        }

        $rasm = isset($data['face']) ? $this->rasmFayli((string) $data['face']) : null;

        try {
            $employee = $this->employees->update($employee, [...$yangi, ...($rasm ? ['face' => $rasm] : [])]);
        } finally {
            if ($rasm !== null) {
                @unlink($rasm->getPathname());
            }
        }

        return ['employee' => $employee, 'terminals' => $this->pushToTerminals($employee)];
    }

    /**
     * Amal qilish muddatini uzaytirish: `update()` ga faqat `valid_from` / `valid_to` beriladi, qolgan maydonlar
     * (ism, rasm, …) yuborilgan bo'lsa ham o'zgarmaydi. Keyin xodim terminallarga qayta yoziladi.
     *
     * @param  array<string, mixed>  $data  ExtendIntegrationEmployeeRequest::validated()
     * @return array{employee: Employee, terminals: list<array{id: int, name: string, status: string, message: string}>}
     */
    public function extend(Employee $employee, array $data): array
    {
        return $this->update($employee, array_intersect_key($data, array_flip(['valid_from', 'valid_to'])));
    }

    /**
     * Xodimni u yozilgan **hamma** terminallardan (faqat foydalanuvchiniki emas — panel qoidasi kabi) so'rovning
     * o'zida o'chiradi, keyin bazadan. Biror terminaldan o'chmasa xodim bazada qoladi (`deleted: false`) —
     * navbatga qo'yilmaydi: serverda queue worker ishlamasa, o'chirilgan xodim terminalda qolib, o'taverardi.
     *
     * @return array{deleted: bool, terminals: list<array{id: int, name: string, status: string, message: string}>}
     */
    public function delete(Employee $employee): array
    {
        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }

        $terminals = $employee->devices()
            ->withoutGlobalScopes()
            ->orderBy('devices.id')
            ->get()
            ->map(function (Device $device) use ($employee): array {
                $natija = $this->sync->removeFromLinkedDevices($employee, [$device->id]);
                $ochdi = $natija['success'] === 1;

                return [
                    'id' => $device->id,
                    'name' => (string) $device->name,
                    'status' => $ochdi ? 'success' : 'failed',
                    'message' => $ochdi ? 'O‘chirildi' : ($natija['errors'][0]['message'] ?? 'Terminal xodimni o‘chirmadi'),
                ];
            })
            ->values()
            ->all();

        $hammasi = collect($terminals)->every(fn (array $terminal): bool => $terminal['status'] === 'success');

        if ($hammasi) {
            // Terminal bog'lanishlari yuqorida uzildi — EmployeeService navbatga hech narsa qo'ymaydi.
            $this->employees->delete($employee);
        }

        return ['deleted' => $hammasi, 'terminals' => $terminals];
    }

    /**
     * Xodimni foydalanuvchiga biriktirilgan har bir terminalga yozadi (so'rovning o'zida).
     *
     * @return list<array{id: int, name: string, status: string, message: string}>
     */
    public function pushToTerminals(Employee $employee): array
    {
        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }

        $employee->loadMissing('face');

        return Device::query()
            ->orderBy('id')
            ->get()
            ->map(function (Device $device) use ($employee): array {
                $natija = $this->sync->transferOne($device, $employee);
                $xabar = (string) ($natija['message'] ?? '');

                return [
                    'id' => $device->id,
                    'name' => (string) $device->name,
                    'status' => (string) $natija['status'],
                    'message' => $xabar === 'device disconnected' ? 'Terminal oflayn' : $xabar,
                ];
            })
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
            ->map(fn (Device $device): array => $this->devicePayload($device))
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

        return $device ? $this->devicePayload($device) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function devicePayload(Device $device): array
    {
        return [
            'id' => $device->id,
            'name' => (string) $device->name,
            'type' => match ((int) $device->type) {
                Device::TYPE_EXIT => 'exit',
                Device::TYPE_BOTH => 'both',
                default => 'entry',
            },
            'type_label' => $device->typeLabel(),
            'category' => $device->category ? ['id' => $device->category->id, 'name' => $device->category->name] : null,
            'ip' => filled($device->ip_address) ? (string) $device->ip_address : null,
            'is_online' => (bool) $device->is_online,
            'last_ping_at' => $device->last_ping_at?->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function employeePayload(Employee $employee): array
    {
        return [
            'id' => $employee->id,
            'jshshir' => $employee->card,
            'fish' => $employee->name,
            'last_name' => $employee->last_name,
            'first_name' => $employee->first_name,
            'middle_name' => $employee->middle_name,
            'gender' => $employee->gender,
            'position' => $employee->position,
            'department_id' => $employee->department_id,
            'group_id' => $employee->group_id,
            'valid_from' => $employee->valid_from_dt?->format('Y-m-d H:i:s'),
            'valid_to' => $employee->valid_to_dt?->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Bitta xodim (GET /employees/{jshshir}): ro'yxat maydonlari, bo'lim/guruh/jadval nomlari, holat, yuz rasmi va
     * terminallari. Terminallar — faqat API foydalanuvchisi ko'radiganlari (AssignedDevicesScope); IP va login yo'q.
     *
     * @return array<string, mixed>
     */
    public function details(Employee $employee): array
    {
        $employee->loadMissing(['department', 'group', 'schedule', 'face']);
        $rasm = $employee->face?->face;

        return [
            ...$this->employeePayload($employee),
            'department' => $employee->department ? ['id' => $employee->department->id, 'name' => $employee->department->name] : null,
            'group' => $employee->group ? ['id' => $employee->group->id, 'name' => $employee->group->name] : null,
            'schedule' => $employee->schedule ? [
                'id' => $employee->schedule->id,
                'name' => $employee->schedule->name,
                'enter_time' => $employee->schedule->enter_time?->format('H:i'),
                'exit_time' => $employee->schedule->exit_time?->format('H:i'),
            ] : null,
            'status' => $employee->validityStatus(),
            'has_face' => $rasm !== null && $rasm !== '',
            'face' => $this->rasmDataUri($rasm),
            'terminals' => $employee->devices()
                ->orderBy('devices.id')
                ->get()
                ->map(fn (Device $device): array => [
                    'id' => $device->id,
                    'name' => (string) $device->name,
                    'synced' => $device->pivot->synced_at !== null,
                    'synced_at' => $device->pivot->synced_at !== null
                        ? Carbon::parse($device->pivot->synced_at)->format('Y-m-d H:i:s')
                        : null,
                    'sync_error' => $device->pivot->sync_error,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Bazada rasm odatda prefikssiz base64 (API orqali PNG ham keladi), shuning uchun MIME baytlardan aniqlanadi.
     * `data:` bilan saqlangani o'zgarmaydi.
     */
    private function rasmDataUri(?string $rasm): ?string
    {
        if ($rasm === null || $rasm === '') {
            return null;
        }

        if (str_starts_with($rasm, 'data:')) {
            return $rasm;
        }

        $baytlar = Base64Image::decode($rasm);
        $mime = $baytlar !== null && Base64Image::mime($baytlar) === 'image/png' ? 'image/png' : 'image/jpeg';

        return 'data:'.$mime.';base64,'.$rasm;
    }

    /**
     * Zonasiz sana tizim vaqti (`app.timezone`) deb olinadi; `Z` yoki `+03:00` bilan kelgani tizim vaqtiga
     * o'giriladi — aks holda kirish muddati soatlab siljirdi.
     */
    private function sana(mixed $qiymat): string
    {
        $zona = (string) config('app.timezone');

        return Carbon::parse((string) $qiymat, $zona)->setTimezone($zona)->format('Y-m-d H:i:s');
    }

    /** Base64 rasmni EmployeeService kutadigan fayl ko'rinishiga keltiradi (Base64Image tekshirgan). */
    private function rasmFayli(string $base64): UploadedFile
    {
        $baytlar = (string) Base64Image::decode($base64);
        $mime = Base64Image::mime($baytlar);
        $yol = (string) tempnam(sys_get_temp_dir(), 'face');
        file_put_contents($yol, $baytlar);

        return new UploadedFile($yol, $mime === 'image/png' ? 'face.png' : 'face.jpg', $mime, null, true);
    }
}
