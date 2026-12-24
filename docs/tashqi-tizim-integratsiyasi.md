# Tashqi tizimni Biocontrol’ga to‘liq ulash

Bu hujjat bitta tashqi tizimni (masalan, ERP ni) boshidan oxirigacha ulash uchun: Face ID terminallarni qo‘shish,
tekshirish, o‘chirish, xodimlarni qo‘shish, tahrirlash, o‘chirish, terminallarga sinxronlash, bo‘lim va guruhlar, hamda
**davomatni ERP ga yuborish**. Hamma ulashlar shu yerda. Panelga kirish faqat bir marta, foydalanuvchi ochish uchun kerak.

Misollardagi hamma qiymatlar (JSHSHIR, ism, IP, parol, token) o‘ylab topilgan.

**Mundarija**

1. [Qanday ishlaydi](#1-qanday-ishlaydi)
2. [Panelda tayyorgarlik](#2-panelda-tayyorgarlik)
3. [Kirish: token](#3-kirish-token)
4. [Umumiy qoidalar](#4-umumiy-qoidalar)
5. [Qurilmalar](#5-qurilmalar)
6. [Xodimlar](#6-xodimlar)
7. [Sinxronlash](#7-sinxronlash)
8. [Boshidan oxirigacha ulanish](#8-boshidan-oxirigacha-ulanish)
9. [Xato kodlari](#9-xato-kodlari)
10. [Serverga chiqarish](#10-serverga-chiqarish)
11. [ERP ulanganda](#11-erp-ulanganda)

## 1. Qanday ishlaydi

```
Tashqi tizim ──token──────────▶ Biocontrol API ──ISAPI──▶ Face ID terminal     terminallar, xodimlar, rasm
ERP          ◀──shlyuz kaliti── Biocontrol     ◀─ISAPI─── Face ID terminal     davomat (o‘tishlar)
```

- Tashqi tizim terminal bilan **to‘g‘ridan gaplashmaydi**. U faqat Biocontrol’ga so‘rov yuboradi, terminalga
  Biocontrol yozadi. Shuning uchun terminal Biocontrol serveridan ko‘rinishi kerak, tashqi tizimdan emas.
- Tashqi tizim panel **foydalanuvchisi** nomidan ishlaydi. Xodim shu foydalanuvchining **bo‘limiga** tushadi va uning
  **terminallariga** yoziladi: o‘zi qo‘shganlariga va panelda unga biriktirilganlariga.
- Xodimning kaliti — **JSHSHIR** (14 raqam). Terminalda ham xodim shu raqam bilan turadi.
- Xodim qo‘shilsa yoki o‘zgarsa, terminallarga **shu so‘rovning o‘zida** yoziladi. Alohida sinxronlash faqat ikki holatda
  kerak: yangi terminal qo‘shilganda va xodim yozilayotganda terminal oflayn bo‘lganda.

**Hamma ulashlar.** Tashqi tizim → Biocontrol (tashqi tizim so‘rov yuboradi):

| Amal | So‘rov | Ruxsat |
|---|---|---|
| [Token olish](#3-kirish-token) | `POST /api/auth/token` | — |
| [Tokenni bekor qilish](#3-kirish-token) | `DELETE /api/auth/token` | — |
| [Qurilma toifalari](#51-qurilma-toifalari) | `GET /api/categories` | Integratsiya API |
| [Qurilma qo‘shish](#52-qurilma-qoshish) | `POST /api/devices` | **Qurilmalar API** |
| [Ulash (aloqani tekshirish)](#53-ulash-aloqani-tekshirish) | `POST /api/devices/{id}/connect` | **Qurilmalar API** |
| [Qurilmalar ro‘yxati](#54-qurilmalar-royxati-va-bitta-qurilma) | `GET /api/devices`, `GET /api/devices/{id}` | Integratsiya API |
| [Qurilmani tahrirlash](#55-qurilmani-tahrirlash) | `PATCH /api/devices/{id}` | **Qurilmalar API** |
| [Qurilmani o‘chirish](#56-qurilmani-ochirish) | `DELETE /api/devices/{id}` | **Qurilmalar API** |
| [Xodim qo‘shish](#61-xodim-qoshish) | `POST /api/integration/employees` | Integratsiya API |
| [Xodimlar ro‘yxati](#63-xodimlar-royxati) | `GET /api/integration/employees` | Integratsiya API |
| [Bitta xodim](#64-bitta-xodim) | `GET /api/integration/employees/{jshshir}` | Integratsiya API |
| [Xodimni tahrirlash](#65-xodimni-tahrirlash) | `PATCH /api/integration/employees/{jshshir}` | Integratsiya API |
| [Muddatni uzaytirish](#66-muddatni-uzaytirish) | `POST /api/integration/employees/{jshshir}/extend` | Integratsiya API |
| [Xodimni o‘chirish](#67-xodimni-ochirish) | `DELETE /api/integration/employees/{jshshir}` | Integratsiya API |
| [Hamma xodimni bitta terminalga](#71-hamma-xodimni-bitta-terminalga) | `POST /api/devices/{id}/sync` | Integratsiya API |
| [Bitta xodimni hamma terminallarga](#72-bitta-xodimni-hamma-terminallarga) | `POST /api/integration/employees/{jshshir}/sync` | Integratsiya API |
| [Bo‘limlar](#68-bolimlar-va-guruhlar) | `GET /api/departments`, `GET /api/departments/{id}` | Integratsiya API |
| [Guruhlar](#68-bolimlar-va-guruhlar) | `GET /api/groups`, `GET /api/groups/{id}` | Integratsiya API |

Biocontrol → ERP (Biocontrol o‘zi, har daqiqa yuboradi, so‘rash shart emas):

| Amal | So‘rov | Kalit |
|---|---|---|
| [Davomat: kirish va chiqishlar](#113-davomat-erp-ga) | `POST {ERP}/ext/att/v1/events` | ERP shlyuz kaliti |
| [Terminallar ro‘yxati](#112-terminallar-royxati-erp-ga) | `PUT {ERP}/ext/att/v1/devices/{ip}` | ERP shlyuz kaliti |

**Ulanadigan tizim ERP bo‘lsa**, avval [11-bo‘lim](#11-erp-ulanganda) ni o‘qing: serverda bitta sozlama o‘chirilishi kerak,
ERP esa ishdan ketgan xodimni o‘zi o‘chirishi shart.

**Davomatni so‘rab olish (`GET`) yo‘q**: Biocontrol o‘tishlarni terminallardan o‘zi o‘qiydi va ERP ga o‘zi yuboradi.
Kechikish, erta ketish, kelmagan va sababli kunlar yuborilmaydi: ular faqat Biocontrol panelida hisoblanadi, ERP o‘z
qoidasi bilan o‘tishlardan hisoblaydi.

Biocontrol’da yana uchta alohida API bor, bu ulanishga ular kerak emas: avtoturargoh ([parking-api.md](parking-api.md)),
faqat o‘qiladigan ma’lumotnoma ([directory-api.md](directory-api.md)) va eski tizimlar uchun
([legacy-api.md](legacy-api.md)).

## 2. Panelda tayyorgarlik

Buni Biocontrol administratori bir marta qiladi.

1. **Rol.** Admin → Sozlamalar → Rollar → Qo‘shish. Masalan, `tashqi-tizim`. “Tashqi API” guruhidan ikkitasini belgilang:
   - **Integratsiya API** — xodimlar, sinxronlash, ro‘yxatlar;
   - **Qurilmalar API** — terminal qo‘shish, tekshirish, tahrirlash, o‘chirish. Tashqi tizim terminallarni o‘zi
     boshqarmasa, buni **bermang**.
2. **Foydalanuvchi.** Admin → Sozlamalar → Foydalanuvchilar → Qo‘shish: uzun tasodifiy parol, xodimlar tushadigan
   **bo‘lim** va shu rol. Super-admin bo‘lmasin: u API orqali yoza olmaydi (403 `SUPER_ADMIN`).
3. **Ish jadvali.** Serverdagi `.env` da `INTEGRATION_API_SCHEDULE_ID` — API orqali qo‘shilgan xodimlarning jadvali. Bu
   bo‘lmasa xodim qo‘shish 503 `NOT_CONFIGURED` qaytaradi.
4. **Mavjud terminallar** (ixtiyoriy). Panelda oldindan bor terminalni ishlatish uchun uni shu foydalanuvchiga
   biriktiring (Foydalanuvchilar ro‘yxatidagi bog‘lash belgisi). API orqali qo‘shilganlari o‘zi biriktiriladi.

Tashqi tizimga uchta narsa beriladi: server manzili, foydalanuvchining emaili va paroli.

## 3. Kirish: token

```bash
curl -X POST https://<server>/api/auth/token \
  -H "Content-Type: application/json" \
  -d '{"email": "integratsiya@example.uz", "password": "<parol>", "name": "Kadrlar tizimi"}'
```

Javob **201**:

```json
{"ok": true, "token": "15|Xy8Lk...", "token_type": "Bearer", "expires_at": "2026-12-23 11:00:00"}
```

Keyingi hamma so‘rovlarga shu sarlavha qo‘shiladi (`15|` qismi ham tokenga kiradi):

```
Authorization: Bearer 15|Xy8Lk...
```

- Token 24 soat ishlaydi. Tugasa **401** `UNAUTHORIZED` keladi: yangi token olib, so‘rovni qaytaring.
- Bir daqiqada 5 ta xato paroldan keyin **429** `TOO_MANY_ATTEMPTS`; necha soniya kutish `Retry-After` sarlavhasida.
- Ish tugagach tokenni bekor qilish: `DELETE /api/auth/token` → `{"ok": true}`.
- Token o‘rniga har so‘rovda HTTP Basic (email + parol) ham ishlaydi. Batafsil: [api-auth.md](api-auth.md).

## 4. Umumiy qoidalar

- So‘rov va javob — JSON (UTF-8). So‘rovda `Content-Type: application/json` bo‘lsin.
- Muvaffaqiyatli javobda `"ok": true`. Xatoda `"ok": false` va `error.code`, `error.message`. Dasturda **HTTP kodi va
  `error.code`** ga tayaning, `message` matni o‘zgarishi mumkin.
- Tekshiruv xatosi (**422**) boshqa shaklda, `ok` maydonisiz:

  ```json
  {"message": "Bu IP va portdagi qurilma tizimda allaqachon bor.",
   "errors": {"ip": ["Bu IP va portdagi qurilma tizimda allaqachon bor."]}}
  ```

- Sana va vaqt — `2027-12-31 23:59:59`, Toshkent vaqti.
- **Kutish vaqti kamida 60 soniya**, `sync` va qurilmani o‘chirishda 120 soniya bo‘lsin: xodim terminallarga shu
  so‘rovning o‘zida, navbat bilan yoziladi.
- Uzun ishlar (qurilmani o‘chirish, hamma xodimni sinxronlash) 20 soniyalik bo‘laklarda ketadi. Javobda `"done": false`
  bo‘lsa, so‘rovni `done` `true` bo‘lguncha takrorlang.
- Tarmoq uzilib javob kelmasa, ish bajarilgan bo‘lishi mumkin. `POST` ni takrorlashdan oldin ro‘yxatdan tekshiring;
  `GET`, `PATCH`, `DELETE`, `connect`, `sync` ni bemalol takrorlash mumkin.

**Terminal natijasi.** Xodim so‘rovlarida har bir terminal uchun `terminals[]` da bitta qator keladi:

| `status` | Ma’nosi | Nima qilish kerak |
|---|---|---|
| `success` | terminalga yozildi | — |
| `skipped` | terminal oflayn yoki xodimda yuz rasmi yo‘q | terminal yonganda [qayta yuboring](#72-bitta-xodimni-hamma-terminallarga); rasm yo‘q bo‘lsa rasm yuboring |
| `failed` | terminal rad etdi yoki aloqa uzildi, sababi `message` da | sababni tuzatib, qayta yuboring |

Terminal xatosi xodimni bekor qilmaydi: xodim Biocontrol’da saqlanadi. Lekin terminalga keyin **o‘zi yozilmaydi**.

## 5. Qurilmalar

Terminal boshqa tizimlar bilan umumiy bo‘lishi mumkin. Shuning uchun:

- API terminalning **sozlamalarini o‘zgartirmaydi**, event manziliga ham tegmaydi. U faqat xodimlarni yozadi va oladi.
- Boshqa tizim terminalga o‘zi yozgan odamlarga tegilmaydi. Istisno: JSHSHIR bir xil bo‘lsa, bu bitta odam hisoblanadi.
- Terminalning porti, logini va paroli javobda ko‘rinmaydi. Login va parol jurnalga ham yozilmaydi.

### 5.1. Qurilma toifalari

Qurilma qo‘shishda `category_id` (bino, hovli) kerak. Toifalar panelda ochiladi.

```bash
curl https://<server>/api/categories -H "Authorization: Bearer $TOKEN"
```

```json
{"ok": true, "count": 2, "categories": [{"id": 1, "name": "Asosiy bino"}, {"id": 2, "name": "Hovli"}]}
```

### 5.2. Qurilma qo‘shish

`POST /api/devices`

| Maydon | Majburiy | Izoh |
|---|---|---|
| `name` | ha | Nomi, 255 belgigacha |
| `category_id` | ha | `GET /api/categories` dagi `id` |
| `ip` | ha | Terminalning IPv4 manzili, **Biocontrol serveridan** ko‘rinadigani. `127.x`, `169.254.x` va shunga o‘xshash manzillar qabul qilinmaydi |
| `port` | yo‘q | Sukut `80` |
| `use_https` | yo‘q | Sukut `false` |
| `login`, `password` | ha | Terminalning o‘z logini va paroli (ISAPI). Parol — lotin harflari, raqamlar va belgilar, 31 belgigacha |
| `type` | ha | `entry` — kirish, `exit` — chiqish, `both` — bitta terminal ikkalasi uchun |

```bash
curl -X POST https://<server>/api/devices \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"name": "Kirish 1", "category_id": 1, "ip": "192.168.10.21", "port": 80, "use_https": false,
       "login": "admin", "password": "<terminal paroli>", "type": "entry"}'
```

Javob **201**. Aloqa darhol tekshiriladi, natijasi `connection` da:

```json
{"ok": true,
 "device": {"id": 7, "name": "Kirish 1", "type": "entry", "type_label": "Kirish",
            "category": {"id": 1, "name": "Asosiy bino"}, "ip": "192.168.10.21",
            "is_online": true, "last_ping_at": "2026-12-22 11:04:49"},
 "connection": {"status": "success", "code": null, "message": "Terminal javob berdi"}}
```

Terminal javob bermasa ham qurilma **saqlanadi** (u hali yoqilmagan bo‘lishi mumkin) va javob baribir 201:

```json
{"ok": true,
 "device": {"id": 7, "name": "Kirish 1", "type": "entry", "type_label": "Kirish",
            "category": {"id": 1, "name": "Asosiy bino"}, "ip": "192.168.10.21",
            "is_online": false, "last_ping_at": "2026-12-22 11:04:59"},
 "connection": {"status": "failed", "code": "TERMINAL_OFFLINE",
                "message": "Terminal javob bermadi. IP, port, HTTPS va tarmoqni tekshiring."}}
```

- `connection.code` qiymatlari — [5.3](#53-ulash-aloqani-tekshirish) da. Sozlama xato bo‘lsa qurilmani qayta qo‘shmang,
  [tahrirlang](#55-qurilmani-tahrirlash).
- Shu IP va port tizimda bor bo‘lsa **422** (`errors.ip`), uni boshqa foydalanuvchi qo‘shgan bo‘lsa ham. Bunday
  terminalni administrator panelda sizning foydalanuvchingizga biriktiradi.
- Yangi terminalda hali hech kim yo‘q. Mavjud xodimlarni yuborish — [7.1](#71-hamma-xodimni-bitta-terminalga).

### 5.3. Ulash (aloqani tekshirish)

`POST /api/devices/{id}/connect` — saqlangan IP, port, login va parol bilan terminalga kirib ko‘radi. Terminaldan faqat
o‘qiydi, unga hech narsa yozmaydi. Tana kerak emas.

```bash
curl -X POST https://<server>/api/devices/7/connect -H "Authorization: Bearer $TOKEN"
```

Javob **200**:

```json
{"ok": true,
 "device": {"id": 7, "name": "Kirish 1", "type": "entry", "type_label": "Kirish",
            "category": {"id": 1, "name": "Asosiy bino"}, "ip": "192.168.10.21",
            "is_online": true, "last_ping_at": "2026-12-22 11:04:49"},
 "connection": {"status": "success", "code": null, "message": "Terminal javob berdi"}}
```

Ulanib bo‘lmasa **502**:

```json
{"ok": false, "error": {"code": "TERMINAL_UNAUTHORIZED", "message": "Terminal login yoki parolni qabul qilmadi."}}
```

| `error.code` | Sababi | Nima qilish kerak |
|---|---|---|
| `TERMINAL_OFFLINE` | terminal javob bermadi | elektr, tarmoq, IP va portni tekshiring |
| `TERMINAL_UNAUTHORIZED` | login yoki parol noto‘g‘ri | to‘g‘risini `PATCH` bilan yuboring. Ketma-ket urinmang: terminal hisobni vaqtincha bloklashi mumkin |
| `TERMINAL_ERROR` | terminal kutilmagan javob berdi | port va `use_https` ni tekshiring |

Keyin holatni Biocontrol o‘zi kuzatadi: har 2 daqiqada tekshiradi va `is_online` ni yangilaydi. Onlayn terminal bitta
uzilishda emas, ketma-ket 5 ta muvaffaqiyatsiz tekshiruvdan keyin `is_online: false` bo‘ladi. Oflayn terminal yongach,
`connect` uni darhol onlayn qiladi.

### 5.4. Qurilmalar ro‘yxati va bitta qurilma

O‘zingiz qo‘shgan va sizga biriktirilgan terminallar:

```bash
curl https://<server>/api/devices -H "Authorization: Bearer $TOKEN"
curl https://<server>/api/devices/7 -H "Authorization: Bearer $TOKEN"
```

```json
{"ok": true, "count": 1, "devices": [
  {"id": 7, "name": "Kirish 1", "type": "entry", "type_label": "Kirish",
   "category": {"id": 1, "name": "Asosiy bino"}, "ip": "192.168.10.21",
   "is_online": true, "last_ping_at": "2026-12-22 11:04:49"}]}
```

Bittasi so‘ralganda `devices` o‘rniga `"device": {...}`, maydonlari bir xil. Sizniki bo‘lmasa yoki yo‘q bo‘lsa **404**
`NOT_FOUND`.

### 5.5. Qurilmani tahrirlash

`PATCH /api/devices/{id}` — maydonlar qo‘shishdagidek, faqat **yuborilganlari** o‘zgaradi. Faqat **o‘zingiz qo‘shgan**
terminal: administrator biriktirganini o‘zgartirib bo‘lmaydi (**403** `NOT_OWNER`).

```bash
curl -X PATCH https://<server>/api/devices/7 \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"name": "Asosiy kirish"}'
```

```json
{"ok": true,
 "device": {"id": 7, "name": "Asosiy kirish", "type": "entry", "type_label": "Kirish",
            "category": {"id": 1, "name": "Asosiy bino"}, "ip": "192.168.10.21",
            "is_online": true, "last_ping_at": "2026-12-22 11:04:49"},
 "connection": null}
```

`ip`, `port`, `use_https`, `login` yoki `password` o‘zgarsa, aloqa qayta tekshiriladi va `connection` qo‘shishdagidek
to‘ldiriladi. Boshqa maydonlarda terminalga murojaat yo‘q va `connection` — `null`.

IP ni boshqa **jismoniy** terminalga o‘zgartirsangiz:

- xodimlar unga o‘zi ko‘chmaydi, [7.1](#71-hamma-xodimni-bitta-terminalga) bilan yuboring. Ungacha `terminals[].synced` eski
  terminaldagi holatni ko‘rsatib turadi;
- eski terminaldagi odamlar o‘sha yerda qoladi. Ularni olib tashlash kerak bo‘lsa, IP ni o‘zgartirmang: eski qurilmani
  [`remove_employees=1`](#56-qurilmani-ochirish) bilan o‘chirib, yangisini qo‘shing.

### 5.6. Qurilmani o‘chirish

`DELETE /api/devices/{id}` — faqat o‘zingiz qo‘shgan terminal (boshqasi 403 `NOT_OWNER`). Xodimlarning o‘zi va eski
hisobotlar Biocontrol’da qoladi. Terminalga yozilgan odamlar bilan nima qilishni **har safar o‘zingiz tanlaysiz**:

| So‘rov | Terminaldagi odamlar | Oqibati |
|---|---|---|
| `DELETE /api/devices/7` (sukut) | **qoladi**, terminalga murojaat yo‘q | Qurilma o‘chirilgandan keyin ham ular shu eshikdan **o‘taveradi**, o‘tishlari esa Biocontrol’da hisobga olinmaydi. Bog‘lanish ham o‘chadi: keyinroq `DELETE` xodim so‘rovi ularni bu terminaldan olmaydi |
| `DELETE /api/devices/7?remove_employees=1` | **olib tashlanadi**, keyin qurilma o‘chadi | Terminaldan **boshqa tizim ham foydalansa, unga ham ta’sir qiladi**: o‘sha odamlar uning uchun ham eshikdan o‘tolmay qoladi |

Qaysi birini tanlash kerak:

- Terminal faqat Biocontrol’niki va odamlar endi o‘tmasligi kerak — `remove_employees=1`.
- Terminaldan boshqa tizim ham foydalanadi (yoki bilmaysiz) — sukutdagisi. Avval administratordan so‘rang: bitta terminalga
  Biocontrol’ning ikkinchi o‘rnatmasi ham ulangan bo‘lishi mumkin.
- Terminal buzilgan yoki olib ketilgan — sukutdagisi: `remove_employees=1` javob bermagan terminalni o‘chirmaydi.

**Sukut bo‘yicha** (odamlar terminalda qoladi):

```bash
curl -X DELETE https://<server>/api/devices/7 -H "Authorization: Bearer $TOKEN"
```

Javob **200** — qurilma o‘chdi, `remaining` ta odam terminalda qoldi. Bunga panelda o‘chirilgan, lekin shu terminaldan hali
olib ulgurilmagan odamlar ham kiradi:

```json
{"ok": true, "done": true, "removed": 0, "remaining": 42}
```

**Odamlarni ham olib tashlab:**

```bash
curl -X DELETE "https://<server>/api/devices/7?remove_employees=1" -H "Authorization: Bearer $TOKEN"
```

Javob **200** — hammasi olindi, qurilma o‘chdi:

```json
{"ok": true, "done": true, "removed": 42, "remaining": 0}
```

Javob **202** — odam ko‘p, 20 soniyada ulgurmadi. Qurilma hali bor. Shu so‘rovni `done: true` bo‘lguncha takrorlang:

```json
{"ok": true, "done": false, "removed": 60, "remaining": 85}
```

Javob **502** — terminal javob bermadi yoki o‘chirishni rad etdi. Qurilma **qoladi**, `remaining` ta odam hali terminalda.
Terminal yongach qayta yuboring:

```json
{"ok": false,
 "error": {"code": "TERMINAL_OFFLINE", "message": "Terminal javob bermadi. IP, port, HTTPS va tarmoqni tekshiring."},
 "done": false, "removed": 12, "remaining": 30}
```

`remove_employees=1` Biocontrol’da shu terminalga bog‘langan **hamma** xodimni oladi: boshqa bo‘limlarnikini ham, panelda
“Xodim tortish” bilan terminaldan o‘qib olinganlarni ham. Boshqa tizim o‘zi yozgan, Biocontrol’da yo‘q odamlarga tegilmaydi.

## 6. Xodimlar

Faqat o‘z bo‘limingiz xodimlari. Boshqa bo‘lim xodimi — **404** `NOT_FOUND`.

### 6.1. Xodim qo‘shish

`POST /api/integration/employees`

| Maydon | Majburiy | Izoh |
|---|---|---|
| `last_name`, `first_name` | ha | Familiya, ism; 80 belgigacha |
| `middle_name` | yo‘q | Otasining ismi; 80 belgigacha |
| `jshshir` | ha | Aniq 14 raqam. Butun tizimda yagona: boshqa bo‘limda bo‘lsa ham 422 |
| `gender` | ha | `1` — erkak, `2` — ayol |
| `position` | yo‘q | Lavozim; 255 belgigacha |
| `group_id` | yo‘q | O‘z bo‘limingiz guruhi — [6.8](#68-bolimlar-va-guruhlar) |
| `valid_from`, `valid_to` | ha | Qachondan qachongacha eshikdan o‘ta oladi. Faqat sana yuborilsa 00:00:00, shuning uchun kun oxirini vaqti bilan yozing |
| `face` | ha | Yuz rasmi, base64 — [6.2](#62-yuz-rasmi) |

```bash
curl -X POST https://<server>/api/integration/employees \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"last_name": "Karimov", "first_name": "Ali", "middle_name": "Valiyevich",
       "jshshir": "12345678901234", "gender": 1, "position": "Muhandis",
       "valid_from": "2026-12-22 00:00:00", "valid_to": "2027-12-31 23:59:59",
       "face": "<base64>"}'
```

Javob **201**:

```json
{"ok": true,
 "employee": {"id": 1501, "jshshir": "12345678901234", "fish": "Karimov Ali Valiyevich",
              "last_name": "Karimov", "first_name": "Ali", "middle_name": "Valiyevich", "gender": 1,
              "position": "Muhandis", "department_id": 13, "group_id": null,
              "valid_from": "2026-12-22 00:00:00", "valid_to": "2027-12-31 23:59:59"},
 "terminals": [{"id": 7, "name": "Kirish 1", "status": "success", "message": "OK"},
               {"id": 8, "name": "Chiqish 1", "status": "skipped", "message": "Terminal oflayn"}]}
```

Javobni kutmay ulanish uzilsa, xodim yozilgan bo‘lishi mumkin: avval `GET …/{jshshir}` bilan tekshiring.

### 6.2. Yuz rasmi

- Format: **JPEG yoki PNG**, faylning o‘zi **1 MB gacha**.
- JSON ichida **base64 matn** bo‘lib yuboriladi. Boshida `data:image/jpeg;base64,` bo‘lsa ham qabul qilinadi.
- Rasmda bitta odam, yuz to‘liq va to‘g‘ridan ko‘rinsin, yorug‘lik tekis bo‘lsin. Terminal yuzni topa olmasa rasmni
  qabul qilmaydi: xodim tizimda saqlanadi, `terminals[].status` esa `failed` bo‘ladi (“Terminal yuz rasmini qabul
  qilmadi: …”). Boshqa rasmni `PATCH` bilan yuboring.
- Katta rasm va PNG terminal uchun avtomatik kichraytirilib, JPEG ga o‘giriladi.

Rasm bilan so‘rovni fayldan tayyorlash (Linux, `jq` kerak):

```bash
base64 -w0 yuz.jpg | jq -R '{last_name: "Karimov", first_name: "Ali", jshshir: "12345678901234", gender: 1,
  valid_from: "2026-12-22 00:00:00", valid_to: "2027-12-31 23:59:59", face: .}' > xodim.json

curl -X POST https://<server>/api/integration/employees \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d @xodim.json
```

### 6.3. Xodimlar ro‘yxati

```bash
curl "https://<server>/api/integration/employees?search=Karimov&limit=200&page=1" -H "Authorization: Bearer $TOKEN"
```

```json
{"ok": true, "count": 1, "total": 1, "page": 1, "limit": 200, "has_more": false,
 "employees": [{"id": 1501, "jshshir": "12345678901234", "fish": "Karimov Ali Valiyevich",
                "last_name": "Karimov", "first_name": "Ali", "middle_name": "Valiyevich", "gender": 1,
                "position": "Muhandis", "department_id": 13, "group_id": null,
                "valid_from": "2026-12-22 00:00:00", "valid_to": "2027-12-31 23:59:59"}]}
```

| Parametr | Izoh |
|---|---|
| `search` | FISH yoki JSHSHIR ichidan |
| `status` | `active` — amal qilmoqda, `expiring` — tugashiga yaqin, `expired` — tugagan, `upcoming` — hali boshlanmagan |
| `group_id` | Faqat shu guruhdagilar |
| `limit`, `page` | Sukut 200 va 1; `limit` eng ko‘pi 1000. `has_more` `false` bo‘lguncha `page` ni oshiring |

### 6.4. Bitta xodim

```bash
curl https://<server>/api/integration/employees/12345678901234 -H "Authorization: Bearer $TOKEN"
```

```json
{"ok": true,
 "employee": {"id": 1501, "jshshir": "12345678901234", "fish": "Karimov Ali Valiyevich",
              "last_name": "Karimov", "first_name": "Ali", "middle_name": "Valiyevich", "gender": 1,
              "position": "Muhandis", "department_id": 13, "group_id": null,
              "valid_from": "2026-12-22 00:00:00", "valid_to": "2027-12-31 23:59:59",
              "department": {"id": 13, "name": "Moliya bo‘limi"}, "group": null,
              "schedule": {"id": 1, "name": "Asosiy", "enter_time": "09:00", "exit_time": "18:00"},
              "status": "active", "has_face": true, "face": "data:image/jpeg;base64,/9j/4AAQSkZJRg...",
              "terminals": [{"id": 7, "name": "Kirish 1", "synced": true,
                             "synced_at": "2026-12-22 11:05:10", "sync_error": null}]}}
```

`terminals[].synced` — xodim shu terminalga oxirgi urinishda yozilganmi; yozilmagan bo‘lsa sababi `sync_error` da. Yuz
rasmi faqat shu so‘rovda beriladi, ro‘yxatda yo‘q.

### 6.5. Xodimni tahrirlash

`PATCH` (yoki `PUT`) — faqat yuborilgan maydonlar o‘zgaradi, xodim terminallarga darhol qayta yoziladi. `jshshir` ni
o‘zgartirib bo‘lmaydi: noto‘g‘ri bo‘lsa xodimni o‘chirib, qaytadan qo‘shing.

```bash
curl -X PATCH https://<server>/api/integration/employees/12345678901234 \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"position": "Bosh muhandis", "face": "<yangi rasm, base64>"}'
```

Javob **200**, shakli [qo‘shishdagidek](#61-xodim-qoshish) (`employee` va `terminals`). `middle_name`, `position`, `group_id`
ga `null` yuborilsa maydon tozalanadi; rasmni faqat almashtirish mumkin.

### 6.6. Muddatni uzaytirish

```bash
curl -X POST https://<server>/api/integration/employees/12345678901234/extend \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"valid_to": "2028-12-31 23:59:59"}'
```

Javob **200** — qo‘shishdagidek, `employee` ichida qo‘shimcha `status` bilan (`"status": "active"`). `valid_to` hozirdan
keyin bo‘lishi shart (422). Ixtiyoriy `valid_from` ham yuborish mumkin.

### 6.7. Xodimni o‘chirish

Xodim u yozilgan **hamma** terminallardan olinadi, keyin tizimdan o‘chadi:

```bash
curl -X DELETE https://<server>/api/integration/employees/12345678901234 -H "Authorization: Bearer $TOKEN"
```

```json
{"ok": true, "terminals": [{"id": 7, "name": "Kirish 1", "status": "success", "message": "O‘chirildi"}]}
```

Biror terminaldan olib bo‘lmasa **502** `TERMINAL_ERROR` va xodim tizimda **qoladi**. Terminal yongach qayta yuboring:
`ok: true` — xodim hech bir terminalda yo‘q degani.

```json
{"ok": false, "error": {"code": "TERMINAL_ERROR", "message": "..."},
 "terminals": [{"id": 7, "name": "Kirish 1", "status": "failed", "message": "Terminal javob bermadi (cURL 28)"}]}
```

Odamni vaqtincha to‘xtatish uchun o‘chirish shart emas: `PATCH` bilan `valid_to` ni o‘tgan vaqtga qo‘ying
(`terminals` da `success` bo‘lgan terminallar uni shu zahoti o‘tkazmay qo‘yadi).

### 6.8. Bo‘limlar va guruhlar

Xodimni guruhga qo‘shish uchun `group_id` shu yerdan olinadi. Biocontrol’da **bo‘lim** — tashkilot (Agentlik, Fond …),
**guruh** — uning ichidagi haqiqiy bo‘linma. Ya’ni tashqi tizimdagi “bo‘lim” odatda bu yerdagi **guruhga** to‘g‘ri keladi.
Ikkalasi ham faqat o‘qiladi, panelda yaratiladi.

```bash
curl https://<server>/api/departments -H "Authorization: Bearer $TOKEN"
```

```json
{"ok": true, "count": 1,
 "departments": [{"id": 13, "name": "Agentlik", "employees_count": 120, "groups_count": 2}]}
```

```bash
curl "https://<server>/api/groups?department_id=13" -H "Authorization: Bearer $TOKEN"
```

```json
{"ok": true, "count": 2,
 "groups": [{"id": 40, "name": "Buxgalteriya", "department_id": 13, "parent_id": null, "employees_count": 8},
            {"id": 41, "name": "Kassa", "department_id": 13, "parent_id": 40, "employees_count": 2}]}
```

- Ro‘yxatlar butun tashkilot bo‘yicha. `parent_id` — ustki guruh, `null` bo‘lsa eng yuqorigisi.
- `GET /api/departments/{id}` va `GET /api/groups/{id}` shu bo‘lim yoki guruhni (`department` / `group`) va uning
  xodimlarini beradi: `employees`, `total`, `page`, `limit`, `has_more` va filtrlar [6.3](#63-xodimlar-royxati) dagidek.
  Faqat o‘z bo‘limingizniki: boshqasi **403** `OTHER_DEPARTMENT`, yo‘g‘i **404**. Guruhda ichki guruhlar xodimlari chiqmaydi.

## 7. Sinxronlash

Xodim qo‘shilganda, tahrirlanganda va muddati uzaytirilganda terminallarga o‘zi yoziladi. Quyidagilar qolgan holatlar uchun.

### 7.1. Hamma xodimni bitta terminalga

`POST /api/devices/{id}/sync` — bo‘limingizning kira oladigan hamma xodimlarini shu terminalga yozadi. Yangi terminal
qo‘shilganda yoki terminal almashtirilganda kerak.

```bash
curl -X POST https://<server>/api/devices/7/sync -H "Authorization: Bearer $TOKEN"
```

Javob **200**. Hammasi yozildi:

```json
{"ok": true, "done": true, "next_after": null,
 "success": 42, "failed": 0, "skipped": 0, "remaining": 0, "problems": []}
```

Xodim ko‘p bo‘lsa 20 soniyadan keyin to‘xtaydi:

```json
{"ok": true, "done": false, "next_after": 1540,
 "success": 24, "failed": 1, "skipped": 1, "remaining": 60,
 "problems": [
   {"employee_id": 1512, "status": "skipped", "message": "Yuz rasmi yo‘q"},
   {"employee_id": 1533, "status": "failed", "message": "Terminal yuz rasmini qabul qilmadi: faceRecognitionFailed (HTTP 400)"}]}
```

Davom ettirish uchun `next_after` ni `after` qilib yuboring, `done: true` bo‘lguncha:

```bash
curl -X POST https://<server>/api/devices/7/sync \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"after": 1540}'
```

| Maydon | Ma’nosi |
|---|---|
| `done` | hamma xodim ko‘rib chiqildimi |
| `next_after` | keyingi so‘rovdagi `after`; tugagan bo‘lsa `null` |
| `success`, `failed`, `skipped` | **shu so‘rovdagi** sonlar; umumiysini o‘zingiz qo‘shib borasiz |
| `remaining` | hali navbati kelmaganlar |
| `problems` | yozilmagan xodimlar: `employee_id` (ro‘yxatdagi `id`) va sababi |

- Muddati tugagan xodimlar yuborilmaydi: ular baribir o‘ta olmaydi.
- `sync` terminaldan hech kimni **o‘chirmaydi**, faqat yozadi. Qayta yuborish xavfsiz: borlari yangilanadi.
- Terminal oflayn bo‘lsa yoki o‘rtada o‘chib qolsa **502**:

  ```json
  {"ok": false,
   "error": {"code": "TERMINAL_OFFLINE", "message": "Terminal javob bermadi. IP, port, HTTPS va tarmoqni tekshiring."},
   "done": false, "next_after": 1520,
   "success": 12, "failed": 0, "skipped": 0, "remaining": 74, "problems": []}
  ```

  Avval [`connect`](#53-ulash-aloqani-tekshirish) muvaffaqiyatli bo‘lsin, keyin `sync` ni `after` = `next_after` bilan davom
  ettiring. `next_after` `null` bo‘lsa boshidan boshlang.
- Yuborish paytida qurilma o‘chirilsa **404** `NOT_FOUND`, qolganlar yuborilmaydi.

### 7.2. Bitta xodimni hamma terminallarga

`POST /api/integration/employees/{jshshir}/sync` — ma’lumotni o‘zgartirmasdan xodimni terminallaringizga qayta yozadi.
Oldingi javobda `skipped` yoki `failed` kelgan bo‘lsa kerak.

```bash
curl -X POST https://<server>/api/integration/employees/12345678901234/sync -H "Authorization: Bearer $TOKEN"
```

```json
{"ok": true,
 "employee": {"id": 1501, "jshshir": "12345678901234", "fish": "Karimov Ali Valiyevich",
              "last_name": "Karimov", "first_name": "Ali", "middle_name": "Valiyevich", "gender": 1,
              "position": "Muhandis", "department_id": 13, "group_id": null,
              "valid_from": "2026-12-22 00:00:00", "valid_to": "2027-12-31 23:59:59"},
 "terminals": [{"id": 7, "name": "Kirish 1", "status": "success", "message": "OK"},
               {"id": 8, "name": "Chiqish 1", "status": "success", "message": "OK"}]}
```

`ok: true` — so‘rov bajarildi degani. Terminalga yozilgan-yozilmaganini `terminals[].status` dan biling.

**ERP integratsiyasi yoqilgan bo‘lsa:** ERP faolsizlantirgan xodim terminalga yuborilmaydi. 7.1 uni o‘tkazib
yuboradi, 7.2 esa **409** `EMPLOYEE_INACTIVE` qaytaradi.

## 8. Boshidan oxirigacha ulanish

1. **Token oling** — [3](#3-kirish-token).
2. **Toifani tanlang** — `GET /api/categories`.
3. **Terminalni qo‘shing** — `POST /api/devices`. `connection.status` `success` bo‘lsa 5-qadamga o‘ting.
4. **Ulanmasa** — sababini `connection.code` dan ko‘ring, `PATCH /api/devices/{id}` bilan tuzating, `connect` bilan qayta
   tekshiring.
5. **Mavjud xodimlarni yuboring** — `POST /api/devices/{id}/sync`, `done: true` bo‘lguncha. Bo‘limda hali xodim yo‘q bo‘lsa
   darhol `done: true` qaytadi.
6. **Yangi xodimlarni qo‘shing** — `POST /api/integration/employees`. Hamma terminalda `success` ekanini tekshiring.
7. **Kundalik ish** — o‘zgarishda `PATCH`, muddat tugaganda `extend`, ketganda `DELETE`.
8. **Oflayn qolganlar** — `skipped` va `failed` larni o‘zingizda saqlang. `GET /api/devices` da terminal yana
   `is_online: true` bo‘lgach, o‘sha xodimlarga `POST …/{jshshir}/sync` yuboring.
9. **Davomat** (ERP uchun) — serverda yoqiladi va shundan keyin o‘zi boradi: [11.4](#114-yoqish-va-tekshirish).

Shu ketma-ketlik skriptda (`bash`, `curl`, `jq`):

```bash
#!/usr/bin/env bash
set -euo pipefail

SERVER="https://<server>"
EMAIL="integratsiya@example.uz"

# Parollar skriptda turmasin: muhit o‘zgaruvchisidan olinadi (API_PAROL, TERMINAL_PAROL).
TOKEN=$(jq -n --arg e "$EMAIL" --arg p "$API_PAROL" '{email: $e, password: $p}' \
  | curl -sf -H "Content-Type: application/json" -d @- "$SERVER/api/auth/token" | jq -r .token)

# api METOD YO‘L [JSON] — HTTP xatosida ham javob tanasini chiqaradi.
api() {
  curl -s --max-time 120 -X "$1" "$SERVER$2" -H "Authorization: Bearer $TOKEN" \
    -H "Content-Type: application/json" ${3:+-d "$3"}
}

# 1. Terminalni qo‘shish.
TOIFA=$(api GET /api/categories | jq '.categories[0].id')
YANGI=$(jq -n --argjson t "$TOIFA" --arg p "$TERMINAL_PAROL" \
  '{name: "Kirish 1", category_id: $t, ip: "192.168.10.21", login: "admin", password: $p, type: "entry"}')
JAVOB=$(api POST /api/devices "$YANGI")
QURILMA=$(jq '.device.id // empty' <<<"$JAVOB")
[ -n "$QURILMA" ] || { echo "Qurilma qo‘shilmadi: $JAVOB"; exit 1; }

# 2. Ulanganini tekshirish.
JAVOB=$(api POST "/api/devices/$QURILMA/connect")
[ "$(jq .ok <<<"$JAVOB")" = "true" ] || { echo "Ulanmadi: $(jq -r .error.code <<<"$JAVOB")"; exit 1; }

# 3. Mavjud xodimlarni bo‘laklab yuborish.
AFTER=0
while :; do
  JAVOB=$(api POST "/api/devices/$QURILMA/sync" "{\"after\": $AFTER}")
  jq -c '{success, failed, skipped, remaining, problems}' <<<"$JAVOB"
  [ "$(jq .ok <<<"$JAVOB")" = "true" ] || { echo "To‘xtadi: $(jq -r .error.code <<<"$JAVOB")"; exit 1; }
  [ "$(jq .done <<<"$JAVOB")" = "true" ] && break
  AFTER=$(jq .next_after <<<"$JAVOB")
done
```

## 9. Xato kodlari

| HTTP | `error.code` | Qachon | Nima qilish kerak |
|---|---|---|---|
| 401 | `UNAUTHORIZED` | token yo‘q, noto‘g‘ri yoki muddati tugagan; email yoki parol xato | yangi token oling |
| 403 | `FORBIDDEN` | rolda kerakli ruxsat yo‘q (`Integratsiya API` yoki `Qurilmalar API`, nomi `message` da) | administrator rolga ruxsat bersin |
| 403 | `NO_DEPARTMENT` | foydalanuvchiga bo‘lim biriktirilmagan | administrator bo‘lim tanlasin |
| 403 | `SUPER_ADMIN` | super-admin bilan yozishga urinilgan | alohida, bo‘limli foydalanuvchi oching |
| 403 | `NOT_OWNER` | terminal sizga biriktirilgan, lekin uni siz qo‘shmagansiz | uni panelda egasi yoki administrator o‘zgartiradi |
| 403 | `OTHER_DEPARTMENT` | ro‘yxatda boshqa bo‘lim yoki uning guruhi so‘ralgan | o‘z bo‘limingizni so‘rang |
| 404 | `NOT_FOUND` | xodim yoki terminal yo‘q, yoxud sizniki emas | id yoki JSHSHIR ni tekshiring |
| 409 | `EMPLOYEE_INACTIVE` | xodimni ERP o‘chirgan, terminalga yuborilmaydi | `DELETE` va `POST` bilan qayta qo‘shing ([11.1](#111-xodimlarni-faqat-api-yuritadi)) |
| 422 | — (`message`, `errors`) | maydon noto‘g‘ri yoki yetishmaydi; JSHSHIR yoki IP + port band | `errors` dagi maydonni tuzating |
| 429 | `TOO_MANY_ATTEMPTS` | ko‘p xato parol | `Retry-After` soniya kuting |
| 502 | `TERMINAL_OFFLINE` | terminal javob bermadi | terminal yongach qayta yuboring |
| 502 | `TERMINAL_UNAUTHORIZED` | terminal login yoki parolni qabul qilmadi | `PATCH /api/devices/{id}` bilan tuzating |
| 502 | `TERMINAL_ERROR` | terminal rad etdi yoki kutilmagan javob berdi | `message` ni ko‘ring, keyinroq qayta yuboring |
| 503 | `NOT_CONFIGURED` | serverda API uchun ish jadvali sozlanmagan (faqat xodim qo‘shishda) | administrator `INTEGRATION_API_SCHEDULE_ID` ni sozlasin |

Biocontrol’dan emas, veb-serverdan keladiganlari (JSON bo‘lmasligi mumkin): **413** — so‘rov juda katta (rasm), **504** —
veb-server javobni kutmadi. 504 da ish davom etgan bo‘lishi mumkin: natijani `GET` bilan tekshiring.

## 10. Serverga chiqarish

Har bir o‘rnatmada alohida:

1. Kodni yangilang, keyin `php artisan migrate --force` — `Qurilmalar API` ruxsati yaratiladi. U avtomatik faqat
   super-admin’ga beriladi; tashqi tizim roliga [2-bo‘lim](#2-panelda-tayyorgarlik) bo‘yicha qo‘lda belgilanadi.
2. `php artisan config:cache` va `php artisan route:cache` (kesh ishlatilsa).
3. `.env` da `INTEGRATION_API_SCHEDULE_ID` borligini tekshiring. ERP ulansa, `ERP_SYNC_EMPLOYEES=false` ham bo‘lsin
   ([11.1](#111-xodimlarni-faqat-api-yuritadi)).
4. Cron’da `schedule:run` har daqiqa ishlasin: terminallar holati va o‘tishlar shu orqali o‘qiladi.
5. nginx: `client_max_body_size 2m;` (rasm uchun) va terminal ko‘p bo‘lsa `fastcgi_read_timeout 180s;`.
6. API faqat HTTPS orqali yoki ichki tarmoqda ochilsin: token va parol so‘rovda ochiq ketadi.

**Sinash.** Yozadigan so‘rovlar **haqiqiy terminalga** ta’sir qiladi. Avval faqat o‘qiydiganlardan boshlang
(`/api/categories`, `/api/devices`, `/api/integration/employees`), keyin `connect`, so‘ng bitta sinov xodimi. Brauzerda
sinash uchun `/docs/api` sahifasi bor (serverda faqat `APP_ENV=local` da ochiladi).

**Jurnal.** Har bir qo‘shish, tahrir, sinxronlash va o‘chirish serverdagi `storage/logs/laravel.log` ga yoziladi: kim
(`user_id`), qaysi qurilma yoki xodim (`device_id`, `employee_id`) va natijasi. Terminal paroli va rasm yozilmaydi.

**Kod.** `App\Http\Controllers\Api\DeviceController` → `App\Services\IntegrationDeviceService` (qurilmalar),
`IntegrationEmployeeController` → `IntegrationEmployeeService` (xodimlar). Shu hujjatdagi ketma-ketlikni boshidan oxirigacha
`tests/Feature/Api/ExternalIntegrationScenarioTest.php` sinaydi (soxta terminal bilan).

## 11. ERP ulanganda

Biocontrol bilan ERP orasida ikki yo‘nalish bor, kalitlari alohida:

| Yo‘nalish | Nima yuradi | Kirish |
|---|---|---|
| ERP → Biocontrol | terminallar, xodimlar (rasmi bilan), sinxronlash — 2–9-bo‘limlar | [token](#3-kirish-token) |
| Biocontrol → ERP | [terminallar ro‘yxati](#112-terminallar-royxati-erp-ga) va [davomat](#113-davomat-erp-ga) | ERP bergan shlyuz kaliti (`ERP_ATT_KEY`) |

### 11.1. Xodimlarni faqat API yuritadi

Qaror (2026-12-22): xodimlarni ERP shu API orqali yuritadi, Biocontrol ro‘yxatni ERP dan o‘zi o‘qimaydi. Serverdagi `.env` da
`ERP_SYNC_EMPLOYEES=false` bo‘lsin (to‘liq sozlama — [11.4](#114-yoqish-va-tekshirish)). Terminallar ro‘yxati va davomat ERP ga
borishda davom etadi.

**ERP tomonida shart bo‘ladigan ishlar:**

- **Ishdan ketgan xodimni ERP o‘zi o‘chiradi** — [`DELETE`](#67-xodimni-ochirish). Biocontrol buni boshqa yo‘l bilan
  bilmaydi: so‘rov kelmasa, xodim muddati (`valid_to`) tugaguncha eshikdan o‘taveradi.
- **Bajarilmagan so‘rov qayta yuboriladi.** Terminal oflayn bo‘lsa `DELETE` **502** qaytaradi va xodim o‘chmaydi. ERP bunday
  so‘rovni eslab qolib, **200** kelguncha takrorlasin (oldingi so‘rov bajarilib, javobi yo‘qolgan bo‘lsa **404** keladi).
  `POST` va `PATCH` da `ok: true` kelsa ham `terminals[].status` ni ko‘ring: yozilmagani
  [`sync`](#72-bitta-xodimni-hamma-terminallarga) bilan qayta yuboriladi.
- **Boshlashdan oldin solishtiring.** Biocontrol’da xodimlar allaqachon bor. [Ro‘yxatni](#63-xodimlar-royxati) o‘qib,
  JSHSHIR bo‘yicha taqqoslang: borini `PATCH`, yo‘g‘ini `POST` qiling. Boriga `POST` yuborilsa **422** qaytadi. Shu
  solishtirishni keyin ham vaqti-vaqti bilan, masalan kuniga bir marta takrorlash foydali.
- **Boshqa bo‘lim xodimi ko‘rinmaydi.** API foydalanuvchisi faqat o‘z bo‘limi bilan ishlaydi: boshqa bo‘limdagi xodim
  ro‘yxatda chiqmaydi, `GET` da **404**, `POST` da **422** beradi. Uni panelda super-admin ko‘chiradi.

**`ERP_SYNC_EMPLOYEES=true` bo‘lib qolsa** ikki yo‘l bir-birining ishini buzadi:

- API orqali o‘chirilgan xodim ERP ro‘yxatida turgan bo‘lsa, Biocontrol’da **yana paydo bo‘ladi**: rasmsiz va terminalsiz.
- API orqali yozilgan ism va lavozim ERP ro‘yxatidagisiga almashadi.
- Ro‘yxatdan chiqqan xodim faolsizlanadi, API uni terminalga yubormaydi: **409** `EMPLOYEE_INACTIVE`. Sozlama keyin
  o‘chirilsa ham u o‘zi tiklanmaydi: `DELETE` qilib, `POST` bilan qayta qo‘shing.

### 11.2. Terminallar ro‘yxati ERP ga

Terminal nomi, IP si, turi yoki toifasi o‘zgarsa yoki u o‘chirilsa (API dan ham, paneldan ham), bir daqiqa ichida ERP ga
yuboriladi. Yangi terminal ERP da tashkilotning xodimi undan **birinchi o‘tgach** paydo bo‘ladi: kalit bitta tashkilotniki,
boshqa tashkilotlarning terminallari unga yuborilmaydi. Kaliti — terminal **IP si**:

```
PUT {ERP_ATT_URL}/ext/att/v1/devices/192.168.10.21
Authorization: Bearer <ERP_ATT_KEY>
```

```json
{"name": "Kirish 1", "kind": "FACE_TERMINAL", "direction": "IN", "status": "ACTIVE", "location": "Bosh kirish"}
```

| Maydon | Qiymat |
|---|---|
| `direction` | `entry` → `IN`, `exit` → `OUT`, `both` → `BOTH` |
| `status` | `ACTIVE`; terminal o‘chirilsa yoki IP si o‘zgarsa, eski IP uchun `DISABLED` |
| `location` | qurilma toifasining nomi (bo‘lsa) |

ERP dan **200** yoki **201** kutiladi. ERP tomonida shuni hisobga oling:

- terminalni IP bo‘yicha taniydigan qiling, aks holda bitta terminal ERP da ikki marta ko‘rinishi mumkin;
- shu `PUT` ga javoban yana `PATCH /api/devices/{id}` yubormang. Qiymatlar o‘zgarmagan bo‘lsa Biocontrol uni ERP ga qayta
  yubormaydi, lekin har xil qiymat ikki tizimni bir-biriga qayta-qayta yozdirib qo‘yadi;
- bitta IP ortida bir nechta terminal bo‘lsa (NAT), ERP da ular bitta qurilma bo‘ladi.

### 11.3. Davomat ERP ga

Yuz bilan har bir o‘tish ERP ga yuboriladi. ERP hech narsa so‘ramaydi, faqat qabul qiladi:

```
POST {ERP_ATT_URL}/ext/att/v1/events
Authorization: Bearer <ERP_ATT_KEY>
```

```json
{"deviceExternalId": "192.168.10.21",
 "events": [
   {"externalEventId": "9001", "personCode": "12345678901234", "occurredAt": "2026-12-22T08:55:00+05:00", "direction": "IN"},
   {"externalEventId": "9002", "personCode": "12345678901234", "occurredAt": "2026-12-22T08:56:00+05:00", "direction": "IN"}]}
```

| Maydon | Izoh |
|---|---|
| `deviceExternalId` | terminal IP si, [11.2](#112-terminallar-royxati-erp-ga) dagi kalitning o‘zi |
| `externalEventId` | o‘tishning Biocontrol’dagi raqami, takrorni shu bilan taniysiz |
| `personCode` | xodimning JSHSHIR i |
| `occurredAt` | o‘tish vaqti, Toshkent vaqti (`+05:00`) |
| `direction` | `IN` — kirish, `OUT` — chiqish. Turi `both` bo‘lgan terminalda bu maydon **kelmaydi**, yo‘nalishni ERP aniqlaydi |

ERP dan **207** (yoki **200**) va har bir o‘tish uchun natija kutiladi, `index` — so‘rovdagi tartibi, 0 dan:

```json
{"payload": {"items": [
  {"index": 0, "externalEventId": "9001", "status": "accepted"},
  {"index": 1, "externalEventId": "9002", "status": "duplicate"}]}}
```

- `accepted`, `duplicate`, `rejected` — uchalasida ham o‘tish qayta yuborilmaydi. `rejected` ga `code` qo‘shilsa, u jurnalga
  yoziladi. Javobda yo‘q o‘tish keyingi safar yana yuboriladi, shuning uchun **har biriga** natija qaytaring.
- Bitta so‘rovda bitta terminalning ko‘pi bilan 500 ta o‘tishi bo‘ladi.
- Faqat **bitta bo‘lim** (`ERP_ATT_DEPARTMENT_ID`) xodimlariniki yuboriladi, API orqali qo‘shilgani ham, paneldan
  qo‘shilgani ham. Boshqa bo‘limlarniki va terminaldagi begona odamlarniki yuborilmaydi.
- Birinchi yoqilganda oxirgi 45 kundagi o‘tishlar ham boradi. Undan eskisi yuborilmaydi.

**ERP xato qaytarsa:**

| Javob | Biocontrol nima qiladi |
|---|---|
| `401`, `429`, `5xx`, aloqa yo‘q | to‘xtaydi va 1, 2, 4, 8, 16, 30 daqiqadan keyin qayta urinadi (`429` da `Retry-After` bo‘yicha). O‘tishlar 45 kungacha saqlanib turadi |
| `403`, `422` | shu terminalni o‘tkazib yuboradi, keyingi daqiqada qayta urinadi. Odatda terminal ERP da yo‘q yoki o‘chirilgan bo‘ladi |

### 11.4. Yoqish va tekshirish

1. **ERP da** kadrlar mas’uli shlyuz kalitini yaratadi: `POST /api/v1/att/gateway-keys`. Kalit bir marta ko‘rsatiladi.
2. **Biocontrol serverida** `.env`:

   ```dotenv
   ERP_ATT_ENABLED=true
   ERP_ATT_URL=https://erp.example.uz
   ERP_ATT_KEY=erpk_...
   ERP_ATT_DEPARTMENT_ID=2
   ERP_ATT_TIMEOUT=15
   ERP_SYNC_DEVICES=true
   ERP_SYNC_EMPLOYEES=false
   ```

   `ERP_ATT_DEPARTMENT_ID` — shu kalit egasi bo‘lgan tashkilotning Biocontrol’dagi bo‘lim id si. Bo‘sh bo‘lsa hech narsa
   yuborilmaydi. `ERP_ATT_URL` oxirida `/ext/att/v1` yozilmaydi. ERP tomoni tayyor bo‘lmaguncha `ERP_ATT_ENABLED=false` tursin.

   Serverda Biocontrol’ning ikkita o‘rnatmasi bo‘lib, ular **bitta terminaldan** foydalansa, `ERP_ATT_ENABLED=true` faqat
   **bittasida** bo‘lsin. Aks holda bir o‘tish ERP ga ikki marta, har xil `externalEventId` bilan boradi.
3. `php artisan migrate --force`, keyin `php artisan config:cache`. Cron’da `schedule:run` har daqiqa ishlab tursin.
4. Qo‘lda sinash (haqiqiy ERP ga yuboradi). Avval terminallar, keyin davomat:

   ```bash
   php artisan erp:sync-devices --force
   php artisan erp:push-attendance --force
   ```

5. Natijasi: `storage/logs/laravel.log` da `ERP qurilma:` va `ERP davomat:` yozuvlari, bazada esa:

   ```sql
   SELECT external_id, synced_at, last_error FROM erp_device_syncs;
   SELECT erp_status, COUNT(*) FROM access_controller_events
   WHERE major_event_type = 5 AND sub_event_type = 75 GROUP BY erp_status;
   ```

   `erp_status` `NULL` — hali yuborilmagan. Kalit va JSHSHIR jurnalga yozilmaydi.

Ichki tafsilotlar (dasturchi uchun): [erp-attendance.md](erp-attendance.md). ERP va API birga ishlashini
`tests/Feature/Api/ErpApiCoexistenceTest.php` sinaydi (soxta ERP va terminal bilan).
