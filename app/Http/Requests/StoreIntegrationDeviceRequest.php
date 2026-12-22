<?php

namespace App\Http\Requests;

use App\Rules\TerminalIp;
use App\Services\IntegrationDeviceService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * API orqali qurilma qo'shish (docs/tashqi-tizim-integratsiyasi.md). Maydon nomlari `GET /api/devices` javobidagidek:
 * `ip` (bazada `ip_address`), `type` — entry / exit / both; `login` — terminal logini (bazada `user`).
 * IP + port takrori IntegrationDeviceService da, qulf ostida tekshiriladi.
 */
class StoreIntegrationDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            // GET /api/categories dan.
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')],
            'ip' => ['required', 'ipv4', new TerminalIp],
            // Berilmasa 80.
            'port' => ['sometimes', 'integer', 'min:1', 'max:65535'],
            // Berilmasa false (HTTP).
            'use_https' => ['sometimes', 'boolean'],
            // Terminalning o'z logini va paroli.
            'login' => ['required', 'string', 'max:255'],
            // Shifrlangan holda varchar(255) da turadi: 32 baytdan boshlab sig'maydi. Terminalning o'zida 16 belgigacha.
            'password' => ['required', 'string', 'ascii', 'max:31'],
            // entry — kirish, exit — chiqish, both — ikkalasi.
            'type' => ['required', 'string', Rule::in(array_keys(IntegrationDeviceService::TURLAR))],
        ];
    }
}
