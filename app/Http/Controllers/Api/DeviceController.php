<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ConnectIntegrationDeviceRequest;
use App\Http\Requests\DestroyIntegrationDeviceRequest;
use App\Http\Requests\StoreIntegrationDeviceRequest;
use App\Http\Requests\SyncIntegrationDeviceRequest;
use App\Http\Requests\UpdateIntegrationDeviceRequest;
use App\Services\IntegrationDeviceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

/**
 * Tashqi tizim uchun Face ID terminallar (docs/tashqi-tizim-integratsiyasi.md). O'qish va xodimlarni yuborish —
 * `api.user:integration`; qo'shish, tahrirlash, tekshirish, o'chirish — alohida `api.user:devices` ruxsati. Yozish faqat
 * bo'limli foydalanuvchiga.
 */
class DeviceController extends Controller
{
    public function __construct(
        private readonly IntegrationDeviceService $devices,
    ) {}

    /**
     * Foydalanuvchi qo'shgan yoki unga biriktirilgan terminallar: id, nomi, turi, toifasi, IP manzili (bo'sh bo'lsa
     * `null`), onlayn holati. Port, login va parol berilmaydi.
     */
    public function index(): JsonResponse
    {
        $qurilmalar = $this->devices->devices();

        return response()->json([
            'ok' => true,
            'count' => count($qurilmalar),
            'devices' => $qurilmalar,
        ]);
    }

    /** Bitta terminal id bo'yicha — faqat foydalanuvchiniki; boshqasi yoki yo'q bo'lsa 404. */
    public function show(int $id): JsonResponse
    {
        $qurilma = $this->devices->device($id);

        if ($qurilma === null) {
            return $this->xato('NOT_FOUND', 'Qurilma topilmadi.', 404);
        }

        return response()->json([
            'ok' => true,
            'device' => $qurilma,
        ]);
    }

    /**
     * Qurilma qo'shish va aloqani darhol tekshirish. Terminal javob bermasa ham qurilma saqlanadi, sababi
     * `connection` da. Terminalga hech narsa yozilmaydi.
     */
    public function store(StoreIntegrationDeviceRequest $request): JsonResponse
    {
        $natija = $this->devices->create($request->user(), $request->validated());

        Log::info('Integratsiya API: qurilma qo‘shildi', [
            'user_id' => $request->user()->id,
            'device_id' => $natija['device']->id,
            'connection' => $natija['connection']['status'],
        ]);

        return response()->json([
            'ok' => true,
            'device' => $this->devices->payload($natija['device']),
            'connection' => $natija['connection'],
        ], 201);
    }

    /**
     * Qurilmani tahrirlash: faqat yuborilgan maydonlar, faqat o'zi qo'shgan qurilma. IP, port, HTTPS, login yoki parol
     * o'zgarsa aloqa qayta tekshiriladi, aks holda `connection` — `null`.
     */
    public function update(UpdateIntegrationDeviceRequest $request): JsonResponse
    {
        $natija = $this->devices->update($request->device(), $request->validated());

        Log::info('Integratsiya API: qurilma tahrirlandi', [
            'user_id' => $request->user()->id,
            'device_id' => $natija['device']->id,
            'fields' => array_keys($request->validated()),
        ]);

        return response()->json([
            'ok' => true,
            'device' => $this->devices->payload($natija['device']),
            'connection' => $natija['connection'],
        ]);
    }

    /** Terminal bilan aloqani tekshirish (faqat o'qiydi). Javob bermasa 502 va sababi. */
    public function connect(ConnectIntegrationDeviceRequest $request): JsonResponse
    {
        $qurilma = $request->device();
        $natija = $this->devices->connect($qurilma);

        if ($natija['status'] !== 'success') {
            return $this->xato((string) $natija['code'], $natija['message'], 502);
        }

        return response()->json([
            'ok' => true,
            'device' => $this->devices->payload($qurilma),
            'connection' => $natija,
        ]);
    }

    /**
     * Qurilmani o'chirish. Sukut bo'yicha terminalga murojaat yo'q: xodimlar terminalda qoladi va eshikdan o'taveradi.
     * `remove_employees=1` — avval tizimga bog'langan xodimlar terminaldan olinadi (terminaldan foydalanadigan boshqa
     * tizimga ham ta'sir qiladi): 20 soniyada tugamasa 202 va `done: false`, shu so'rov takrorlanadi; terminal javob
     * bermasa yoki rad etsa 502, qurilma qoladi. `remaining` — terminalda qolgan odamlar soni.
     */
    public function destroy(DestroyIntegrationDeviceRequest $request): JsonResponse
    {
        $olibTashlash = $request->boolean('remove_employees');
        $natija = $this->devices->delete($request->device(), $olibTashlash);
        $hisob = [
            'done' => $natija['deleted'],
            'removed' => $natija['removed'],
            'remaining' => $natija['remaining'],
        ];

        Log::log($natija['error'] === null ? 'info' : 'warning', 'Integratsiya API: qurilmani o‘chirish', [
            'user_id' => $request->user()->id,
            'device_id' => $request->device()->id,
            'remove_employees' => $olibTashlash,
            'error' => $natija['error']['code'] ?? null,
            ...$hisob,
        ]);

        if ($natija['error'] !== null) {
            return response()->json(['ok' => false, 'error' => $natija['error'], ...$hisob], 502);
        }

        return response()->json(['ok' => true, ...$hisob], $natija['deleted'] ? 200 : 202);
    }

    /**
     * Bo'limning kira oladigan xodimlarini shu terminalga yuborish. 20 soniyada tugamasa `done: false` — so'rov
     * `after` = `next_after` bilan takrorlanadi. Terminal o'chib qolsa 502 va davom etish joyi, qurilma shu orada o'chirilsa 404. `problems` —
     * yuborilmaganlar: xodim id si va sababi.
     */
    public function sync(SyncIntegrationDeviceRequest $request): JsonResponse
    {
        $natija = $this->devices->sync($request->device(), (int) $request->validated('after'));
        $xato = $natija['error'];
        unset($natija['error']);

        Log::log($xato === null ? 'info' : 'warning', 'Integratsiya API: xodimlar terminalga yuborildi', [
            'user_id' => $request->user()->id,
            'device_id' => $request->device()->id,
            'error' => $xato['code'] ?? null,
            ...array_diff_key($natija, ['problems' => true]),
        ]);

        if ($xato !== null) {
            return response()->json(
                ['ok' => false, 'error' => $xato, ...$natija],
                $xato['code'] === 'NOT_FOUND' ? 404 : 502,
            );
        }

        return response()->json(['ok' => true, ...$natija]);
    }

    private function xato(string $kod, string $xabar, int $status): JsonResponse
    {
        return response()->json(['ok' => false, 'error' => ['code' => $kod, 'message' => $xabar]], $status);
    }
}
