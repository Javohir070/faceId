<?php

namespace App\Http\Requests;

use App\Rules\VisibleDevice;
use Illuminate\Foundation\Http\FormRequest;

class PullReportEventsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(config('menu_permissions.resources')['reports-pull']) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>|string>
     */
    public function rules(): array
    {
        return [
            'device_id' => ['required', 'integer', new VisibleDevice],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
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
            'date.required' => 'Kunni tanlang.',
            'date.date_format' => 'Kun YYYY-MM-DD ko‘rinishida bo‘lishi kerak.',
            'date.before_or_equal' => 'Kelajakdagi kunni tortib bo‘lmaydi.',
            'position.integer' => 'Davom ettirish joyi butun son bo‘lishi kerak.',
            'position.between' => 'Davom ettirish joyi 0 dan 100000 gacha bo‘lishi kerak.',
        ];
    }
}
