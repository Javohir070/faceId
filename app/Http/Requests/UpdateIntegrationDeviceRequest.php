<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\FindsIntegrationDevice;

/**
 * API orqali qurilmani tahrirlash: faqat yuborilgan maydonlar o'zgaradi, faqat o'zi qo'shgan qurilma.
 */
class UpdateIntegrationDeviceRequest extends StoreIntegrationDeviceRequest
{
    use FindsIntegrationDevice;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return array_map(fn (array $qoidalar): array => ['sometimes', ...$qoidalar], parent::rules());
    }
}
