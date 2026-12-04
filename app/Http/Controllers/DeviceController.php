<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDeviceRequest;
use App\Http\Requests\UpdateDeviceRequest;
use App\Http\Resources\DeviceResource;
use App\Models\Device;
use App\Services\DeviceService;
use App\Services\Hikvision\DeviceRemovalService;
use App\Services\Hikvision\HikvisionDeviceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class DeviceController extends Controller
{
    public function __construct(
        private readonly DeviceService $deviceService,
        private readonly HikvisionDeviceService $hikvisionDeviceService,
        private readonly DeviceRemovalService $deviceRemovals,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'type' => ['nullable', 'integer', Rule::in(Device::TYPES)],
            'is_online' => ['nullable', 'in:0,1'],
        ]);

        $devices = $this->deviceService->paginate(20, $filters);

        return Inertia::render('Admin/Devices/Index', [
            'devices' => $devices->through(
                fn (Device $device): array => DeviceResource::make($device)->toArray($request),
            ),
            'filters' => [
                'search' => $filters['search'] ?? null,
                'category_id' => isset($filters['category_id']) ? (int) $filters['category_id'] : null,
                'type' => isset($filters['type']) ? (int) $filters['type'] : null,
                'is_online' => $filters['is_online'] ?? null,
            ],
            'categories' => $this->deviceService->getCategoriesForForm()->map->only(['id', 'name'])->values(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Admin/Devices/Form', [
            'categories' => $this->deviceService->getCategoriesForForm()->map->only(['id', 'name'])->values(),
        ]);
    }

    public function store(StoreDeviceRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $data['user_id'] = $request->user()->id;
        $data['autoconnect'] = $request->boolean('autoconnect');
        $data['use_https'] = $request->boolean('use_https');
        $data['order'] = (int) ($data['order'] ?? 0);

        $device = $this->deviceService->create($data);

        if ($device->autoconnect) {
            return $this->redirectAfterAutoconnect($device, 'Qurilma muvaffaqiyatli yaratildi.');
        }

        return redirect()
            ->route('admin.devices.index')
            ->with('success', 'Qurilma muvaffaqiyatli yaratildi.');
    }

    public function show(Request $request, Device $device): Response
    {
        // Sahifa har 10 soniyada faqat device va pendingRemovals ni so‘raydi: xodimlar ro‘yxati o‘shanda hisoblanmaydi.
        return Inertia::render('Admin/Devices/Show', [
            'device' => fn () => DeviceResource::make($this->deviceService->loadForShow($device))->toArray($request),
            'employees' => fn () => DeviceResource::employeeRows($this->deviceService->employeesForShow($device)),
            'pendingRemovals' => fn () => $this->deviceRemovals->pendingFor($device, $request->user()),
        ]);
    }

    public function edit(Request $request, Device $device): Response
    {
        $device = $this->deviceService->loadForEdit($device);

        return Inertia::render('Admin/Devices/Form', [
            'device' => DeviceResource::make($device)->toArray($request),
            'categories' => $this->deviceService->getCategoriesForForm()->map->only(['id', 'name'])->values(),
        ]);
    }

    public function update(UpdateDeviceRequest $request, Device $device): RedirectResponse
    {
        $data = $request->validated();
        $data['autoconnect'] = $request->boolean('autoconnect');
        $data['use_https'] = $request->boolean('use_https');
        $data['order'] = (int) ($data['order'] ?? 0);

        $device = $this->deviceService->update($device, $data);

        if ($device->autoconnect) {
            return $this->redirectAfterAutoconnect($device, 'Qurilma muvaffaqiyatli yangilandi.');
        }

        return redirect()
            ->route('admin.devices.index')
            ->with('success', 'Qurilma muvaffaqiyatli yangilandi.');
    }

    private function redirectAfterAutoconnect(Device $device, string $baseMessage): RedirectResponse
    {
        try {
            $this->hikvisionDeviceService->connect($device);

            return redirect()
                ->route('admin.devices.index')
                ->with('success', $baseMessage.' Qurilma ulandi (Ulangan).');
        } catch (\Throwable $exception) {
            return redirect()
                ->route('admin.devices.index')
                ->with('error', $baseMessage.' Lekin ulanmadi: '.$exception->getMessage());
        }
    }

    public function destroy(Device $device): RedirectResponse
    {
        $this->deviceService->delete($device);

        return redirect()
            ->route('admin.devices.index')
            ->with('success', 'Qurilma muvaffaqiyatli o\'chirildi.');
    }
}
