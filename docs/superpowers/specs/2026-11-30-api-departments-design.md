# GET /api/departments — integratsiya foydalanuvchisi uchun bo‘limlar (qisqa dizayn)

## Maqsad

Foydalanuvchi so‘rovi (2026-11-30): “Directory api larni IntegrationEmployee ham ruxsat ochilish kerak”, keyin
“http://127.0.0.1:8000/api/departments shu qilib chiqarib ber”.

Integratsiya API dan foydalanadigan tashqi tizim (panel foydalanuvchisi, token yoki email + parol) bo‘limlar
ro‘yxatini oladi. Hozir bu faqat `/api/v1/departments` da, alohida login-parol (`DIRECTORY_API_USER`) bilan.

- **Maqsad emas:** guruh va xodimlar uchun yangi yo‘l (xodimlar — `/api/integration/employees`), `/api/v1` ni o‘zgartirish.
- **Anti-maqsad:** loginsiz ochiq ro‘yxat; boshqa bo‘lim xodimlarini ko‘rsatish (bu yerda faqat bo‘lim nomi va sonlar).

## Yondashuvlar

| Yondashuv | Tanlandimi |
|---|---|
| Token bilan, hamma bo‘limlar — bo‘lim nomi shaxsiy ma’lumot emas | **Ha** (foydalanuvchi) |
| Token bilan, faqat o‘z bo‘limi (bitta yozuv) | Yo‘q |
| Loginsiz, ochiq — xodim sonlari ham ochiq bo‘lardi | Yo‘q |

## Dizayn

- `GET /api/departments`, route nomi `api.departments`.
- Kirish integratsiya API dagidek: `api.user:integration` (Bearer token yoki Basic email + parol, `Integratsiya API`
  ruxsati) va `EnsureApiUserHasDepartment` (bo‘limsiz — 403 `NO_DEPARTMENT`, super-admin — 403 `SUPER_ADMIN`).
- Javob `/api/v1/departments` bilan bir xil (`DirectoryApiService::departments()`): hamma bo‘limlar nom bo‘yicha,
  `{"ok": true, "count": N, "departments": [{"id", "name", "employees_count", "groups_count"}]}`. Sonlar bo‘lim
  cheklovisiz (butun tashkilot).
- `/docs/api`: `api.user:*` bo‘lgani uchun Bearer/Basic avtomatik qo‘shiladi.
- Hujjat: `docs/integration-api.md` (yangi bo‘lim), `CLAUDE.md` integratsiya qatori.

## Claude qarorlari

- Middleware integratsiya API bilan bir xil (super-admin va bo‘limsiz foydalanuvchi ham 403) — bitta foydalanuvchi,
  bir xil qoidalar.
- Alohida kichik controller (`App\Http\Controllers\Api\DepartmentController::index`): `DirectoryController` ni ikkinchi
  yo‘lga ulash `/docs/api` da bir xil operatsiya nomini beradi.
- Parking ruxsati bilan kirib bo‘lmaydi (faqat `Integratsiya API`).

## Qo‘shimcha: GET /api/departments/{id} — bo‘lim va uning xodimlari (2026-11-30)

Foydalanuvchi so‘rovi: “/api/department/id ham api chiqarish kerak, id yuborsam shu tegishli xodimlar ham chiqish
kerak”. Qaror (AskUserQuestion): **faqat o‘z bo‘limi** — boshqa bo‘lim xodimlari va JSHSHIRlari ko‘rinmaydi.

- `GET /api/departments/{id}` (ko‘plikda, ro‘yxat bilan bir xil), route `api.departments.show`, kirish ro‘yxatdagidek.
- O‘z bo‘limi → 200: `{"ok": true, "department": {id, name, employees_count, groups_count}, "count", "total", "page",
  "limit", "has_more", "employees": [...]}`. Xodimlar — `GET /api/integration/employees` bilan aynan bir xil
  (`IntegrationEmployeeService::list()`, maydonlar, `search`, `status`, `limit`, `page`, 422 lar), rasmsiz.
- Bunday bo‘lim yo‘q → 404 `NOT_FOUND`. Boshqa bo‘lim → **403 `OTHER_DEPARTMENT`**, xodim ma’lumoti yo‘q.
- Claude qarorlari: boshqa bo‘lim uchun 404 emas, 403 — bo‘lim `GET /api/departments` da ko‘rinib turadi, “topilmadi”
  chalg‘itardi; ro‘yxat filtrlari bitta FormRequest’da (`ListIntegrationEmployeesRequest`), ikkala yo‘l ham shuni
  ishlatadi.

## Qo‘shimcha: GET /api/groups — guruhlar (2026-11-30)

Foydalanuvchi so‘rovi: “guruhlar list ham chiqish kerak va department id yuborsa shu tegishlilar chiqish kerak”.

- `GET /api/groups`, route `api.groups`, kirish ro‘yxatdagidek. Javob `/api/v1/groups` bilan bir xil
  (`DirectoryApiService::groups()`): `{"ok": true, "count", "groups": [{id, name, department_id, parent_id,
  employees_count}]}`, bo‘lim va nom bo‘yicha.
- `department_id` (ixtiyoriy, butun son, aks holda 422) — shu bo‘lim guruhlari; bunday bo‘lim yo‘q — bo‘sh ro‘yxat.
- Claude qarori: guruhlar **butun tashkilot** bo‘yicha (`/api/departments` kabi) — so‘rovning o‘zi istalgan bo‘lim
  id si bilan filtrlashni nazarda tutadi, guruh nomi shaxsiy ma’lumot emas. Xodimlar baribir faqat o‘z bo‘limida.

### GET /api/groups/{id} (2026-12-01)

Foydalanuvchi so‘rovi: “api/groups/id ham chiqish kerak”. `/api/departments/{id}` bilan bir xil qoida:

- `{"ok": true, "group": {...ro‘yxatdagi maydonlar}, "count", "total", "page", "limit", "has_more", "employees": [...]}`;
  xodimlar `ListIntegrationEmployeesRequest` filtrlari bilan, rasmsiz.
- Bo‘limli foydalanuvchi: o‘z bo‘limi guruhi → 200, boshqa bo‘lim guruhi → 403 `OTHER_DEPARTMENT`; super-admin —
  istalgan guruh. Yo‘q id → 404 `NOT_FOUND`.
- Claude qarori: xodimlar — faqat **shu guruhda turganlar**, ichki (bola) guruhlardagilar kirmaydi: `employees_count`
  ham shunday sanaydi, va daraxtni tashqi tizim `parent_id` orqali o‘zi yig‘a oladi. `group_id` filtri faqat shu
  yo‘l uchun (so‘rovdan qabul qilinmaydi).

## Qo‘shimcha: GET /api/devices — qurilmalar (2026-11-30)

Foydalanuvchi so‘rovi: “Qurilmalar ham chiqish kerak list”. Qaror (AskUserQuestion): **faqat o‘z qurilmalari** —
foydalanuvchi qo‘shgan yoki unga biriktirilgan terminallar (`AssignedDevicesScope`), ya’ni API xodimni yozadigan
terminallar (`POST`/`PUT`/`extend` javobidagi `terminals` bilan bir xil to‘plam). “Hamma qurilmalar” tanlanmadi.

- `GET /api/devices`, route `api.devices`, kirish `/api/departments` dagidek.
- Javob: `{"ok": true, "count": N, "devices": [{"id", "name", "type", "type_label", "category", "ip", "is_online",
  "last_ping_at"}]}`, `id` bo‘yicha. `type` — `entry` | `exit` | `both`; `type_label` — paneldagi o‘zbekcha nom;
  `category` — `{id, name}` yoki `null`; `last_ping_at` — `Y-m-d H:i:s` yoki `null`.
- **Port, https, login, parol berilmaydi** — terminallar boshqa tizimlar bilan umumiy. IP dastlab ham berilmagan edi;
  2026-11-30 da qo‘shildi (foydalanuvchi so‘rovi: Raqamli Idora «Tizimga qo‘shish» formasida IP o‘zi to‘lsin) —
  `"ip"`: `devices.ip_address`, bo‘sh bo‘lsa `null`.
- `GET /api/devices/{id}` (foydalanuvchi so‘rovi: “qurilma id ham yuborsa shu qurilma ma’lumotlari chiqish kerak”) —
  `{"ok": true, "device": {...}}`, maydonlar ro‘yxatdagidek. Claude qarori: boshqa foydalanuvchining terminali yoki yo‘q
  id → 404 `NOT_FOUND` (bo‘limlardagi 403 dan farqli: begona terminal ro‘yxatda ham ko‘rinmaydi, borligini aytish
  kerak emas); yangi maydon qo‘shilmadi.
- `devices.category_id` NULL bo‘lmaydi — `category` amalda doim obyekt; `null` holati faqat himoya uchun.
- Sahifalash yo‘q (terminallar soni kichik). Claude qarori: tartib `id` bo‘yicha — javoblardagi `terminals` bilan bir xil;
  kod `IntegrationEmployeeService::devices()` da (terminallar bilan ishlash shu yerda).
