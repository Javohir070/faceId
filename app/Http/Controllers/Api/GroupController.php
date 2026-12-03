<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListIntegrationEmployeesRequest;
use App\Services\DirectoryApiService;
use App\Services\IntegrationEmployeeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Integratsiya API foydalanuvchisi uchun guruhlar (`GET /api/groups`, `GET /api/groups/{id}`,
 * docs/integration-api.md). Himoya integratsiya API dagidek: `api.user:integration` va bo'limi bo'lishi shart
 * (super-admin — o'qish uchun).
 *
 * Ro'yxat butun tashkilot bo'yicha (`GET /api/departments` kabi) — javob `/api/v1/groups` bilan bir xil:
 * guruh nomi shaxsiy ma'lumot emas. Guruh xodimlari esa faqat o'z bo'limidan: boshqa bo'lim guruhi — 403.
 */
class GroupController extends Controller
{
    public function __construct(
        private readonly DirectoryApiService $directory,
        private readonly IntegrationEmployeeService $integration,
    ) {}

    /** Guruhlar (daraxt `parent_id` orqali); `department_id` — faqat shu bo'lim guruhlari. */
    public function index(Request $request): JsonResponse
    {
        $filtr = $request->validate([
            'department_id' => ['nullable', 'integer'],
        ]);

        $guruhlar = $this->directory->groups(
            isset($filtr['department_id']) ? (int) $filtr['department_id'] : null,
        );

        return response()->json([
            'ok' => true,
            'count' => count($guruhlar),
            'groups' => $guruhlar,
        ]);
    }

    /**
     * Guruh va unda turgan xodimlar (ichki guruhlarnikisiz) — bo'limli foydalanuvchi uchun faqat o'z bo'limi guruhi.
     * Xodimlar `GET /api/integration/employees` bilan bir xil: `search`, `status`, `limit`, `page`, rasmsiz.
     */
    public function show(ListIntegrationEmployeesRequest $request, int $id): JsonResponse
    {
        $guruh = $this->directory->group($id);

        if ($guruh === null) {
            return $this->xato('NOT_FOUND', 'Guruh topilmadi.', 404);
        }

        if ($request->isOtherDepartment((int) $guruh['department_id'])) {
            return $this->xato('OTHER_DEPARTMENT', 'Bu guruh boshqa bo‘limniki: faqat o‘z bo‘limingiz xodimlari beriladi.', 403);
        }

        // Yo'ldagi {id} so'rovdagi `group_id` dan ustun. Super-admin uchun scope o'chiq — xodimlar guruh va uning
        // bo'limi bo'yicha aniq filtrlanadi.
        $natija = $this->integration->listFiltered([
            ...$request->validated(),
            'department_id' => $guruh['department_id'],
            'group_id' => $id,
        ]);

        return response()->json([
            'ok' => true,
            'group' => $guruh,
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
