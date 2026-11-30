# GET /api/departments — reja

**Goal:** Integratsiya foydalanuvchisi tokeni bilan hamma bo‘limlar ro‘yxati `GET /api/departments` da.

**Spec:** `docs/superpowers/specs/2026-11-30-api-departments-design.md`

## Global Constraints

- O‘zbekcha matn; testlar faqat SQLite (`COMPOSER_PROCESS_TIMEOUT=0 composer test`), `vendor/bin/pint`.
- Commit va push faqat foydalanuvchi so‘rasa.

## Review Focus

- Bearer token bilan ham ishlashi (faqat Basic emas).
- Bo‘lim chekloviga qaramay boshqa bo‘limlar ham ro‘yxatda, sonlar butun tashkilot bo‘yicha.
- Parking ruxsati bilan 403 `FORBIDDEN`, loginsiz 401.

### Task 1: Route, controller, testlar, hujjat

**Files:** Create `app/Http/Controllers/Api/DepartmentController.php`, `tests/Feature/Api/ApiDepartmentsTest.php`;
Modify `routes/api.php`, `tests/Feature/Api/ApiAuthDocumentationTest.php`, `docs/integration-api.md`, `CLAUDE.md`.

- [ ] **Failing tests** (`ApiDepartmentsTest`):
  - `test_integratsiya_foydalanuvchisi_hamma_bolimlarni_oladi`: Basic bilan → 200, `count` 2, o‘z va boshqa bo‘lim,
    `employees_count`/`groups_count` boshqa bo‘lim uchun ham to‘g‘ri.
  - `test_token_bilan_ham_ishlaydi`: `POST /api/auth/token` dan olingan Bearer bilan → 200.
  - `test_loginsiz_401_ruxsatsiz_403`: loginsiz 401; `Parking API` bilan 403 `FORBIDDEN`; bo‘limsiz 403
    `NO_DEPARTMENT`; super-admin 403 `SUPER_ADMIN`.
  - `ApiAuthDocumentationTest`: `/departments` `get` `security` = Bearer + Basic.
- [ ] **Run** `php artisan test tests/Feature/Api/ApiDepartmentsTest.php` → FAIL (404).
- [ ] **Implement** `DepartmentController::index(): JsonResponse` (`DirectoryApiService::departments()`, javob
  `/api/v1/departments` dagidek), route `GET /departments` → `api.departments` with
  `['api.user:integration', EnsureApiUserHasDepartment::class]`.
- [ ] **Run** → PASS; hujjat; to‘liq suite + pint.
