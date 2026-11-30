<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DirectoryApiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Integratsiya API foydalanuvchisi uchun guruhlar (`GET /api/groups`, docs/integration-api.md). Himoya integratsiya
 * API dagidek: `api.user:integration` va bo'limi bo'lishi shart.
 *
 * Ro'yxat butun tashkilot bo'yicha (`GET /api/departments` kabi) — javob `/api/v1/groups` bilan bir xil:
 * guruh nomi shaxsiy ma'lumot emas.
 */
class GroupController extends Controller
{
    public function __construct(
        private readonly DirectoryApiService $directory,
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
}
