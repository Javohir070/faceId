# Integratsiya API

Boshqa tizimlar shu API orqali Biocontrol’ga **xodim qo‘shadi, tahrirlaydi, muddatini uzaytiradi va o‘chiradi**,
o‘z bo‘limi **xodimlarini**, tashkilotdagi **bo‘limlar** va **guruhlarni**, o‘ziga biriktirilgan **terminallarni**
oladi. Hammasi bitta foydalanuvchi va bitta kirish bilan ishlaydi.

> Tashqi tizimni boshidan oxirigacha ulash (terminal qo‘shish, tekshirish, o‘chirish, xodimlar, sinxronlash, `curl`
> namunalari) — [tashqi-tizim-integratsiyasi.md](tashqi-tizim-integratsiyasi.md). Bu hujjat — xodim va ro‘yxat
> yo‘llarining batafsil ma’lumotnomasi.

| Amal | Manzil | Kimniki |
|---|---|---|
| [Xodim qo‘shish](#post-apiintegrationemployees--qoshish) | `POST /api/integration/employees` | o‘z bo‘limiga |
| [Xodimlar ro‘yxati](#get-apiintegrationemployees--royxat) (`?status=expired` — muddati tugaganlar, `?group_id=` — guruh) | `GET /api/integration/employees` | o‘z bo‘limi |
| [Bitta xodim](#get-apiintegrationemployeesjshshir--bitta-xodim) (rasm bilan) | `GET /api/integration/employees/{jshshir}` | o‘z bo‘limi |
| [Tahrirlash](#put-yoki-patch-apiintegrationemployeesjshshir--tahrirlash) | `PUT`/`PATCH /api/integration/employees/{jshshir}` | o‘z bo‘limi |
| [Muddatni uzaytirish](#post-apiintegrationemployeesjshshirextend--muddatni-uzaytirish) | `POST /api/integration/employees/{jshshir}/extend` | o‘z bo‘limi |
| [O‘chirish](#delete-apiintegrationemployeesjshshir--ochirish) | `DELETE /api/integration/employees/{jshshir}` | o‘z bo‘limi |
| [Bo‘limlar](#get-apidepartments--bolimlar) | `GET /api/departments` | butun tashkilot |
| [Bo‘lim va uning xodimlari](#get-apidepartmentsid--bolim-va-uning-xodimlari) | `GET /api/departments/{id}` | faqat o‘z bo‘limi (boshqasi 403) |
| [Guruhlar](#get-apigroups--guruhlar) (`?department_id=` bilan) | `GET /api/groups` | butun tashkilot |
| [Guruh va uning xodimlari](#get-apigroupsid--guruh-va-uning-xodimlari) | `GET /api/groups/{id}` | faqat o‘z bo‘limi guruhi (boshqasi 403) |
| [Terminallar](#get-apidevices--foydalanuvchining-terminallari) | `GET /api/devices` | foydalanuvchiga biriktirilganlar |
| [Bitta terminal](#get-apidevicesid--bitta-terminal) | `GET /api/devices/{id}` | faqat o‘ziniki (boshqasi 404) |
| [Xodimni terminallarga qayta yuborish](tashqi-tizim-integratsiyasi.md#72-bitta-xodimni-hamma-terminallarga) | `POST /api/integration/employees/{jshshir}/sync` | o‘z bo‘limi |
| [Hamma xodimni bitta terminalga](tashqi-tizim-integratsiyasi.md#71-hamma-xodimni-bitta-terminalga) | `POST /api/devices/{id}/sync` | o‘z bo‘limi, o‘z terminali |
| [Qurilma toifalari](tashqi-tizim-integratsiyasi.md#51-qurilma-toifalari) | `GET /api/categories` | butun tashkilot |
| [Terminal qo‘shish, ulash, tahrirlash, o‘chirish](tashqi-tizim-integratsiyasi.md#5-qurilmalar) | `/api/devices` | alohida `Qurilmalar API` ruxsati |

“Kimniki” — bo‘limli foydalanuvchi uchun. **Super-admin** hamma `GET` yo‘llarida butun tashkilotni ko‘radi, lekin
yoza olmaydi ([pastda](#super-admin--faqat-oqish)).

Har bir tizim panel **foydalanuvchisi** nomidan ishlaydi:

- xodim o‘sha foydalanuvchining **bo‘limiga** tushadi;
- xodim foydalanuvchiga biriktirilgan **terminallarga darhol yoziladi**.

Bu “xodim terminalga faqat Sinxronizatsiya orqali boradi” qoidasidan ataylab qilingan istisno (birinchisi —
`/api/legacy`). Terminallar boshqa tizimlar bilan umumiy: API foydalanuvchisiga faqat kerakli terminallarni
biriktiring.

- **Himoya:** panel foydalanuvchisi, rolida `Integratsiya API` ruxsati — `Authorization: Bearer <token>`
  (`POST /api/auth/token`) yoki HTTP Basic email + parol. Token olish, cheklov va kirish xatolari:
  [api-auth.md](api-auth.md).
- **Kod:** `App\Http\Controllers\Api\IntegrationEmployeeController` → `App\Services\IntegrationEmployeeService` →
  `EmployeeService` (baza) va `EmployeeSyncService` (terminal); bo‘lim, guruh va terminal ro‘yxatlari —
  `Api\DepartmentController`, `Api\GroupController` (`DirectoryApiService`) va `Api\DeviceController`. Himoya
  hammasida bir xil: `api.user:integration` (`App\Http\Middleware\AuthenticateApiUser`) va
  `EnsureApiUserHasDepartment`.
- **Hujjat brauzerda:** `/docs/api` — har bir yo‘lni token yoki email + parol bilan shu yerdan sinash mumkin. Sahifa
  `APP_ENV=local` da ochiladi, boshqa muhitda 403.

## Sozlash

1. **`.env`** — API orqali qo‘shilgan xodimlarning ish jadvali (umumiy jadval yoki API foydalanuvchisi bo‘limining
   jadvali):
   ```dotenv
   INTEGRATION_API_SCHEDULE_ID=1
   ```
   Keyin `php artisan config:clear` (kesh ishlatilsa `config:cache`). Bo‘sh yoki mos kelmasa qo‘shish **503** qaytaradi.
2. **Admin → Sozlamalar → Rollar → Qo‘shish.** Masalan, `integratsiya` rolini oching va “Tashqi API” guruhidan
   faqat **Integratsiya API** ni belgilang. “Hammasini belgilash” uni belgilamaydi.
3. **Admin → Sozlamalar → Foydalanuvchilar → Qo‘shish.** Tizim uchun foydalanuvchi yarating: uzun tasodifiy parol,
   xodimlar tushadigan **bo‘lim** va `integratsiya` roli. Bo‘limsiz foydalanuvchi API ni ishlata olmaydi — 403.
   Super-admin faqat o‘qiy oladi (xodim qo‘sha, o‘zgartira olmaydi) — yozadigan tizimga albatta bo‘limli foydalanuvchi
   oching.
4. Shu ro‘yxatdagi bog‘lash belgisi orqali foydalanuvchiga **terminallarni** biriktiring — xodim aynan shularga
   yoziladi. Foydalanuvchi qo‘shgan terminallar ham hisoblanadi.

`Integratsiya API` ruxsati migratsiya bilan yaratiladi (`2026_11_23_100000_add_integration_api_permission`) va
avtomatik faqat super-admin’ga beriladi.

## POST /api/integration/employees — qo‘shish

| Maydon | Majburiy | Izoh |
|---|---|---|
| `last_name`, `first_name` | ha | 80 belgigacha |
| `middle_name` | yo‘q | 80 belgigacha |
| `jshshir` | ha | Aniq 14 raqam. Butun bazada yagona — boshqa bo‘limdagi xodimda bo‘lsa ham 422 |
| `gender` | ha | `1` erkak, `2` ayol |
| `position` | yo‘q | Lavozim, 255 belgigacha |
| `group_id` | yo‘q | Faqat foydalanuvchi bo‘limidagi guruh |
| `valid_from`, `valid_to` | ha | Sana va vaqt (`2026-12-01 00:00:00`) — tizim vaqti (Toshkent). Faqat sana berilsa — 00:00:00. Zona bilan kelsa (`2026-11-30T19:00:00Z`, `+03:00`) tizim vaqtiga o‘giriladi. `valid_to` `valid_from` dan oldin bo‘lsa — 422; o‘tib ketgan sana qabul qilinadi, lekin xodim eshikdan o‘tmaydi |
| `face` | ha | Yuz rasmi, base64 JPEG yoki PNG. Rasmning o‘zi 1 MB gacha (base64 matni 1,4 MB gacha bo‘ladi). `data:image/jpeg;base64,` prefiksi bo‘lishi mumkin |

Javob **201**:

```json
{"ok": true,
 "employee": {"id": 1501, "jshshir": "12345678901234", "fish": "Aminov Sabur Muxtarovich",
              "last_name": "Aminov", "first_name": "Sabur", "middle_name": "Muxtarovich", "gender": 1,
              "position": null, "department_id": 13, "group_id": null,
              "valid_from": "2026-12-01 00:00:00", "valid_to": "2027-12-01 23:59:59"},
 "terminals": [{"id": 3, "name": "Kirish 1", "status": "success", "message": "OK"},
               {"id": 4, "name": "Chiqish", "status": "skipped", "message": "Terminal oflayn"}]}
```

- `terminals[].status`:
  - `success` — yozildi;
  - `skipped` — terminal oflayn yoki xodimda yuz rasmi yo‘q (panel orqali qo‘shilgan xodimni `PUT` qilganda);
  - `failed` — terminal xatosi; terminalning login/paroli panelda sozlanmagan; yoki shu xodim ayni paytda boshqa
    so‘rovda shu terminalga yozilyapti yoki undan o‘chirilyapti va 30 soniyada tugamadi (“Terminal band, birozdan keyin
    qayta urinib ko‘ring”).
- `terminals[].message` — odam o‘qishi uchun, matni o‘zgarishi mumkin. Dasturda faqat `status` ga tayaning. Terminal javob
  bermasa “Terminal javob bermadi (cURL 28)” keladi: to‘liq sabab va terminal manzili faqat serverdagi jurnalda.
- Terminalda shu JSHSHIR bilan boshqa tizim yozgan foydalanuvchi bo‘lsa, u ustidan yoziladi (o‘chirishda — o‘chadi):
  terminallar umumiy, JSHSHIR esa terminalda xodim raqami.
- Terminal xatosi xodimni bekor qilmaydi: xodim bazada qoladi. `skipped` va `failed` terminalga xodim **keyin o‘zi
  yozilmaydi**: terminal ishlay boshlagach, xuddi shu xodimga `POST …/{jshshir}/sync` yuboring.
- Xodim terminallarga navbat bilan, shu so‘rovning o‘zida yoziladi: terminal ko‘p bo‘lsa javob cho‘ziladi. Mijozda kutish
  vaqtini kamida 60 soniya qiling. Javob kelmay qolsa (masalan 504), xodim bazaga yozilgan bo‘lishi mumkin:
  `GET …/{jshshir}` bilan tekshiring va `POST` ni emas (JSHSHIR band — 422), `PUT` ni yuboring.
- Panelda o‘chirilgan, lekin ba’zi terminallardan hali olinmagan odam qayta qo‘shilsa, o‘chirish to‘xtaydi: u yozilgan
  terminalda kutilayotgan o‘chirish bekor bo‘ladi, boshqa terminallarda esa odam turaveradi (qurilma sahifasida ko‘rinadi).
- Foydalanuvchiga terminal biriktirilmagan bo‘lsa `terminals: []`.

## GET /api/integration/employees — ro‘yxat

API foydalanuvchisi **bo‘limining** xodimlari (boshqa bo‘limlar ko‘rinmaydi; super-admin — hamma bo‘limlar), `id`
bo‘yicha tartiblangan.
`INTEGRATION_API_SCHEDULE_ID` talab qilinmaydi.

| Parametr | Majburiy | Izoh |
|---|---|---|
| `search` | yo‘q | FISH yoki JSHSHIR ichidan qidiradi (`Aminov`, `12345678`). 100 belgigacha |
| `status` | yo‘q | Amal qilish muddati holati: `expired`, `expiring`, `active`, `upcoming` (pastda). Boshqa qiymat — 422 |
| `department_id` | yo‘q | Faqat shu bo‘lim xodimlari. Bo‘limli foydalanuvchi — faqat o‘z bo‘limi id si, boshqasi 403 `OTHER_DEPARTMENT`; super-admin — istalgan bo‘lim (bunday bo‘lim yo‘q — bo‘sh ro‘yxat). Son bo‘lmasa — 422 |
| `group_id` | yo‘q | Faqat shu guruhda turgan xodimlar, ichki (bola) guruhlardagilarsiz. Guruh id sini `GET /api/groups` dan oling. Bo‘limli foydalanuvchi — faqat o‘z bo‘limi guruhi, boshqasi 403 `OTHER_DEPARTMENT`; super-admin — istalgan guruh. Bunday guruh yo‘q — bo‘sh ro‘yxat; son bo‘lmasa — 422 |
| `limit` | yo‘q | Sukut 200, eng ko‘pi 1000 |
| `page` | yo‘q | Sukut 1 |

```json
{"ok": true, "count": 1, "total": 87, "page": 1, "limit": 200, "has_more": false,
 "employees": [{"id": 1501, "jshshir": "12345678901234", "fish": "Aminov Sabur Muxtarovich",
                "last_name": "Aminov", "first_name": "Sabur", "middle_name": "Muxtarovich", "gender": 1,
                "position": null, "department_id": 13, "group_id": null,
                "valid_from": "2026-12-01 00:00:00", "valid_to": "2027-12-01 23:59:59"}]}
```

Har xodim maydonlari `POST` javobidagi `employee` bilan bir xil. Hammasini olish uchun `has_more` `false` bo‘lguncha
`page` ni oshiring. `status` siz ro‘yxatda hamma xodimlar, muddati tugaganlar ham bor.

`status` — paneldagi Xodimlar sahifasidagi muddat filtri bilan bir xil:

- `expired` — muddati tugagan (`valid_to` hozirdan oldin). Ularni [`extend`](#post-apiintegrationemployeesjshshirextend--muddatni-uzaytirish)
  bilan uzaytiring;
- `expiring` — amal qilmoqda, lekin muddati yaqin kunlarda tugaydi (sukut 3 kun, serverdagi
  `TELEGRAM_EMPLOYEE_EXPIRY_WARN_DAYS`). Oldindan uzaytirish uchun qulay;
- `active` — hozir amal qilmoqda (tugashiga yaqinlar ham kiradi);
- `upcoming` — `valid_from` hali kelmagan.

Hamma filtrlar birga ishlaydi: xodim ularning hammasiga mos bo‘lishi kerak. `total` faqat mos xodimlarni sanaydi.

```bash
curl -u "integratsiya@example.uz:<parol>" "https://<server>/api/integration/employees?status=expired&page=1"
curl -u "integratsiya@example.uz:<parol>" "https://<server>/api/integration/employees?group_id=40"
```

## GET /api/integration/employees/{jshshir} — bitta xodim

JSHSHIR bo‘yicha xodimning tizimdagi ma’lumotlari. Xodim yo‘q yoki boshqa bo‘limniki bo‘lsa **404** `NOT_FOUND`.
`INTEGRATION_API_SCHEDULE_ID` talab qilinmaydi, terminalga hech narsa yozilmaydi.

```json
{"ok": true,
 "employee": {"id": 1501, "jshshir": "12345678901234", "fish": "Aminov Sabur Muxtarovich",
              "last_name": "Aminov", "first_name": "Sabur", "middle_name": "Muxtarovich", "gender": 1,
              "position": "Hisobchi", "department_id": 13, "group_id": 40,
              "valid_from": "2026-12-01 00:00:00", "valid_to": "2027-12-01 23:59:59",
              "department": {"id": 13, "name": "Moliya bo‘limi"},
              "group": {"id": 40, "name": "Buxgalteriya"},
              "schedule": {"id": 1, "name": "Asosiy", "enter_time": "09:00", "exit_time": "18:00"},
              "status": "active",
              "has_face": true,
              "face": "data:image/jpeg;base64,/9j/4AAQSkZJRg...",
              "terminals": [{"id": 3, "name": "Kirish 1", "synced": true, "synced_at": "2026-11-20 10:00:00", "sync_error": null},
                            {"id": 4, "name": "Chiqish", "synced": false, "synced_at": null, "sync_error": "Terminal xodimni qabul qilmadi: HTTP 500"}]}}
```

- Birinchi maydonlar ro‘yxatdagi bilan bir xil. `department`, `group`, `schedule` — topilmasa `null`.
- `status` — har doim bitta qiymat (ro‘yxatdagi `?status=active` esa tugashiga yaqinlarni ham oladi):
  - `active` — amal qilmoqda, tugashiga yaqin emas;
  - `expiring` — amal qilmoqda, lekin muddati tugashiga yaqin (bir necha kun qoldi);
  - `expired` — muddati tugagan;
  - `upcoming` — `valid_from` hali kelmagan.
- `face` — yuz rasmi, `data:image/jpeg;base64,...` yoki `data:image/png;base64,...`. Uni to‘g‘ridan `<img src>` ga qo‘yish
  yoki `POST`/`PUT` ga qayta yuborish mumkin. Rasm yo‘q bo‘lsa `has_face: false`, `face: null`. Rasm faqat shu
  so‘rovda beriladi, ro‘yxatda yo‘q.
- `terminals` — xodim yozilgan yoki yozishga urinilgan terminallar, faqat API foydalanuvchisiga biriktirilganlari:
  - `synced: true` — oxirgi urinishda yozilgan (`synced_at` — qachon);
  - `synced: false` — oxirgi urinishda yozilmagan, sababi `sync_error` da (xato yoki “Yuz rasmi yo‘q — sinxronlanmadi”).
- Terminal **oflayn** bo‘lgani uchun o‘tkazib yuborilgan (`skipped`) urinish bu yerda ko‘rinmaydi: xodim u terminalga hech
  qachon yozilmagan bo‘lsa, terminal ro‘yxatda yo‘q; oldin yozilgan bo‘lsa, `synced: true` va eski `synced_at` qoladi.
  Shuning uchun `PUT` va `extend` natijasini ularning o‘z javobidan oling.

## PUT (yoki PATCH) /api/integration/employees/{jshshir} — tahrirlash

Maydonlar `POST` dagidek, lekin **hammasi ixtiyoriy**: faqat yuborilganlari o‘zgaradi. `jshshir` o‘zgarmaydi — yuborilsa
ham e’tiborga olinmaydi. Ismning bitta qismi yuborilsa, qolganlari saqlanadi va to‘liq ism qayta yig‘iladi. Yangi muddat
bazadagi ikkinchi chegara bilan ham solishtiriladi: `valid_to` `valid_from` dan oldin bo‘lib qolsa 422 qaytadi.

- `middle_name`, `position`, `group_id` ga `null` yoki bo‘sh matn yuborilsa, maydon tozalanadi. Qolganlariga — 422.
- Rasmni API orqali almashtirish mumkin, olib tashlash mumkin emas (`face: null` — 422). Panelda rasm olib tashlansa, yuz
  terminallardan ham o‘chiriladi va bu xodimga `PUT` / `extend` yangi rasm yuborilmaguncha `skipped` qaytaradi.

Xodim saqlangach, foydalanuvchining terminallariga **qayta yoziladi**. Javob **200**, shakli `POST` bilan bir xil.
Boshqa terminallarda (panel orqali yozilganlarida) eski ma’lumot qoladi — ularni panelda Sinxronizatsiya qiling.

## POST /api/integration/employees/{jshshir}/extend — muddatni uzaytirish

Muddati tugagan (yoki tugayotgan) xodimning amal qilish muddatini uzaytiradi: yangi muddat bazaga yoziladi va xodim
foydalanuvchining terminallariga **darhol qayta yoziladi** — shundan keyin u shu terminallardan `valid_from` dan
boshlab yana o‘tadi. Xodim yo‘q yoki boshqa bo‘limniki bo‘lsa **404** `NOT_FOUND`. `INTEGRATION_API_SCHEDULE_ID`
talab qilinmaydi.

Faqat API foydalanuvchisiga biriktirilgan terminallar yangilanadi. Xodim panel orqali boshqa terminallarga ham
yozilgan bo‘lsa, ularda **eski muddat qoladi** va xodim u yerdan o‘tolmaydi — ularni panelda Sinxronizatsiya qiling
(javobdagi `terminals` ularni ko‘rsatmaydi).

| Maydon | Majburiy | Izoh |
|---|---|---|
| `valid_to` | ha | Yangi tugash sanasi va vaqti, **hozirdan keyin** bo‘lishi shart (aks holda 422). Format `POST` dagidek. Faqat sana yuborilsa 00:00:00 bo‘ladi — kun oxirigacha uchun vaqtni ham yuboring: `2027-12-31 23:59:59` |
| `valid_from` | yo‘q | Yangi boshlanish. Berilmasa bazadagisi qoladi |

- `valid_to` yuborilgan yoki bazadagi `valid_from` dan oldin bo‘lsa — 422.
- Faqat muddat o‘zgaradi: ism, rasm va boshqa maydonlar yuborilsa ham e’tiborga olinmaydi (ular uchun `PUT`/`PATCH`).
- Yangi `valid_to` eskisidan keyin bo‘lishi shart emas: kelajakdagi istalgan sanaga to‘g‘rilash mumkin.

```bash
curl -u "integratsiya@example.uz:<parol>" -H "Content-Type: application/json" \
  -d '{"valid_to":"2027-12-31 23:59:59"}' \
  https://<server>/api/integration/employees/12345678901234/extend
```

Javob **200** — `employee` ro‘yxatdagi maydonlar va yangi holat `status` bilan (`GET …/{jshshir}` dagi kabi: `active`,
`expiring`, `upcoming`); `terminals` `POST` dagidek:

```json
{"ok": true,
 "employee": {"id": 1501, "jshshir": "12345678901234", "fish": "Aminov Sabur Muxtarovich",
              "last_name": "Aminov", "first_name": "Sabur", "middle_name": "Muxtarovich", "gender": 1,
              "position": null, "department_id": 13, "group_id": null,
              "valid_from": "2026-12-01 00:00:00", "valid_to": "2027-12-31 23:59:59",
              "status": "active"},
 "terminals": [{"id": 3, "name": "Kirish 1", "status": "success", "message": "OK"}]}
```

- Terminal xatosi uzaytirishni bekor qilmaydi: bazada yangi muddat qoladi, terminal eski muddat bilan xodimni
  o‘tkazmaydi. Terminal ishlay boshlagach, `extend` ni xuddi shu ma’lumot bilan qayta chaqiring.
- Xodimda yuz rasmi bo‘lmasa terminalga yozilmaydi: `"status": "skipped", "message": "Yuz rasmi yo‘q"`. Rasmni
  `PUT` bilan yuboring — u xodimni terminallarga yangi muddat bilan birga yozadi.
- Muddat kelajakka o‘tgach, Telegram’dagi “muddati tugadi” ogohlantirishlari yangidan boshlanadi.

**Muddati tugaganlarni uzaytirish:** `GET /api/integration/employees?status=expired` bilan ro‘yxatni oling (`has_more`
`false` bo‘lguncha `page` ni oshiring), keyin uzaytiriladigan har bir xodim uchun `POST …/{jshshir}/extend`.
Tugashidan oldin uzaytirish uchun `status=expiring` dan foydalaning.

Diqqat: **avval hamma sahifalarni yig‘ing, keyin uzaytiring.** Uzaytirilgan xodim `status=expired` ro‘yxatidan chiqadi
va keyingi sahifa siljiydi: har sahifadan keyin uzaytirib borsangiz, ba’zi xodimlar o‘tkazib yuboriladi va muddati
o‘tganicha qoladi.

## DELETE /api/integration/employees/{jshshir} — o‘chirish

Xodim u yozilgan **hamma** terminallardan (faqat foydalanuvchiniki emas) shu so‘rovning o‘zida o‘chiriladi, keyin
bazadan.

```json
{"ok": true, "terminals": [{"id": 3, "name": "Kirish 1", "status": "success", "message": "O‘chirildi"}]}
```

Biror terminaldan o‘chirib bo‘lmasa xodim **bazada qoladi** va **502** qaytadi. Oflayn terminalga ham urinib ko‘riladi.
Terminal ishlay boshlagach, qayta urinib ko‘ring:

```json
{"ok": false, "error": {"code": "TERMINAL_ERROR", "message": "..."},
 "terminals": [{"id": 4, "name": "Chiqish", "status": "failed", "message": "Terminal xodimni o‘chirmadi"}]}
```

- 502 da `success` bo‘lgan terminallardan xodim **allaqachon olib tashlangan** — u eshiklardan o‘tolmaydi. Qayta `DELETE`
  faqat qolgan terminallarga boradi va javobda faqat o‘shalar ko‘rinadi.
- O‘chirish fikridan qaytsangiz, xodimga `PUT` yuboring: u foydalanuvchining terminallariga qayta yoziladi.
- Paneldagi o‘chirish boshqacha: xodim bazadan darhol o‘chadi, javob bermagan terminal esa fonda har daqiqa qayta
  uriniladi. API da `ok: true` — xodim hamma terminallardan olingani degani, shuning uchun fonga qoldirilmaydi.
- Terminal o‘chirishni rad etsa, odam unda bor-yo‘qligi so‘raladi. Allaqachon yo‘q bo‘lsa, `success` hisoblanadi.
- Terminal butunlay ishdan chiqqan yoki o‘chirishni doim rad etayotgan bo‘lsa, xodimni panelda o‘chiring.

## GET /api/departments — bo‘limlar

Tashkilotdagi **hamma** bo‘limlar, nom bo‘yicha: id, nomi, xodimlar va guruhlar soni (butun tashkilot bo‘yicha).
Kirish shu API dagidek (token yoki email + parol, `Integratsiya API` ruxsati, foydalanuvchida bo‘lim). Javob
[ma’lumotnoma API](directory-api.md) dagi `/api/v1/departments` bilan bir xil, lekin alohida `DIRECTORY_API_USER`
kerak emas. Bo‘lim nomlari hamma uchun ko‘rinadi, xodimlar esa baribir faqat o‘z bo‘limida
(`/api/integration/employees`).

```bash
curl -H "Authorization: Bearer 15|Xy8Lk..." https://<server>/api/departments
```

```json
{"ok": true, "count": 2, "departments": [
  {"id": 13, "name": "Agentlik", "employees_count": 101, "groups_count": 29},
  {"id": 14, "name": "Fond", "employees_count": 40, "groups_count": 6}
]}
```

## GET /api/departments/{id} — bo‘lim va uning xodimlari

Bo‘lim ma’lumoti (ro‘yxatdagi maydonlar) va shu bo‘lim xodimlari — **faqat API foydalanuvchisining o‘z bo‘limi**
uchun. Xodimlar qismi `GET /api/integration/employees` bilan aynan bir xil: o‘sha maydonlar (rasmsiz), `search`,
`status`, `group_id`, `limit`, `page` parametrlari va 422 lar.

```bash
curl -H "Authorization: Bearer 15|Xy8Lk..." "https://<server>/api/departments/13?status=expired&page=1"
```

```json
{"ok": true,
 "department": {"id": 13, "name": "Agentlik", "employees_count": 101, "groups_count": 29},
 "count": 1, "total": 1, "page": 1, "limit": 200, "has_more": false,
 "employees": [{"id": 1501, "jshshir": "12345678901234", "fish": "Aminov Sabur Muxtarovich",
                "last_name": "Aminov", "first_name": "Sabur", "middle_name": "Muxtarovich", "gender": 1,
                "position": null, "department_id": 13, "group_id": null,
                "valid_from": "2026-12-01 00:00:00", "valid_to": "2027-12-01 23:59:59"}]}
```

- Boshqa bo‘lim id si → **403** `OTHER_DEPARTMENT` (xodimlar berilmaydi). Bo‘limlar ro‘yxatida ko‘rinsa ham, boshqa
  bo‘lim xodimlari va JSHSHIRlari bu API ga yopiq.
- Bunday bo‘lim yo‘q → **404** `NOT_FOUND`.

## GET /api/groups — guruhlar

Tashkilotdagi **hamma** guruhlar (tarkibiy bo‘linmalar), bo‘lim va nom bo‘yicha. Daraxt `parent_id` orqali
(`null` — yuqori daraja). `employees_count` — guruhdagi xodimlar soni (butun tashkilot bo‘yicha). Javob
[ma’lumotnoma API](directory-api.md) dagi `/api/v1/groups` bilan bir xil. Xodim qo‘shishda (`POST`/`PUT`) `group_id`
faqat o‘z bo‘limingiz guruhidan bo‘lishi mumkin.

| Parametr | Majburiy | Izoh |
|---|---|---|
| `department_id` | yo‘q | Faqat shu bo‘lim guruhlari. Bunday bo‘lim yo‘q — bo‘sh ro‘yxat; son bo‘lmasa — 422 |

```bash
curl -H "Authorization: Bearer 15|Xy8Lk..." "https://<server>/api/groups?department_id=13"
```

```json
{"ok": true, "count": 2, "groups": [
  {"id": 40, "name": "Boshqarma", "department_id": 13, "parent_id": null, "employees_count": 12},
  {"id": 41, "name": "Buxgalteriya", "department_id": 13, "parent_id": 40, "employees_count": 5}
]}
```

## GET /api/groups/{id} — guruh va uning xodimlari

Guruh ma’lumoti (ro‘yxatdagi maydonlar) va **shu guruhda turgan** xodimlar — ichki (bola) guruhlardagilarsiz,
`employees_count` bilan bir xil. Xodimlar qismi `GET /api/integration/employees` bilan aynan bir xil: o‘sha maydonlar
(rasmsiz), `search`, `status`, `limit`, `page` va 422 lar. So‘rovdagi `group_id` e’tiborga olinmaydi.

```bash
curl -H "Authorization: Bearer 15|Xy8Lk..." "https://<server>/api/groups/40?status=expired"
```

```json
{"ok": true,
 "group": {"id": 40, "name": "Boshqarma", "department_id": 13, "parent_id": null, "employees_count": 12},
 "count": 1, "total": 1, "page": 1, "limit": 200, "has_more": false,
 "employees": [{"id": 1501, "jshshir": "12345678901234", "fish": "Aminov Sabur Muxtarovich",
                "last_name": "Aminov", "first_name": "Sabur", "middle_name": "Muxtarovich", "gender": 1,
                "position": null, "department_id": 13, "group_id": 40,
                "valid_from": "2026-12-01 00:00:00", "valid_to": "2027-12-01 23:59:59"}]}
```

- Boshqa bo‘lim guruhi → **403** `OTHER_DEPARTMENT` (xodimlar berilmaydi). Super-admin istalgan guruhni oladi.
- Bunday guruh yo‘q → **404** `NOT_FOUND`.

## GET /api/devices — foydalanuvchining terminallari

API foydalanuvchisi qo‘shgan yoki unga biriktirilgan terminallar — xodim aynan shularga yoziladi (`POST`, `PUT`,
`extend` javobidagi `terminals` bilan bir xil to‘plam), `id` bo‘yicha. Kirish shu API dagidek. Boshqa terminallar
ko‘rinmaydi. IP manzil **beriladi**; port, login va parol **berilmaydi**: terminallar boshqa tizimlar bilan umumiy.

```bash
curl -H "Authorization: Bearer 15|Xy8Lk..." https://<server>/api/devices
```

```json
{"ok": true, "count": 2, "devices": [
  {"id": 3, "name": "Kirish 1", "type": "entry", "type_label": "Kirish",
   "category": {"id": 1, "name": "Asosiy bino"}, "ip": "192.168.10.21",
   "is_online": true, "last_ping_at": "2026-11-30 09:00:00"},
  {"id": 4, "name": "Asosiy eshik", "type": "both", "type_label": "Kirish va chiqish",
   "category": {"id": 2, "name": "Hovli"}, "ip": "192.168.10.22",
   "is_online": false, "last_ping_at": null}
]}
```

| Maydon | Turi | Ma’nosi |
|---|---|---|
| `id` | butun son | terminal id si — `GET /api/devices/{id}` va javoblardagi `terminals` dagi id |
| `name` | matn | paneldagi nomi |
| `type` | matn | `entry` — kirish, `exit` — chiqish, `both` — bitta terminal ikkala yo‘nalish uchun |
| `type_label` | matn | `type` ning paneldagi o‘zbekcha nomi |
| `category` | obyekt | `{id, name}` — joylashuv (bino, hovli); amalda doim to‘ldirilgan |
| `ip` | matn yoki `null` | terminalning IP manzili; panelda kiritilmagan bo‘lsa `null` |
| `is_online` | mantiqiy | oxirgi tekshiruvda terminal javob berganmi |
| `last_ping_at` | matn yoki `null` | oxirgi tekshiruv vaqti, `Y-m-d H:i:s`; hali tekshirilmagan bo‘lsa `null` |

- `is_online` ni server har 2 daqiqada yangilaydi (`devices:ping`, `HIKVISION_PING_INTERVAL`, cron kerak). Oflayn terminalga xodim yozilmaydi (`skipped`,
  “Terminal oflayn”).
- Foydalanuvchiga terminal biriktirilmagan bo‘lsa `devices: []`.

## GET /api/devices/{id} — bitta terminal

Bitta terminal id bo‘yicha — maydonlari ro‘yxatdagi bilan bir xil (`ip` ham bor; port, login, parol yo‘q), faqat
foydalanuvchining o‘z terminallari uchun.
Boshqa foydalanuvchining terminali yoki bunday id yo‘q → **404** `NOT_FOUND` (ro‘yxatda ham ko‘rinmaydi).

```bash
curl -H "Authorization: Bearer 15|Xy8Lk..." https://<server>/api/devices/3
```

```json
{"ok": true,
 "device": {"id": 3, "name": "Kirish 1", "type": "entry", "type_label": "Kirish",
            "category": {"id": 1, "name": "Asosiy bino"}, "ip": "192.168.10.21",
            "is_online": true, "last_ping_at": "2026-11-30 09:00:00"}}
```

## Super-admin — faqat o‘qish

Rolida `Integratsiya API` ruxsati bo‘lgan super-admin (bo‘limi bo‘lmasa ham) token yoki email + parol bilan hamma `GET`
yo‘llarini ishlatadi va **butun tashkilotni** ko‘radi:

- `GET /api/integration/employees` — hamma bo‘limlar xodimlari; `?department_id=13` — faqat shu bo‘lim, `?group_id=40` — faqat shu guruh;
- `GET /api/integration/employees/{jshshir}` — istalgan bo‘lim xodimi;
- `GET /api/departments/{id}` — istalgan bo‘lim va faqat uning xodimlari;
- `GET /api/groups/{id}` — istalgan guruh va uning xodimlari;
- `GET /api/departments`, `GET /api/groups` — bo‘limli foydalanuvchidagidek;
- `GET /api/devices`, `GET /api/devices/{id}` — tizimdagi **hamma** terminallar (panel’dagidek).

Yozish (`POST`, `PUT`/`PATCH`, `extend`, `sync`, `DELETE`) super-admin uchun **403** `SUPER_ADMIN`: super-admin uchun bo‘lim va
terminal cheklovlari ishlamaydi, xodim tizimdagi hamma terminallarga — boshqa tizimlarnikiga ham — yozilib ketardi.

## Xatolar

| HTTP | `error.code` | Qachon |
|---|---|---|
| 401 | `UNAUTHORIZED` | Token yoki email/parol yo‘q yoxud noto‘g‘ri, token muddati tugagan |
| 403 | `FORBIDDEN` | Rolida `Integratsiya API` ruxsati yo‘q |
| 403 | `NO_DEPARTMENT` | Foydalanuvchiga bo‘lim biriktirilmagan |
| 403 | `SUPER_ADMIN` | Super-admin bilan yozishga (`POST`, `PUT`/`PATCH`, `extend`, `DELETE`) urinilgan — yozadigan tizim uchun bo‘limli foydalanuvchi oching |
| 403 | `OTHER_DEPARTMENT` | Bo‘limli foydalanuvchi boshqa bo‘limni so‘ragan: `GET /api/departments/{id}`, boshqa bo‘lim guruhi bilan `GET /api/groups/{id}`, ro‘yxatda `?department_id=` yoki `?group_id=` |
| 404 | `NOT_FOUND` | Bu JSHSHIR li xodim yo‘q yoki boshqa bo‘limniki; `GET /api/departments/{id}` da bunday bo‘lim, `GET /api/groups/{id}` da bunday guruh yo‘q; `GET /api/devices/{id}` da terminal yo‘q yoki foydalanuvchiniki emas |
| 422 | — | Tekshiruv xatosi: ro‘yxatda noto‘g‘ri `limit`/`page`/`status`/`department_id`/`group_id`, guruhlarda son bo‘lmagan `department_id`, uzaytirishda o‘tgan `valid_to` ham (Laravel’ning `{"message", "errors"}` shakli, o‘zbekcha) |
| 404, 405 | — | Manzil yoki metod noto‘g‘ri (masalan JSHSHIR o‘rnida harf). Laravel’ning o‘z javobi; JSON kelishi uchun `Accept: application/json` yuboring |
| 413 | — | So‘rov katta: javob nginx’dan, JSON emas ([serverga chiqarganda](#serverga-chiqarganda)) |
| 429 | `TOO_MANY_ATTEMPTS` | Ko‘p xato parol ([api-auth.md](api-auth.md)) |
| 502 | `TERMINAL_ERROR` | O‘chirishda terminal xatosi, xodim bazada qoldi |
| 503 | `NOT_CONFIGURED` | Faqat qo‘shishda: `INTEGRATION_API_SCHEDULE_ID` yo‘q yoki foydalanuvchi bo‘limiga mos emas |
| 504 | — | Terminallar uzoq javob berdi, nginx kutmadi; ish bajarilgan bo‘lishi mumkin — `GET …/{jshshir}` bilan tekshiring |

Har bir qo‘shish, tahrir, uzaytirish va o‘chirish `storage/logs/laravel.log` ga `info` bo‘lib yoziladi (terminaldan
o‘chmagan xodim — `warning`): `user_id` va `employee_id`. Bu audit qatorlarida JSHSHIR, rasm va parol yo‘q. Lekin terminal bilan ishlash qatorlari
(`Hikvision: ...`) panel sinxronizatsiyasidagi kabi terminal xodim raqamini (`employee_no`, ya’ni JSHSHIR) yozadi.

## Sinash

```bash
curl -u "integratsiya@example.uz:<parol>" -H "Content-Type: application/json" \
  -d '{"last_name":"Aminov","first_name":"Sabur","jshshir":"12345678901234","gender":1,"valid_from":"2026-12-01","valid_to":"2027-12-01 23:59:59","face":"<base64>"}' \
  https://<server>/api/integration/employees
```

Diqqat: bu buyruq xodimni **haqiqiy terminallarga yozadi**. Sinash uchun foydalanuvchiga terminal biriktirmang.

Faqat o‘qiydigan yo‘llar hech narsa yozmaydi — ulardan boshlash xavfsiz:

```bash
TOKEN=$(curl -s -H "Content-Type: application/json" \
  -d '{"email":"integratsiya@example.uz","password":"<parol>"}' https://<server>/api/auth/token | jq -r .token)

curl -H "Authorization: Bearer $TOKEN" https://<server>/api/departments
curl -H "Authorization: Bearer $TOKEN" "https://<server>/api/groups?department_id=13"
curl -H "Authorization: Bearer $TOKEN" https://<server>/api/devices
curl -H "Authorization: Bearer $TOKEN" "https://<server>/api/integration/employees?status=expired"
```

Testlar (terminallar soxta):

```bash
php artisan test tests/Feature/Api/IntegrationEmployeeApiTest.php tests/Feature/Api/ApiDepartmentsTest.php \
  tests/Feature/Api/ApiGroupsTest.php tests/Feature/Api/ApiDevicesTest.php
```

## Serverga chiqarganda

1. `git pull`, `composer install`, darhol `php artisan migrate --force` — `Integratsiya API` ruxsati va `device_removals`
   jadvali yaratiladi. Bu jadvalsiz xodim terminalga yozilmaydi (`failed`), panelda o‘chirish ham xato beradi.
2. `npm run build` — panel sahifalari o‘zgargan.
3. `.env` ga `INTEGRATION_API_SCHEDULE_ID`, keyin `php artisan config:cache` va `php artisan route:cache` (kesh
   ishlatilsa).
4. Panelda rol, foydalanuvchi (bo‘lim bilan) va terminallarni biriktiring (yuqoridagi “Sozlash”).
5. Cron’da `schedule:run` har daqiqa ishlasin: terminallarning onlayn holati shu orqali yangilanadi. `queue:work` kerak
   emas.
6. nginx: `client_max_body_size 2m;` (sukut 1 MB — katta rasm 413 qaytaradi) va terminal ko‘p bo‘lsa
   `fastcgi_read_timeout 180s;` (sukut 60 soniya — 504).
7. API ni faqat HTTPS orqali yoki ichki tarmoqda oching: token ham, parol ham sarlavhada ochiq ketadi.
