<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\Group;
use App\Services\IntegrationEmployeeService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Integratsiya API: xodimlar ro'yxati filtrlari — `GET /api/integration/employees`, `GET /api/departments/{id}` va
 * `GET /api/groups/{id}` uchun umumiy (docs/integration-api.md).
 */
class ListIntegrationEmployeesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // FISH yoki JSHSHIR ichidan.
            'search' => ['nullable', 'string', 'max:100'],
            // Amal qilish muddati holati: expired — tugagan, expiring — tugashiga yaqin, active, upcoming.
            'status' => ['nullable', 'string', Rule::in(Employee::VALIDITIES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.IntegrationEmployeeService::LIMIT_MAX],
            'page' => ['nullable', 'integer', 'min:1'],
            // Faqat shu bo'lim xodimlari. Bo'limli foydalanuvchi uchun boshqa bo'lim — 403 (isOtherDepartment).
            'department_id' => ['nullable', 'integer'],
            // Faqat shu guruhda turgan xodimlar (ichki guruhlarnikisiz). Boshqa bo'lim guruhi — 403.
            'group_id' => ['nullable', 'integer'],
        ];
    }

    /**
     * Bo'limli foydalanuvchi boshqa bo'limni so'rayaptimi. Super-admin uchun doim `false` — u butun tashkilotni ko'radi.
     */
    public function isOtherDepartment(int $departmentId): bool
    {
        $user = $this->user();

        return $user->isDepartmentScoped() && $departmentId !== (int) $user->department_id;
    }

    /**
     * Bo'limli foydalanuvchi `group_id` da boshqa bo'lim guruhini so'rayaptimi. Bunday guruh yo'q bo'lsa `false` —
     * ro'yxat bo'sh chiqadi.
     */
    public function isOtherDepartmentGroup(): bool
    {
        $groupId = $this->validated('group_id');

        if ($groupId === null) {
            return false;
        }

        $departmentId = Group::query()->withoutGlobalScopes()->whereKey((int) $groupId)->value('department_id');

        return $departmentId !== null && $this->isOtherDepartment((int) $departmentId);
    }
}
