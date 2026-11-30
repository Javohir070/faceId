<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\IntegrationEmployeeService;
use Illuminate\Http\JsonResponse;

/**
 * Integratsiya API foydalanuvchisining terminallari (`GET /api/devices`, docs/integration-api.md). Himoya
 * integratsiya API dagidek: `api.user:integration` va bo'limi bo'lishi shart.
 */
class DeviceController extends Controller
{
    public function __construct(
        private readonly IntegrationEmployeeService $integration,
    ) {}

    /**
     * Foydalanuvchi qo'shgan yoki unga biriktirilgan terminallar: id, nomi, turi, toifasi, IP manzili (bo'sh bo'lsa
     * `null`), onlayn holati. Port, login va parol berilmaydi.
     */
    public function index(): JsonResponse
    {
        $qurilmalar = $this->integration->devices();

        return response()->json([
            'ok' => true,
            'count' => count($qurilmalar),
            'devices' => $qurilmalar,
        ]);
    }

    /** Bitta terminal id bo'yicha — faqat foydalanuvchiniki; boshqasi yoki yo'q bo'lsa 404. */
    public function show(int $id): JsonResponse
    {
        $qurilma = $this->integration->device($id);

        if ($qurilma === null) {
            return response()->json(
                ['ok' => false, 'error' => ['code' => 'NOT_FOUND', 'message' => 'Qurilma topilmadi.']],
                404,
            );
        }

        return response()->json([
            'ok' => true,
            'device' => $qurilma,
        ]);
    }
}
