<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\FindsIntegrationDevice;
use Illuminate\Foundation\Http\FormRequest;

/**
 * API orqali bo'lim xodimlarini terminalga yuborish. Xodim qo'shish ham biriktirilgan terminalga yozadi, shuning uchun bu
 * yerda qurilmani o'zi qo'shgan bo'lishi shart emas.
 */
class SyncIntegrationDeviceRequest extends FormRequest
{
    use FindsIntegrationDevice;

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            // Oldingi javobdagi `next_after`: shu xodimdan keyingilari yuboriladi.
            'after' => ['nullable', 'integer', 'min:0'],
        ];
    }

    protected function faqatEgasi(): bool
    {
        return false;
    }
}
