<?php

namespace App\Http\Controllers;

use App\Exports\EmployeesExport;
use App\Http\Requests\BulkDestroyEmployeesRequest;
use App\Http\Requests\BulkExtendEmployeesRequest;
use App\Http\Requests\PullEmployeesRequest;
use App\Http\Requests\RemoveEmployeeDevicesRequest;
use App\Http\Requests\StoreEmployeeRequest;
use App\Http\Requests\UpdateEmployeeRequest;
use App\Http\Resources\EmployeeResource;
use App\Models\Category;
use App\Models\Device;
use App\Models\Employee;
use App\Models\Note;
use App\Services\Employees\EmployeeProfileService;
use App\Services\Employees\FaceThumbnailService;
use App\Services\EmployeeService;
use App\Services\Hikvision\EmployeePullService;
use App\Services\Hikvision\EmployeeSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class EmployeeController extends Controller
{
    public function __construct(
        private readonly EmployeeService $employeeService,
        private readonly EmployeeSyncService $employeeSyncService,
        private readonly EmployeePullService $employeePullService,
        private readonly EmployeeProfileService $profileService,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate($this->filterRules());

        $employees = $this->employeeService->paginate(20, $filters);

        return Inertia::render('Admin/Employees/Index', [
            'employees' => $employees->through(
                fn (Employee $employee): array => EmployeeResource::make($employee)->toArray($request),
            ),
            'filters' => [
                'search' => $filters['search'] ?? null,
                'department_ids' => array_values(array_map('intval', $filters['department_ids'] ?? [])),
                'group_ids' => array_values(array_map('intval', $filters['group_ids'] ?? [])),
                'schedule_id' => isset($filters['schedule_id']) ? (int) $filters['schedule_id'] : null,
                'device_id' => isset($filters['device_id']) ? (int) $filters['device_id'] : null,
                'has_face' => $filters['has_face'] ?? null,
                'validity' => $filters['validity'] ?? null,
            ],
            'departments' => $this->employeeService->getDepartmentsForForm()->map->only(['id', 'name'])->values(),
            'groups' => $this->employeeService->getGroupsForForm()->map->only(['id', 'name', 'department_id', 'parent_id'])->values(),
            'schedules' => $this->employeeService->getSchedulesForForm()->map->only(['id', 'name'])->values(),
            'devices' => Device::query()->ordered()->get(['id', 'name']),
        ]);
    }

    public function pull(): Response
    {
        $devices = Device::query()
            ->with('category:id,name')
            ->ordered()
            ->get()
            ->map(fn (Device $device): array => [
                'id' => $device->id,
                'name' => $device->name,
                'ip_address' => $device->ip_address,
                'type_label' => $device->typeLabel(),
                'category' => $device->category?->only(['id', 'name']),
                'is_online' => $device->is_online,
                'has_credentials' => $device->hasIsapiCredentials(),
            ]);

        return Inertia::render('Admin/Employees/Pull', [
            'devices' => $devices,
            'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * Bitta qurilmadan bitta sahifa xodim. Xodim tortish sahifasi `next_position` tugaguncha ketma-ket chaqiradi.
     */
    public function pullOne(PullEmployeesRequest $request): JsonResponse
    {
        $device = Device::query()->findOrFail($request->integer('device_id'));

        return response()->json($this->employeePullService->pullPage($device, $request->integer('position')));
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Admin/Employees/Form', [
            'departmentLocked' => $request->user()->isDepartmentScoped(),
            'departments' => $this->employeeService->getDepartmentsForForm()->map->only(['id', 'name'])->values(),
            'schedules' => $this->employeeService->getSchedulesForForm()->map->only(['id', 'name', 'department_id'])->values(),
            'groups' => $this->employeeService->getGroupsForForm()->map->only(['id', 'name', 'department_id'])->values(),
        ]);
    }

    public function store(StoreEmployeeRequest $request): RedirectResponse
    {
        $this->employeeService->create($request->validated());

        return redirect()
            ->route('admin.employees.index')
            ->with('success', 'Xodim muvaffaqiyatli yaratildi. Qurilmaga yuborish uchun Sinxronizatsiya sahifasidan foydalaning.');
    }

    public function show(Request $request, Employee $employee): Response
    {
        $filters = $request->validate($this->showFilterRules());
        $now = now();
        $month = CarbonImmutable::createFromFormat('!Y-m', $filters['month'] ?? $now->format('Y-m'));

        // Kirish-chiqishlar oralig‘i: tanlangan sanalar, aks holda kalendardagi oy.
        $from = $filters['from'] ?? $month->startOfMonth()->toDateString();
        $to = $filters['to'] ?? $month->endOfMonth()->toDateString();
        $passFilters = [
            'from' => min($from, $to),
            'to' => max($from, $to),
            'type' => $filters['type'] ?? null,
            'device_id' => isset($filters['device_id']) ? (int) $filters['device_id'] : null,
        ];

        // Oy, kun va o‘tishlar `only` bilan qayta so‘raladi: o‘shanda yuz rasmi, qurilmalar va izohlar
        // qayta o‘qilmasligi uchun bular ham closure.
        return Inertia::render('Admin/Employees/Show', [
            'employee' => fn () => EmployeeResource::make($this->employeeService->loadForShow($employee))->toArray($request),
            'notes' => fn () => $employee->notes()
                ->orderByDesc('dt')
                ->orderByDesc('id')
                ->get()
                ->map(fn (Note $note): array => [
                    'id' => $note->id,
                    'type' => $note->type->value,
                    'type_label' => $note->type->label(),
                    'dt' => $note->dt->format('Y-m-d'),
                    'note' => $note->note,
                ])
                ->values(),
            'filters' => [...$passFilters, 'month' => $month->format('Y-m')],
            'month' => fn () => $this->profileService->month($employee, $month, $now),
            'passes' => fn () => $this->profileService->passes($employee, $passFilters),
            'passes_summary' => fn () => $this->profileService->passesSummary($employee, $passFilters),
            'pass_devices' => fn () => $this->profileService->passDevices($employee),
            'day' => fn () => isset($filters['day'])
                ? $this->profileService->day($employee, $filters['day'], $now)
                : null,
        ]);
    }

    public function removeDevices(RemoveEmployeeDevicesRequest $request, Employee $employee): RedirectResponse
    {
        $deviceIds = $request->validated('device_ids');
        $result = $this->employeeSyncService->removeFromDevices($employee, $deviceIds);

        $redirect = redirect()->back(fallback: route('admin.employees.show', $employee));

        if ($result['success'] === 0 && $result['failed'] === 0) {
            return $redirect->with('error', 'Tanlangan qurilma topilmadi.');
        }

        if ($result['failed'] > 0 && $result['success'] === 0) {
            return $redirect->with('error', 'Qurilmalardan o‘chirib bo‘lmadi. Qurilma ulanishi yoki login/parolni tekshiring.');
        }

        if ($result['failed'] > 0) {
            return $redirect->with('error', sprintf(
                'Qisman o‘chirildi: %d muvaffaqiyatli, %d xato.',
                $result['success'],
                $result['failed'],
            ));
        }

        return $redirect->with('success', 'Xodim tanlangan qurilmalardan o‘chirildi.');
    }

    public function edit(Request $request, Employee $employee): Response
    {
        $employee = $this->employeeService->loadForEdit($employee);

        return Inertia::render('Admin/Employees/Form', [
            'employee' => EmployeeResource::make($employee)->toArray($request),
            'departmentLocked' => $request->user()->isDepartmentScoped(),
            'departments' => $this->employeeService->getDepartmentsForForm()->map->only(['id', 'name'])->values(),
            'schedules' => $this->employeeService->getSchedulesForForm()->map->only(['id', 'name', 'department_id'])->values(),
            'groups' => $this->employeeService->getGroupsForForm()->map->only(['id', 'name', 'department_id'])->values(),
        ]);
    }

    public function update(UpdateEmployeeRequest $request, Employee $employee): RedirectResponse
    {
        $data = $request->validated();
        $data['remove_face'] = $request->boolean('remove_face');

        $result = $this->employeeService->updateAndReport($employee, $data);

        return redirect()
            ->route('admin.employees.index')
            ->with('success', implode(' ', array_filter([
                'Xodim muvaffaqiyatli yangilandi.',
                $result['removed'] > 0 ? 'Yuzi '.$result['removed'].' ta terminaldan olib tashlandi.' : null,
                $this->pendingRemovalsText($result['pending'], 'Yuzi %d tasidan hali olib tashlanmadi'),
                'O‘zgarishni qurilmaga yuborish uchun Sinxronizatsiya sahifasidan foydalaning.',
            ])));
    }

    public function destroy(Employee $employee): RedirectResponse
    {
        $result = $this->employeeService->delete($employee);

        return redirect()
            ->route('admin.employees.index')
            ->with('success', implode(' ', array_filter([
                'Xodim o‘chirildi.',
                $result['removed'] > 0 ? $result['removed'].' ta terminaldan olib tashlandi.' : null,
                $this->pendingRemovalsText($result['pending'], '%d tasidan hali olib tashlanmadi'),
            ])));
    }

    /**
     * Foydalanuvchiga ko‘rinmaydigan terminalning nomi aytilmaydi, faqat soni (AssignedDevicesScope).
     *
     * @param  list<int>  $deviceIds
     */
    private function pendingRemovalsText(array $deviceIds, string $text): ?string
    {
        if ($deviceIds === []) {
            return null;
        }

        $names = Device::query()->whereIn('id', $deviceIds)->orderBy('id')->pluck('name')->implode(', ');

        return sprintf($text, count($deviceIds)).', tizim o‘zi qayta urinadi'.($names !== '' ? ': '.$names : '').'.';
    }

    public function bulkExtend(BulkExtendEmployeesRequest $request): RedirectResponse
    {
        $until = $request->date('valid_to_dt');
        $updated = $this->employeeService->extendValidity($request->validated('employee_ids'), $until);

        return redirect()
            ->back(fallback: route('admin.employees.index'))
            ->with('success', sprintf(
                '%d ta xodimning muddati %s gacha uzaytirildi. Terminallar yangi muddatni Sinxronizatsiya orqali yuborilgandan keyin oladi.',
                $updated,
                $until->format('Y-m-d H:i'),
            ));
    }

    public function bulkDestroy(BulkDestroyEmployeesRequest $request): RedirectResponse
    {
        $result = $this->employeeService->deleteMany($request->validated('employee_ids'));

        return redirect()
            ->back(fallback: route('admin.employees.index'))
            ->with('success', implode(' ', array_filter([
                $result['deleted'].' ta xodim o‘chirildi.',
                $result['removed'] > 0 ? 'Terminallardan '.$result['removed'].' ta yozuv olib tashlandi.' : null,
                $this->pendingRemovalsText($result['pending'], '%d tasi hali olib tashlanmadi'),
            ])));
    }

    /**
     * Yuzning kichik nusxasi (panel va ro‘yxatlar uchun). Brauzer uni bir hafta saqlaydi;
     * rasm almashsa havoladagi ?v= o‘zgaradi.
     */
    public function face(Employee $employee, FaceThumbnailService $thumbnails): HttpResponse
    {
        $face = $employee->face()->value('face');
        $thumbnail = is_string($face) && $face !== '' ? $thumbnails->cached($face) : null;

        abort_if($thumbnail === null, 404);

        return response($thumbnail, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=604800',
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        $filters = $request->validate($this->filterRules());

        $query = $this->employeeService->getFilteredQuery($filters);

        return Excel::download(new EmployeesExport($query), 'xodimlar.xlsx');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    /**
     * @return array<string, array<int, string>>
     */
    private function showFilterRules(): array
    {
        return [
            'month' => ['nullable', 'date_format:Y-m'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'type' => ['nullable', 'in:entry,exit'],
            'device_id' => ['nullable', 'integer'],
            'day' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    private function filterRules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'department_ids' => ['nullable', 'array'],
            'department_ids.*' => ['integer', 'exists:departments,id'],
            'group_ids' => ['nullable', 'array'],
            'group_ids.*' => ['integer', 'exists:groups,id'],
            'schedule_id' => ['nullable', 'integer', 'exists:schedules,id'],
            'device_id' => ['nullable', 'integer', 'exists:devices,id'],
            'has_face' => ['nullable', 'in:0,1'],
            'validity' => ['nullable', Rule::in(Employee::VALIDITIES)],
        ];
    }
}
