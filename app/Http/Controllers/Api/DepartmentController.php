<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListIntegrationEmployeesRequest;
use App\Services\DirectoryApiService;
use App\Services\IntegrationEmployeeService;
use Illuminate\Http\JsonResponse;

/**
 * Integratsiya API foydalanuvchisi uchun bo'limlar (`GET /api/departments`, `GET /api/departments/{id}`,
 * docs/integration-api.md). Himoya integratsiya API dagidek: `api.user:integration` va bo'limi bo'lishi shart.
 *
 * Ro'yxat butun tashkilot bo'yicha — javob `/api/v1/departments` bilan bir xil: bo'lim nomi shaxsiy ma'lumot emas.
 * Xodimlar esa faqat o'z bo'limidan: boshqa bo'lim id si — 403.
 */
class DepartmentController extends Controller
{
    public function __construct(
        private readonly DirectoryApiService $directory,
        private readonly IntegrationEmployeeService $integration,
    ) {}

    /** Hamma bo'limlar nom bo'yicha: id, nomi, xodim va guruh soni. */
    public function index(): JsonResponse
    {
        $bolimlar = $this->directory->departments();

        return response()->json([
            'ok' => true,
            'count' => count($bolimlar),
            'departments' => $bolimlar,
        ]);
    }

    /**
     * Bo'lim va uning xodimlari — faqat foydalanuvchining o'z bo'limi. Xodimlar `GET /api/integration/employees`
     * bilan bir xil: `search`, `status`, `group_id`, `limit`, `page`, rasmsiz.
     */
    public function show(ListIntegrationEmployeesRequest $request, int $id): JsonResponse
    {
        $bolim = $this->directory->department($id);

        if ($bolim === null) {
            return $this->xato('NOT_FOUND', 'Bo‘lim topilmadi.', 404);
        }

        if ($request->isOtherDepartment($id)) {
            return $this->xato('OTHER_DEPARTMENT', 'Bu bo‘lim xodimlari sizga ko‘rinmaydi: faqat o‘z bo‘limingiz xodimlari beriladi.', 403);
        }

        if ($request->isOtherDepartmentGroup()) {
            return $this->xato('OTHER_DEPARTMENT', 'Bu guruh boshqa bo‘limniki: faqat o‘z bo‘limingiz xodimlari beriladi.', 403);
        }

        // Yo'ldagi {id} ustun: super-admin uchun scope o'chiq, xodimlar aniq shu bo'lim bo'yicha filtrlanadi.
        $natija = $this->integration->listFiltered([...$request->validated(), 'department_id' => $id]);

        return response()->json([
            'ok' => true,
            'department' => $bolim,
            'count' => count($natija['items']),
            'total' => $natija['total'],
            'page' => $natija['page'],
            'limit' => $natija['limit'],
            'has_more' => $natija['has_more'],
            'employees' => $natija['items'],
        ]);
    }

    private function xato(string $kod, string $xabar, int $status): JsonResponse
    {
        return response()->json(['ok' => false, 'error' => ['code' => $kod, 'message' => $xabar]], $status);
    }
}
