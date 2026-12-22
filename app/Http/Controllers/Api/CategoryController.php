<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\IntegrationDeviceService;
use Illuminate\Http\JsonResponse;

/**
 * Qurilma toifalari (`GET /api/categories`): qurilma qo'shishda `category_id` shu yerdan olinadi. Himoya integratsiya
 * API dagidek, faqat o'qiladi. Batafsil: docs/tashqi-tizim-integratsiyasi.md.
 */
class CategoryController extends Controller
{
    public function __construct(
        private readonly IntegrationDeviceService $devices,
    ) {}

    /** Hamma toifalar nom bo'yicha: id va nomi. */
    public function index(): JsonResponse
    {
        $toifalar = $this->devices->categories();

        return response()->json([
            'ok' => true,
            'count' => count($toifalar),
            'categories' => $toifalar,
        ]);
    }
}
