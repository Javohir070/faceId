<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\FindsIntegrationDevice;
use Illuminate\Foundation\Http\FormRequest;

/**
 * API orqali aloqani tekshirish: tanasi yo'q. Terminaldan faqat o'qiladi, shuning uchun biriktirilgan qurilmaga ham mumkin.
 */
class ConnectIntegrationDeviceRequest extends FormRequest
{
    use FindsIntegrationDevice;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    protected function faqatEgasi(): bool
    {
        return false;
    }
}
