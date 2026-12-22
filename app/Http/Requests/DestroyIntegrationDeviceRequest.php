<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\FindsIntegrationDevice;
use Illuminate\Foundation\Http\FormRequest;

/**
 * API orqali qurilmani o'chirish: faqat o'zi qo'shgan qurilma. `remove_employees` — odamlar terminaldan ham
 * olinsinmi; berilmasa terminalga tegilmaydi.
 */
class DestroyIntegrationDeviceRequest extends FormRequest
{
    use FindsIntegrationDevice;

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            // 1 — avval xodimlarni terminaldan olib tashlash. Berilmasa yoki 0 — ular terminalda qoladi.
            'remove_employees' => ['sometimes', 'boolean'],
        ];
    }
}
