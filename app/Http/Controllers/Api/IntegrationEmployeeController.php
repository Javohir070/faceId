<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\DestroyIntegrationEmployeeRequest;
use App\Http\Requests\ExtendIntegrationEmployeeRequest;
use App\Http\Requests\ListIntegrationEmployeesRequest;
use App\Http\Requests\ShowIntegrationEmployeeRequest;
use App\Http\Requests\StoreIntegrationEmployeeRequest;
use App\Http\Requests\SyncIntegrationEmployeeRequest;
use App\Http\Requests\UpdateIntegrationEmployeeRequest;
use App\Services\IntegrationEmployeeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

/**
 * Tashqi tizimlar uchun xodim qo'shish, tahrirlash, o'chirish. Himoya — `api.user:integration`
 * (panel foydalanuvchisi, HTTP Basic, `Integratsiya API` ruxsati) va bo'limi bo'lishi shart.
 *
 * Batafsil: docs/integration-api.md.
 */
class IntegrationEmployeeController extends Controller
{
    public function __construct(
        private readonly IntegrationEmployeeService $integration,
    ) {}

    /**
     * Foydalanuvchi bo'limi xodimlari. `search` — FISH yoki JSHSHIR ichida; `status` — amal qilish muddati holati
     * (`expired` — muddati tugaganlar, `expiring` — tugashiga yaqin, `active`, `upcoming`); `group_id` — shu guruhda
     * turganlar; sahifalanadi.
     */
    public function index(ListIntegrationEmployeesRequest $request): JsonResponse
    {
        $filtr = $request->validated();

        if (isset($filtr['department_id']) && $request->isOtherDepartment((int) $filtr['department_id'])) {
            return $this->xato('OTHER_DEPARTMENT', 'Bu bo‘lim xodimlari sizga ko‘rinmaydi: faqat o‘z bo‘limingiz xodimlari beriladi.', 403);
        }

        if ($request->isOtherDepartmentGroup()) {
            return $this->xato('OTHER_DEPARTMENT', 'Bu guruh boshqa bo‘limniki: faqat o‘z bo‘limingiz xodimlari beriladi.', 403);
        }

        $natija = $this->integration->listFiltered($filtr);

        return response()->json([
            'ok' => true,
            'count' => count($natija['items']),
            'total' => $natija['total'],
            'page' => $natija['page'],
            'limit' => $natija['limit'],
            'has_more' => $natija['has_more'],
            'employees' => $natija['items'],
        ]);
    }

    /** JSHSHIR bo'yicha bitta xodim: nomlar, holat, yuz rasmi va foydalanuvchi terminallaridagi holati. */
    public function show(ShowIntegrationEmployeeRequest $request): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'employee' => $this->integration->details($request->employee()),
        ]);
    }

    /** Xodim qo'shish: bazaga, so'ng foydalanuvchining terminallariga. */
    public function store(StoreIntegrationEmployeeRequest $request): JsonResponse
    {
        $user = $request->user();
        $scheduleId = $this->integration->scheduleId($user);

        if ($scheduleId === null) {
            Log::error('Integratsiya API: INTEGRATION_API_SCHEDULE_ID sozlanmagan yoki bo‘limga mos emas', [
                'user_id' => $user->id,
            ]);

            return $this->xato(
                'NOT_CONFIGURED',
                'API sozlanmagan: ish jadvali (INTEGRATION_API_SCHEDULE_ID) yo‘q. Administratorga murojaat qiling.',
                503,
            );
        }

        $natija = $this->integration->create($user, $request->validated(), $scheduleId);

        Log::info('Integratsiya API: xodim qo‘shildi', [
            'user_id' => $user->id,
            'employee_id' => $natija['employee']->id,
        ]);

        return response()->json([
            'ok' => true,
            'employee' => $this->integration->employeePayload($natija['employee']),
            'terminals' => $natija['terminals'],
        ], 201);
    }

    /** Xodimni tahrirlash (faqat yuborilgan maydonlar), so'ng terminallarga qayta yozish. */
    public function update(UpdateIntegrationEmployeeRequest $request): JsonResponse
    {
        $natija = $this->integration->update($request->employee(), $request->validated());

        Log::info('Integratsiya API: xodim tahrirlandi', [
            'user_id' => $request->user()->id,
            'employee_id' => $natija['employee']->id,
        ]);

        return response()->json([
            'ok' => true,
            'employee' => $this->integration->employeePayload($natija['employee']),
            'terminals' => $natija['terminals'],
        ]);
    }

    /**
     * Amal qilish muddatini uzaytirish (muddati tugagan yoki tugayotgan xodim): yangi muddat bazaga, so'ng
     * foydalanuvchining terminallariga yoziladi. Javobda xodimning yangi holati (`status`).
     */
    public function extend(ExtendIntegrationEmployeeRequest $request): JsonResponse
    {
        $natija = $this->integration->extend($request->employee(), $request->validated());

        Log::info('Integratsiya API: xodim muddati uzaytirildi', [
            'user_id' => $request->user()->id,
            'employee_id' => $natija['employee']->id,
        ]);

        return response()->json([
            'ok' => true,
            'employee' => [
                ...$this->integration->employeePayload($natija['employee']),
                'status' => $natija['employee']->validityStatus(),
            ],
            'terminals' => $natija['terminals'],
        ]);
    }

    /** Xodimni o'zgartirmasdan terminallarga qayta yuborish (terminal oflayn bo'lgan yoki yangi qo'shilgan bo'lsa). */
    public function sync(SyncIntegrationEmployeeRequest $request): JsonResponse
    {
        $xodim = $request->employee();

        if ($xodim->erp_deactivated_at !== null) {
            return $this->xato('EMPLOYEE_INACTIVE', 'Bu xodim ERP da faol emas, terminalga yuborilmaydi.', 409);
        }

        $terminallar = $this->integration->pushToTerminals($xodim);

        Log::info('Integratsiya API: xodim terminallarga qayta yuborildi', [
            'user_id' => $request->user()->id,
            'employee_id' => $xodim->id,
        ]);

        return response()->json([
            'ok' => true,
            'employee' => $this->integration->employeePayload($xodim),
            'terminals' => $terminallar,
        ]);
    }

    /** Xodimni hamma terminallardan, so'ng bazadan o'chirish. Terminal xatosida xodim qoladi — 502. */
    public function destroy(DestroyIntegrationEmployeeRequest $request): JsonResponse
    {
        $xodim = $request->employee();
        $natija = $this->integration->delete($xodim);

        if (! $natija['deleted']) {
            Log::warning('Integratsiya API: xodim terminaldan o‘chmadi, bazada qoldi', [
                'user_id' => $request->user()->id,
                'employee_id' => $xodim->id,
            ]);

            return response()->json([
                'ok' => false,
                'error' => [
                    'code' => 'TERMINAL_ERROR',
                    'message' => 'Xodim ba’zi terminallardan o‘chirilmadi va bazada qoldi. Keyinroq qayta urinib ko‘ring.',
                ],
                'terminals' => $natija['terminals'],
            ], 502);
        }

        Log::info('Integratsiya API: xodim o‘chirildi', [
            'user_id' => $request->user()->id,
            'employee_id' => $xodim->id,
        ]);

        return response()->json(['ok' => true, 'terminals' => $natija['terminals']]);
    }

    private function xato(string $kod, string $xabar, int $status): JsonResponse
    {
        return response()->json(['ok' => false, 'error' => ['code' => $kod, 'message' => $xabar]], $status);
    }
}
