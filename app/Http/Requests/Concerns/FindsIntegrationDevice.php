<?php

namespace App\Http\Requests\Concerns;

use App\Models\Device;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Integratsiya API: `{id}` bo'yicha qurilma. AssignedDevicesScope foydalanuvchi qo'shmagan va unga biriktirilmagan
 * qurilmani ko'rsatmaydi — u ham “topilmadi”. O'zgartirish va o'chirish faqat qurilmani qo'shgan foydalanuvchiga
 * (`faqatEgasi()`): biriktirilgan terminal boshqa odamniki, uning sozlamasi buzilmasin.
 *
 * Tekshiruv `authorize()` da: 404 va 403 yuborilgan ma'lumot xatosidan (422) oldin.
 */
trait FindsIntegrationDevice
{
    private ?Device $topilganQurilma = null;

    public function authorize(): bool
    {
        if ($this->device() === null) {
            throw $this->xatoJavob('NOT_FOUND', 'Qurilma topilmadi.', 404);
        }

        if ($this->faqatEgasi() && (int) $this->device()->user_id !== (int) $this->user()->id) {
            throw $this->xatoJavob('NOT_OWNER', 'Bu qurilma sizga biriktirilgan, lekin uni siz qo‘shmagansiz: o‘zgartirib yoki o‘chirib bo‘lmaydi.', 403);
        }

        return true;
    }

    public function device(): ?Device
    {
        return $this->topilganQurilma ??= Device::query()->find((int) $this->route('id'));
    }

    protected function faqatEgasi(): bool
    {
        return true;
    }

    private function xatoJavob(string $kod, string $xabar, int $status): HttpResponseException
    {
        return new HttpResponseException(response()->json([
            'ok' => false,
            'error' => ['code' => $kod, 'message' => $xabar],
        ], $status));
    }
}
