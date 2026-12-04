<?php

namespace App\Services;

use App\Interfaces\CategoryRepositoryInterface;
use App\Interfaces\DeviceRepositoryInterface;
use App\Models\Device;
use App\Models\Employee;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DeviceService
{
    public function __construct(
        private readonly DeviceRepositoryInterface $deviceRepository,
        private readonly CategoryRepositoryInterface $categoryRepository,
    ) {}

    /**
     * @param  array{search?:?string, category_id?:?int, type?:?int, is_online?:?string}  $filters
     */
    public function paginate(int $perPage = 20, array $filters = []): LengthAwarePaginator
    {
        return $this->deviceRepository->paginate($perPage, $filters);
    }

    public function getCategoriesForForm(): Collection
    {
        return $this->categoryRepository->allOrdered();
    }

    public function create(array $data): Device
    {
        return DB::transaction(fn (): Device => $this->deviceRepository->create($data));
    }

    public function update(Device $device, array $data): Device
    {
        if (empty($data['password'])) {
            unset($data['password']);
        }

        return DB::transaction(fn (): Device => $this->deviceRepository->update($device, $data));
    }

    public function delete(Device $device): void
    {
        DB::transaction(function () use ($device): void {
            $this->deviceRepository->delete($device);
        });
    }

    public function loadForShow(Device $device): Device
    {
        return $this->deviceRepository->loadRelations($device, ['category', 'owner']);
    }

    /**
     * Qurilmaga biriktirilgan xodimlar (foydalanuvchiga ko‘rinadiganlari). Qurilma sahifasida alohida prop:
     * sahifa har 10 soniyada faqat holatni yangilaydi, minglab qatorlik ro‘yxat har safar qayta yig‘ilmaydi.
     *
     * @return Collection<int, Employee>
     */
    public function employeesForShow(Device $device): Collection
    {
        return $device->employees()
            ->with('department:id,name')
            ->get(['employees.id', 'employees.name', 'employees.card', 'employees.department_id']);
    }

    public function loadForEdit(Device $device): Device
    {
        return $this->deviceRepository->loadRelations($device, ['category']);
    }

    public function typeLabel(Device $device): string
    {
        return $device->typeLabel();
    }
}
