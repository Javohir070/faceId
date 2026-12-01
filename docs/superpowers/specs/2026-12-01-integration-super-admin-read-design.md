# Integratsiya API: super-admin o‘qiy oladi, xodimlar ro‘yxatida bo‘lim filtri (qisqa dizayn)

## Maqsad

Foydalanuvchi so‘rovi (2026-12-01): “super-admin uchun barcha xodimlar va bo‘limlar chiqish kerak, xodimlar listda
bo‘limlar bo‘yicha ham filter qo‘yish kerak”.

Hozir integratsiya API ning hamma yo‘llari super-admin’ga 403 `SUPER_ADMIN` qaytaradi
(`EnsureApiUserHasDepartment`): super-admin uchun bo‘lim va terminal cheklovlari ishlamaydi, yozish hamma terminallarga
(boshqa tizimlarnikiga ham) ketardi.

- **Maqsad:** super-admin token yoki email + parol bilan butun tashkilot xodimlari, bo‘limlari, guruhlari va
  terminallarini **o‘qiydi**; `GET /api/integration/employees` ga `department_id` filtri.
- **Maqsad emas:** super-admin orqali yozish.
- **Anti-maqsad:** super-admin bilan xodim qo‘shilib/tahrirlanib hamma terminallarga yozilishi; bo‘limli
  foydalanuvchi `department_id` orqali boshqa bo‘lim xodimlarini ko‘rishi.

## Yondashuvlar

| Yondashuv | Tanlandimi |
|---|---|
| Super-admin faqat o‘qiydi, yozish yo‘llari avvalgidek 403 | **Ha** (foydalanuvchi, AskUserQuestion) |
| Super-admin o‘qiydi va yozadi (qo‘shishda `department_id` majburiy, hamma terminallarga) | Yo‘q |

## Dizayn

- `EnsureApiUserHasDepartment` ga rejim: `:read` — super-admin (bo‘limi bo‘lsa ham, bo‘lmasa ham) o‘tadi; bo‘limli
  foydalanuvchi uchun qoida o‘zgarmaydi (bo‘limsiz — 403 `NO_DEPARTMENT`). Sukut (yozish) — avvalgidek.
- **O‘qish yo‘llari** (`:read`): `GET /api/integration/employees`, `GET /api/integration/employees/{jshshir}`,
  `GET /api/departments`, `GET /api/departments/{id}`, `GET /api/groups`, `GET /api/devices`, `GET /api/devices/{id}`.
  Super-admin uchun global scope’lar o‘chiq — hamma xodim, hamma bo‘lim xodimlari, hamma terminallar.
- **Yozish yo‘llari** (`POST`, `PUT`/`PATCH`, `extend`, `DELETE`) — super-admin 403 `SUPER_ADMIN`, o‘zgarmaydi.
- `department_id` (ixtiyoriy, butun son, aks holda 422) — `ListIntegrationEmployeesRequest` da:
  - super-admin: shu bo‘lim xodimlari (bunday bo‘lim yo‘q — bo‘sh ro‘yxat);
  - bo‘limli foydalanuvchi: o‘z bo‘limi — oddiy ro‘yxat; boshqa id — **403 `OTHER_DEPARTMENT`**
    (`/api/departments/{id}` dagidek).
- `GET /api/departments/{id}`: super-admin istalgan bo‘lim xodimlarini oladi — xodimlar `{id}` bo‘yicha aniq
  filtrlanadi (scope o‘chiq bo‘lgani uchun); bo‘limli foydalanuvchi uchun qoida o‘zgarmaydi.

## Claude qarorlari

- Bo‘limli foydalanuvchining boshqa `department_id` si — bo‘sh ro‘yxat emas, 403: bo‘sh ro‘yxat “bo‘limda xodim yo‘q”
  deb noto‘g‘ri tushunilardi.
- `/api/departments/{id}` da so‘rovdagi `department_id` e’tiborga olinmaydi — yo‘ldagi `{id}` ustun.
