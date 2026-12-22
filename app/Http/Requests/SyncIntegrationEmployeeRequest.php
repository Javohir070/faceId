<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\FindsIntegrationEmployee;
use Illuminate\Foundation\Http\FormRequest;

/**
 * API orqali bitta xodimni terminallarga qayta yuborish: tanasi yo'q, faqat `{jshshir}` bo'yicha xodim (topilmasa 404).
 */
class SyncIntegrationEmployeeRequest extends FormRequest
{
    use FindsIntegrationEmployee;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
