# Integratsiya API: super-admin o‘qishi va bo‘lim filtri — reja

**Spec:** `docs/superpowers/specs/2026-12-01-integration-super-admin-read-design.md`

## Global Constraints

- O‘zbekcha matn; testlar faqat SQLite (`COMPOSER_PROCESS_TIMEOUT=0 composer test`), `vendor/bin/pint`.
- Commit va push faqat foydalanuvchi so‘rasa.

## Review Focus

- Super-admin hech bir yozish yo‘lidan (POST, PUT, PATCH, extend, DELETE) o‘tmasligi.
- `/api/departments/{id}` super-admin uchun faqat shu bo‘lim xodimlarini berishi (hammasini emas).
- Bo‘limli foydalanuvchi `?department_id=<boshqa>` bilan boshqa bo‘lim xodimini ko‘rmasligi.

### Task 1

**Files:** `app/Http/Middleware/EnsureApiUserHasDepartment.php`, `routes/api.php`,
`app/Http/Requests/ListIntegrationEmployeesRequest.php`, `app/Http/Controllers/Api/IntegrationEmployeeController.php`,
`app/Http/Controllers/Api/DepartmentController.php`, `app/Services/IntegrationEmployeeService.php` (`list()` ga
`?int $departmentId`), testlar (`IntegrationEmployeeApiTest`, `ApiDepartmentsTest`, `ApiDevicesTest`), hujjat
(`docs/integration-api.md`, `CLAUDE.md`).

- [ ] **Failing tests:** super-admin (bo‘limsiz) ro‘yxatda hamma bo‘lim xodimlari, `?department_id=` filtri,
  bitta xodim boshqa bo‘limdan; `/api/departments/{id}` faqat shu bo‘lim; `/api/devices` hamma terminallar;
  `/api/departments` 200; super-admin PUT/DELETE 403 `SUPER_ADMIN`; bo‘limli foydalanuvchi `?department_id=` o‘z — 200,
  boshqa — 403 `OTHER_DEPARTMENT`, `abc` — 422. Eski “super-admin o‘qiy olmaydi” tekshiruvlari yangisiga almashtiriladi.
- [ ] **Run** → FAIL. **Implement**. **Run** → PASS, to‘liq suite + pint, hujjat.
