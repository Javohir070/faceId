<?php

namespace App\Http\Requests;

use App\Rules\VisibleDevice;
use Illuminate\Foundation\Http\FormRequest;

class PullEmployeesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(config('menu_permissions.resources')['employees-pull']) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>|string>
     */
    public function rules(): array
    {
        return [
            'device_id' => ['required', 'integer', new VisibleDevice],
            // Yuqori chegara — terminal doim "yana bor" desa ham sahifa cheksiz aylanmasin.
            'position' => ['nullable', 'integer', 'between:0,100000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'device_id.required' => 'Qurilmani tanlang.',
            'position.integer' => 'Davom ettirish joyi butun son bo‘lishi kerak.',
            'position.between' => 'Davom ettirish joyi 0 dan 100000 gacha bo‘lishi kerak.',
        ];
    }
}
