<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Services\IntegrationEmployeeService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Integratsiya API: xodimlar ro'yxati filtrlari — `GET /api/integration/employees` va `GET /api/departments/{id}`
 * uchun umumiy (docs/integration-api.md).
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
}
