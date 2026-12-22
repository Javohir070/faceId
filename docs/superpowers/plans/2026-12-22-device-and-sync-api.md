# Qurilma boshqaruvi va sinxronlash API’si — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans. Steps use checkbox (`- [ ]`) syntax.

**Goal:** Tashqi tizim API orqali Face ID qurilmani qo‘shadi, tekshiradi, o‘chiradi va xodimlarni terminallarga sinxronlaydi.

**Architecture:** Yangi `IntegrationDeviceService` qurilma amallarini boshqaradi (yozish `DeviceService` → repository orqali);
terminal bilan ishlaydigan qismlar mavjud Hikvision servislariga bittadan metod bo‘lib qo‘shiladi. Uzoq ishlar 20
soniyalik bo‘laklarda, mijoz davom ettiradi.

**Tech Stack:** Laravel 12, Spatie Permission, Scramble, PHPUnit (SQLite).

**Spec:** [2026-12-22-device-and-sync-api-design.md](../specs/2026-12-22-device-and-sync-api-design.md)

## Global Constraints

- Testlar terminalga chiqmaydi: `Http::fake()` (`Http::preventStrayRequests()`) yoki servis mock.
- Parol, login, port javobda va jurnalda yo‘q; xato matnida terminal manzili yo‘q; JSHSHIR yangi javoblarda yo‘q.
- Terminalning event manzili (`/ISAPI/Event/notification/httpHosts/1`) hech qachon yozilmaydi.
- Matnlar o‘zbekcha. Commit faqat foydalanuvchi so‘rasa.

## Review Focus

1. Mijoz `POST /api/devices` ni takror yuborsa (timeout’dan keyin) — ikkinchi qurilma emas, 422 (Task 1).
2. Terminal o‘chirish yoki sinxronlash o‘rtasida o‘chib qolsa — qolganlar uchun timeout kutilmaydi, davom ettiriladi (Task 2, 3).
3. Parol noto‘g‘ri — “oflayn” emas, aniq `TERMINAL_UNAUTHORIZED`, bitta urinish (Task 1).
4. O‘chirilgan, lekin hali terminaldan olinmagan odam qurilma o‘chganda eshikda qolib ketmasin (Task 2).
5. Bo‘limda yuboriladigan xodim yo‘q — `done: true`, nollar (Task 3).

---

### Task 1: Ruxsat, kategoriyalar, qurilma qo‘shish / tahrirlash / tekshirish

**Files:** Create `database/migrations/2026_12_22_100000_add_devices_api_permission.php`,
`app/Http/Controllers/Api/CategoryController.php`, `app/Services/IntegrationDeviceService.php`,
`app/Http/Requests/Concerns/FindsIntegrationDevice.php`, `app/Http/Requests/{Store,Update,Connect}IntegrationDeviceRequest.php`,
`app/Rules/TerminalIp.php`, `tests/Feature/Api/IntegrationDeviceApiTest.php`. Modify `config/menu_permissions.php`,
`routes/api.php`, `app/Http/Controllers/Api/DeviceController.php`, `app/Services/IntegrationEmployeeService.php` (qurilma
o‘qish ko‘chadi), `app/Services/Hikvision/HikvisionDeviceService.php`, `app/Exceptions/HikvisionConnectionException.php`,
`lang/uz/validation.php`.

**Interfaces (Produces):**
- `HikvisionDeviceService::checkConnection(Device $device): array{status: 'success'|'failed', code: ?string, message: string}`
- `IntegrationDeviceService::devices(): array`, `device(int $id): ?array`, `payload(Device): array`,
  `create(User, array): array{device: Device, connection: array}`, `update(Device, array): array{device: Device, connection: ?array}`,
  `connect(Device): array`
- `FindsIntegrationDevice::device(): ?Device` (404 / 403 `NOT_OWNER`, 422 dan oldin; `faqatEgasi(): bool`)

- [ ] Testlar: kategoriyalar ro‘yxati; qo‘shish (egasi, shifrlangan parol, javobda maxfiy maydon yo‘q, faqat
  `GET deviceInfo` so‘rovi, `autoconnect` false); terminal oflayn / 401 / boshqa xato; IP + port takrori (begonaniki ham);
  yomon IP’lar; ruxsat, super-admin, bo‘limsiz; tahrirlash (ulanish maydoni o‘zgarsa tekshiradi, nom o‘zgarsa yo‘q);
  begona 404, biriktirilgan 403; connect 200 / 502; ERP yozuvi; migratsiya.
- [ ] Yiqilishini ko‘rish → yozish → `php artisan test tests/Feature/Api/IntegrationDeviceApiTest.php tests/Feature/Api/ApiDevicesTest.php` PASS

### Task 2: Qurilmani o‘chirish

**Files:** Modify `app/Services/Hikvision/DeviceRemovalService.php`, `IntegrationDeviceService`, `Api/DeviceController`,
`routes/api.php`; Create `app/Http/Requests/DestroyIntegrationDeviceRequest.php`; Test: o‘sha fayl.

**Interfaces (Produces):**
- `DeviceRemovalService::removeEveryone(Device $device): array{removed: int, rejected: int, remaining: int, stopped: ?\Throwable}`
- `IntegrationDeviceService::delete(Device, bool $removeEmployees): array{deleted: bool, removed: int, remaining: int, error: ?array{code, message}}`

- [ ] Testlar: sukutda terminalga murojaatsiz, `remaining`; `remove_employees=1` da odamlar (boshqa bo‘limniki va kutilayotgan `device_removals` ham) olinib qurilma o‘chadi; odamsiz qurilma terminalga
  murojaatsiz; oflayn 502 va bitta urinish; rad etgan 502; 20 soniya 202 va davom; faqat egasi.
- [ ] Yiqilishini ko‘rish → yozish → PASS

### Task 3: Sinxronlash

**Files:** Create `app/Http/Requests/SyncIntegrationDeviceRequest.php`, `SyncIntegrationEmployeeRequest.php`; Modify
`IntegrationDeviceService`, `DeviceController`, `IntegrationEmployeeController`, `routes/api.php`; Test:
`tests/Feature/Api/IntegrationSyncApiTest.php`.

**Interfaces (Produces):**
- `IntegrationDeviceService::sync(Device, int $after): array{done: bool, next_after: ?int, success: int, failed: int, skipped: int, remaining: int, problems: list<array{employee_id, status, message}>, error: ?array}`

- [ ] Testlar: faqat o‘z bo‘limi, tugagan va ERP o‘chirganlarsiz; `after` bilan davom; 20 soniya; o‘rtada uzilish 502 +
  `next_after`; oflayn 502; bo‘sh bo‘lim; bitta xodim; ERP o‘chirgan 409; begona 404.
- [ ] Yiqilishini ko‘rish → yozish → PASS

### Task 4: Hujjat

**Files:** Create `docs/tashqi-tizim-integratsiyasi.md`; Modify `CLAUDE.md`, `docs/integration-api.md`, `docs/api-auth.md`,
`tests/Feature/Api/ApiAuthDocumentationTest.php`.

- [ ] Javob namunalari testdagi haqiqiy javobdan olinadi. `/docs/api` testi yangi 7 ta yo‘lni tekshiradi.
- [ ] `vendor/bin/pint` (faqat o‘zgargan fayllar), `composer test`, mustaqil tekshiruv.
