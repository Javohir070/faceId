<?php

namespace App\Http\Controllers;

use App\Http\Requests\TransferOneSyncRequest;
use App\Http\Requests\TransferSyncRequest;
use App\Models\Category;
use App\Models\Department;
use App\Models\Device;
use App\Models\Employee;
use App\Services\Hikvision\EmployeeSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SyncController extends Controller
{
    public function __construct(
        private readonly EmployeeSyncService $employeeSyncService,
    ) {}

    public function index(): Response
    {
        $devices = Device::query()
            ->with('category:id,name')
            ->withCount([
                'employees as assigned_employees_count',
                'employees as synced_employees_count' => fn ($query) => $query->whereNotNull('device_employee.synced_at'),
            ])
            ->ordered()
            ->get()
            ->map(fn (Device $device): array => [
                'id' => $device->id,
                'name' => $device->name,
                'ip_address' => $device->ip_address,
                'port' => $device->port,
                'type' => $device->type,
                'type_label' => $device->typeLabel(),
                'category' => $device->category?->only(['id', 'name']),
                'is_online' => $device->is_online,
                'assigned_employees_count' => $device->assigned_employees_count,
                'synced_employees_count' => $device->synced_employees_count,
            ]);

        $deviceCounts = $this->deviceCountsByEmployee($devices->pluck('id')->all());
        $now = now();

        $employees = Employee::query()
            ->select(['id', 'name', 'card', 'department_id', 'valid_from_dt', 'valid_to_dt'])
            ->with('department:id,name')
            ->withExists('face')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Employee $employee): array => [
                'id' => $employee->id,
                'name' => $employee->name,
                'card' => $employee->card,
                'department' => $employee->department?->only(['id', 'name']),
                'assigned_devices_count' => $deviceCounts[$employee->id]['assigned'] ?? 0,
                'synced_devices_count' => $deviceCounts[$employee->id]['synced'] ?? 0,
                'has_face' => (bool) $employee->face_exists,
                // Muddati tugagan xodimni terminal baribir kiritmaydi: ro‘yxatda shu qatorda ko‘rinadi.
                'validity' => $employee->validityStatus($now),
                'valid_to_dt' => $employee->valid_to_dt?->format('Y-m-d H:i'),
            ]);

        return Inertia::render('Admin/Sync/Index', [
            'devices' => $devices,
            'employees' => $employees,
            // Sahifa har necha soniyada faqat devices va employees ni yangilaydi: bular qayta hisoblanmasin.
            'categories' => fn () => Category::query()->orderBy('name')->get(['id', 'name']),
            'departments' => fn () => Department::query()->visibleTo(auth()->user())->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * Har xodim nechta qurilmaga biriktirilgan va nechtasiga yuborilgan — bitta GROUP BY bilan.
     * Har qator uchun ikki withCount subquery o‘rniga: ro‘yxat har necha soniyada qayta so‘raladi.
     * Faqat foydalanuvchiga ko‘rinadigan qurilmalar sanaladi (AssignedDevicesScope), withCount kabi.
     *
     * @param  list<int>  $deviceIds
     * @return array<int, array{assigned: int, synced: int}>
     */
    private function deviceCountsByEmployee(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return [];
        }

        return DB::table('device_employee')
            ->whereIn('device_id', $deviceIds)
            ->selectRaw('employee_id, COUNT(*) AS assigned, COUNT(synced_at) AS synced')
            ->groupBy('employee_id')
            ->get()
            ->mapWithKeys(fn (object $row): array => [
                (int) $row->employee_id => ['assigned' => (int) $row->assigned, 'synced' => (int) $row->synced],
            ])
            ->all();
    }

    public function transfer(TransferSyncRequest $request): RedirectResponse
    {
        $result = $this->employeeSyncService->transfer(
            $request->validated('device_ids'),
            $request->validated('employee_ids'),
        );

        $parts = [
            sprintf('%d muvaffaqiyatli', $result['success']),
            sprintf('%d xato', $result['failed']),
        ];

        if (($result['skipped'] ?? 0) > 0) {
            $parts[] = sprintf('%d o‘tkazib yuborildi (ulanmagan yoki yuz yo‘q)', $result['skipped']);
        }

        $message = 'Sinxronizatsiya yakunlandi: '.implode(', ', $parts).'.';

        if ($result['success'] === 0 && $result['failed'] === 0 && ($result['skipped'] ?? 0) > 0) {
            return redirect()
                ->route('admin.sync.index')
                ->with('error', $message.' Qurilmani ulang yoki xodimga yuz rasmi qo‘shing.');
        }

        if ($result['failed'] > 0 && $result['success'] === 0) {
            return redirect()
                ->route('admin.sync.index')
                ->with('error', $message.' Qurilma ulanishi, login/parol yoki yuz rasmini tekshiring.');
        }

        if ($result['failed'] > 0 || ($result['skipped'] ?? 0) > 0) {
            return redirect()
                ->route('admin.sync.index')
                ->with('error', $message);
        }

        return redirect()
            ->route('admin.sync.index')
            ->with('success', $message);
    }

    public function transferOne(TransferOneSyncRequest $request): JsonResponse
    {
        $device = Device::query()->findOrFail($request->validated('device_id'));
        $employee = Employee::query()->with('face')->findOrFail($request->validated('employee_id'));

        $result = $this->employeeSyncService->transferOne($device, $employee);

        return response()->json($result);
    }
}
