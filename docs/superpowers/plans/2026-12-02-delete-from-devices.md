# Xodim o‘chirilganda terminallardan ham o‘chirish — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans. Steps use checkbox (`- [ ]`) syntax.

**Goal:** Panelda o‘chirilgan xodim shu so‘rovning o‘zida terminallardan ham o‘chadi; ulgurmagani har daqiqa takrorlanadi.

**Architecture:** O‘chirish tranzaksiyasida har terminal uchun `device_removals` yozuvi paydo bo‘ladi. Keyin
`DeviceRemovalService` ularni darhol (20 soniya) va `devices:process-removals` orqali har daqiqa bajaradi.

**Spec:** [2026-12-02-delete-from-devices-design.md](../specs/2026-12-02-delete-from-devices-design.md)

## Global Constraints

- Testlar terminalga chiqmaydi: `Http::fake()` yoki `HikvisionUserService` mock.
- Matnlar o‘zbekcha. Telegram va flash’da JSHSHIR yo‘q.
- Faqat `device_employee` dagi terminallar, `AssignedDevicesScope` siz.
- Vaqt chegarasi: so‘rovda 20 soniya, buyruqda 40 soniya.
- Commit faqat foydalanuvchi so‘rasa.

## Spec’dan aniqlashtirishlar (Claude qarorlari)

- Ulanish xatosi: keyingi urinish 1 daqiqadan keyin. Rad etish: 1, 5, 15, keyin 60 daqiqa; 10-chisidan keyin kuniga 1 marta
  (to‘xtab qolmaydi: terminalda qo‘lda o‘chirilsa, yozuv o‘zi yopiladi).
- Terminal rad etsa, avval odam terminalda bor-yo‘qligi so‘raladi (`userExists`); yo‘q bo‘lsa — bajarilgan hisoblanadi.
- Bir ishga tushishda terminal javob bermasa, uning qolgan yozuvlari shu safar o‘tkaziladi.
- Telegram xabarida ism ham yo‘q: uni boshqa bo‘lim foydalanuvchisi ham oladi. Qurilma sahifasida bo‘limli foydalanuvchi
  faqat o‘z bo‘limi xodimlarining ismini ko‘radi (`device_removals.department_id`).
- Flash: ko‘rinmaydigan terminal nomi aytilmaydi, faqat soni.
- `RemoveHikvisionUsersJob` navbatda qolgan bo‘lsa, shu JSHSHIR bilan xodim qayta qo‘shilganida hech narsa o‘chirmaydi.

## Review Focus

- Xodim o‘chirilib, qayta qo‘shilib, terminalga yuborilgan → terminaldan o‘chib ketmasligi (Task 4).
- 500 xodim birdan o‘chirilganda so‘rov 20 soniyada tugashi (Task 2).
- Oflayn terminal so‘rovni sekinlashtirmasligi (Task 1).
- Terminalda allaqachon yo‘q odam → yozuv abadiy qolmasligi (Task 1).
- Cron va so‘rov bir yozuvni bir vaqtda olmasligi (Task 1: `next_attempt_at` = 1 daqiqa keyin).

---

### Task 1: Jadval va `DeviceRemovalService`

**Files:** Create `database/migrations/2026_12_02_100000_create_device_removals_table.php`, `app/Models/DeviceRemoval.php`,
`app/Services/Hikvision/DeviceRemovalService.php`; Modify `app/Services/Hikvision/HikvisionUserService.php`;
Test `tests/Feature/Hikvision/DeviceRemovalServiceTest.php`.

**Interfaces — Produces:**
- `DeviceRemoval`: `device_id, employee_card, employee_name, department_id, attempts, rejections, last_error, next_attempt_at`;
  `unique(device_id, employee_card)`; `REJECTION_LIMIT = 10`; `device()`.
- `HikvisionUserService::userExists(Device $device, string $employeeNo): ?bool` — `false` faqat `NO MATCH` bo‘lsa.
- `DeviceRemovalService::record(Employee $employee): list<int>`
- `::process(array $ids): array{removed:int, pending:list<int>}` (pending — terminal id’lari, takrorlanishi mumkin)
- `::processDue(): array{removed:int, failed:int}`
- `::cancel(Device $device, string $card): void`, `::isPending(Device $device, string $card): bool`

- [x] Testlar: muvaffaqiyat → yozuv o‘chadi; oflayn → HTTP yo‘q, yozuv qoladi, `attempts` 0; ulanish xatosi → 1 daqiqa,
      `rejections` 0, shu terminalning keyingi yozuvi urinilmaydi; rad etish → `rejections` 1 va oraliqlar 1/5/15/60/1440;
      rad etildi + `NO MATCH` → yozuv o‘chadi; 10-rad etishda Telegram bir marta; 20 soniya chegarasi; bekor qilingan yozuv
      urinilmaydi; `processDue` faqat vaqti kelgan va onlayn; qayta `record` yozuvni yangilaydi.
- [x] Yiqilishini ko‘rish → yozish → o‘tishini ko‘rish.

### Task 2: Panelda o‘chirishni ulash

**Files:** Modify `EmployeeService` (`delete(Employee): array{removed:int, pending:list<int>}`,
`deleteMany(array): array{deleted:int, removed:int, pending:list<int>}`), `EmployeeController::destroy/bulkDestroy`,
`EmployeeSyncService` (`queueRemoveEmployee` olib tashlanadi), `RemoveHikvisionUsersJob`, `Employees/Index.jsx` matni;
Test: `EmployeeAdminTest`, `EmployeeProfileTest`, `DeviceUserAccessTest`, `EmployeeSyncQueueTest`.

Flash: `Xodim o‘chirildi.` + ` N ta terminaldan olib tashlandi.` + ` N tasi javob bermadi yoki ulgurmadi — ulanganda o‘zi
o‘chiriladi: Kirish 2.` (ommaviyda `N ta xodim o‘chirildi.`, `Terminallardan N ta yozuv olib tashlandi.`).

- [x] Testlar: darhol o‘chadi; oflayn terminal → xodim baribir o‘chadi, yozuv qoladi, flash’da nomi; ko‘rinmaydigan
      terminaldan ham o‘chadi, nomi flash’da yo‘q; ommaviy; eski job qayta qo‘shilgan xodimni o‘chirmaydi.

### Task 3: `devices:process-removals`

**Files:** Create `app/Console/Commands/ProcessDeviceRemovalsCommand.php`; Modify `routes/console.php`
(`everyMinute()->withoutOverlapping(10)->runInBackground()`); Test `tests/Feature/Console/ProcessDeviceRemovalsCommandTest.php`.

- [x] Testlar: vaqti kelgani bajariladi, natija chiqariladi; jadvalda bor.

### Task 4: Qayta qo‘shish va tortish himoyasi

**Files:** Modify `EmployeeSyncService::pushToDevice()` (yuborishdan oldin `cancel`), `EmployeePullService::importUser()`
(`isPending` → `skipped`); Test: `DeviceRemovalServiceTest`.

- [x] Testlar: `transferOne` yozuvni bekor qiladi; kutilayotgan odam tortilmaydi, boshqa terminaldan tortiladi.

### Task 5: Qurilma sahifasi

**Files:** Modify `DeviceController::show()` (`pendingRemovals`: `id, name, last_error, rejected, created_at`),
`Devices/Show.jsx`; Test `tests/Feature/Admin/DevicePendingRemovalsTest.php`.

- [x] Testlar: ro‘yxat chiqadi, JSHSHIR yo‘q; bo‘limli foydalanuvchi boshqa bo‘lim ismini ko‘rmaydi.
- [x] Brauzerda soxta terminal bilan tekshirish.

### Task 6: To‘liq tekshirish va hujjatlar

- [x] `CLAUDE.md`, `docs/hikvision-integration.md`, spec; `composer test`, `pint`, `npm run build`.
