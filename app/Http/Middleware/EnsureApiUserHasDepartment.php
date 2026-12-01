<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Integratsiya API: xodim foydalanuvchining bo'limiga yoziladi, shuning uchun bo'limsiz foydalanuvchi ishlata olmaydi.
 * `api.user` dan keyin turadi va FormRequest tekshiruvidan oldin ishlaydi.
 *
 * Rejim:
 * - sukut (yozish yo'llari) — super-admin 403 `SUPER_ADMIN`: uning uchun bo'lim va terminal cheklovlari (global
 *   scope’lar) o'chadi, xodim hamma terminallarga (boshqa tizimlarnikiga ham) yozilib, boshqa bo'limlar o'zgarardi;
 * - `:read` (faqat o'qish yo'llari) — super-admin bo'limi bo'lmasa ham o'tadi va butun tashkilotni ko'radi.
 *
 * Bo'limli (scope’li) foydalanuvchining bo'limi bo'lmasa ikkala rejimda ham 403 `NO_DEPARTMENT`.
 */
class EnsureApiUserHasDepartment
{
    public function handle(Request $request, Closure $next, string $rejim = 'write'): Response
    {
        $user = $request->user();

        if ($user !== null && ! $user->isDepartmentScoped()) {
            if ($rejim === 'read') {
                return $next($request);
            }

            return $this->rad('SUPER_ADMIN', 'Super-admin integratsiya API da faqat o‘qiy oladi. Xodim qo‘shish va o‘zgartirish uchun tashqi tizimga alohida, bo‘limli foydalanuvchi oching.');
        }

        if ($user?->department_id === null) {
            return $this->rad('NO_DEPARTMENT', 'Bu foydalanuvchiga bo‘lim biriktirilmagan. Admin → Foydalanuvchilar da bo‘lim tanlang.');
        }

        return $next($request);
    }

    private function rad(string $kod, string $xabar): Response
    {
        return response()->json(['ok' => false, 'error' => ['code' => $kod, 'message' => $xabar]], 403);
    }
}
