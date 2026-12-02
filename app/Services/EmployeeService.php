<?php

namespace App\Services;

use App\Interfaces\DepartmentRepositoryInterface;
use App\Interfaces\EmployeeRepositoryInterface;
use App\Interfaces\ScheduleRepositoryInterface;
use App\Models\Employee;
use App\Models\Face;
use App\Models\Group;
use App\Services\Employees\EmployeeName;
use App\Services\Hikvision\DeviceRemovalService;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EmployeeService
{
    public function __construct(
        private readonly EmployeeRepositoryInterface $employeeRepository,
        private readonly DepartmentRepositoryInterface $departmentRepository,
        private readonly ScheduleRepositoryInterface $scheduleRepository,
        private readonly DeviceRemovalService $deviceRemovals,
    ) {}

    /**
     * @param  array{search?:?string, department_ids?:list<int>, group_ids?:list<int>, schedule_id?:?int, device_id?:?int, has_face?:?string, validity?:?string}  $filters
     */
    public function paginate(int $perPage = 20, array $filters = []): LengthAwarePaginator
    {
        return $this->employeeRepository->paginate($perPage, $filters);
    }

    public function getDepartmentsForForm(): Collection
    {
        return $this->departmentRepository->allOrdered();
    }

    public function getSchedulesForForm(): Collection
    {
        return $this->scheduleRepository->allOrdered();
    }

    public function getGroupsForForm(): Collection
    {
        return Group::query()
            ->orderBy('name')
            ->get(['id', 'name', 'department_id', 'parent_id']);
    }

    /**
     * @param  array{search?:?string, department_ids?:list<int>, group_ids?:list<int>, schedule_id?:?int, device_id?:?int, has_face?:?string, validity?:?string}  $filters
     * @return Builder<Employee>
     */
    public function getFilteredQuery(array $filters = []): Builder
    {
        return $this->employeeRepository->filteredQuery($filters);
    }

    public function create(array $data): Employee
    {
        return DB::transaction(function () use ($data): Employee {
            $faceFile = $data['face'] ?? null;
            unset($data['face'], $data['remove_face']);

            $employee = $this->employeeRepository->create($this->withFullName($data));

            if ($faceFile instanceof UploadedFile) {
                $this->syncFace($employee, $faceFile);
            }

            return $employee->load('face');
        });
    }

    public function update(Employee $employee, array $data): Employee
    {
        return $this->updateAndReport($employee, $data)['employee'];
    }

    /**
     * Yuz olib tashlansa, u shu so‘rovning o‘zida terminallardan ham olinadi; ulgurmagani har daqiqa takrorlanadi.
     *
     * @param  array<string, mixed>  $data
     * @return array{employee: Employee, removed:int, pending:list<int>} removed, pending — yuz olingan / olinmagan terminallar
     */
    public function updateAndReport(Employee $employee, array $data): array
    {
        $removalIds = [];

        $employee = DB::transaction(function () use ($employee, $data, &$removalIds): Employee {
            $faceFile = $data['face'] ?? null;
            $removeFace = (bool) ($data['remove_face'] ?? false);
            unset($data['face'], $data['remove_face']);

            $employee = $this->employeeRepository->update($employee, $this->withFullName($data));

            if ($removeFace) {
                $removalIds = $this->deviceRemovals->recordFace($employee);
                $employee->face()?->delete();
            } elseif ($faceFile instanceof UploadedFile) {
                $this->syncFace($employee, $faceFile);
            }

            return $employee->load('face');
        });

        return ['employee' => $employee, ...$this->deviceRemovals->process($removalIds)];
    }

    /**
     * Xodimni o‘chiradi va shu so‘rovning o‘zida u yozilgan terminallardan olib tashlaydi. Terminal javob bermasa,
     * xodim baribir o‘chadi: ish yozib qo‘yilgan, `devices:process-removals` har daqiqa takrorlaydi.
     *
     * @return array{removed:int, pending:list<int>} pending — hali olib tashlanmagan terminal id’lari
     */
    public function delete(Employee $employee): array
    {
        return $this->deviceRemovals->process($this->deleteAndRecordRemovals($employee));
    }

    /**
     * Tanlangan xodimlarni o‘chiradi; terminallarga 20 soniya ichida ulgurilmagani keyingi daqiqalarda olib tashlanadi.
     *
     * @param  list<int>  $employeeIds
     * @return array{deleted:int, removed:int, pending:list<int>}
     */
    public function deleteMany(array $employeeIds): array
    {
        $startedAt = now();
        $employees = $this->employeeRepository->findMany($employeeIds);
        $removalIds = [];

        foreach ($employees as $employee) {
            $removalIds = [...$removalIds, ...$this->deleteAndRecordRemovals($employee)];
        }

        return ['deleted' => $employees->count(), ...$this->deviceRemovals->process($removalIds, $startedAt)];
    }

    /**
     * Terminal ishi xodim bilan bitta tranzaksiyada yoziladi: server shu joyda to‘xtasa ham xodim terminalda unutilmaydi.
     *
     * @return list<int>
     */
    private function deleteAndRecordRemovals(Employee $employee): array
    {
        return DB::transaction(function () use ($employee): array {
            $removalIds = $this->deviceRemovals->record($employee);
            $this->employeeRepository->delete($employee);

            return $removalIds;
        });
    }

    /**
     * Faqat bazada: terminal yangi muddatni Sinxronizatsiya orqali yuborilgandan keyin oladi.
     *
     * @param  list<int>  $employeeIds
     */
    public function extendValidity(array $employeeIds, CarbonInterface $until): int
    {
        return $this->employeeRepository->extendValidity($employeeIds, $until);
    }

    public function loadForShow(Employee $employee): Employee
    {
        return $this->employeeRepository->loadRelations($employee, ['department', 'group', 'schedule', 'face', 'devices']);
    }

    public function loadForEdit(Employee $employee): Employee
    {
        return $this->employeeRepository->loadRelations($employee, ['department', 'group', 'schedule', 'face', 'devices']);
    }

    /**
     * Formadan kelgan Familiya, Ism, Otasining ismi tozalanadi va to‘liq ism (`name`) shulardan yig‘iladi.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withFullName(array $data): array
    {
        $lastName = EmployeeName::clean($data['last_name'] ?? null);
        $firstName = EmployeeName::clean($data['first_name'] ?? null);
        $middleName = EmployeeName::clean($data['middle_name'] ?? null);

        return [
            ...$data,
            'last_name' => $lastName,
            'first_name' => $firstName,
            'middle_name' => $middleName,
            'name' => EmployeeName::join($lastName, $firstName, $middleName),
        ];
    }

    private function syncFace(Employee $employee, UploadedFile $file): Face
    {
        $encoded = base64_encode((string) file_get_contents($file->getRealPath()));

        return Face::query()->updateOrCreate(
            ['employee_id' => $employee->id],
            ['face' => $encoded],
        );
    }
}
