# Qurilma boshqaruvi va sinxronlash API’si (dizayn)

Holati: tasdiqlangan (“Ha, boshla”, 2026-12-22).

## Maqsad

Foydalanuvchi so‘rovi (2026-12-22): tashqi tizim Biocontrol bilan **to‘liq** ishlasin: Face ID qurilmani qo‘shsin,
ulasin (tekshirsin), o‘chirsin; xodimlarni yuritib, terminallarga sinxronlasin. Hammasi bitta MD hujjatda yozilsin.

Xodim qo‘shish, tahrirlash, muddat uzaytirish va o‘chirish allaqachon bor ([integration-api.md](../../integration-api.md)),
qayta yozilmaydi. Yetishmaydigani: qurilma yozish yo‘llari, kategoriyalar ro‘yxati va sinxronlash.

**Maqsad emas:** eshik ochish, qayta yuklash, terminalni tozalash, kirish-chiqish hisobotlari, webhook sozlash.

## Qarorlar (foydalanuvchi tasdiqlagan)

1. Qurilma yozish uchun alohida ruxsat: **“Qurilmalar API”**. Ro‘yxatdagi terminal IP’sidan kelgan kirish-chiqishga
   tizim ishonadi (`webhook_trust_device_ip`), shuning uchun bu huquq hozirgi integratsiya foydalanuvchilariga o‘tmaydi.
2. “Ulash” **faqat tekshiradi**. Terminaldagi yagona event manzili (HTTP Listening, 1-o‘rin) yozilmaydi: terminallar
   boshqa tizimlar bilan umumiy. Kirish-chiqishlarni server o‘zi o‘qiydi (`devices:pull-events`).
3. O‘chirishda odamlarni terminaldan olib tashlash — so‘rovdagi alohida tanlov (`remove_employees=1`), tashqi tizim har
   safar o‘zi belgilaydi. Berilmasa odamlar terminalda qoladi (panelda ham shunday): serverdagi ikkita o‘rnatma bitta
   terminaldan foydalanayotgan bo‘lishi mumkin, bu tekshirilmagan. Tanlansa, terminal javob bermaganda qurilma qoladi.
   Faqat API foydalanuvchisi **o‘zi qo‘shgan** qurilma o‘chadi. (Birinchi taklif teskarisi edi: sukutda olib tashlash va
   `force`; foydalanuvchi shu o‘zgarish bilan tasdiqladi.)

Ulanadigan tizim — ERP (foydalanuvchi 2026-12-22 da aytdi). API umumiy holida qoldi. Biocontrol xodimlarni ERP dan o‘zi ham
olishi mumkin (`erp:sync-employees`), ikkalasi birga ishlasa to‘qnashadi. Foydalanuvchi qarori: xodimlarni **faqat API**
yuritadi, `ERP_SYNC_EMPLOYEES` sukutda `false`. Hujjatning 11-bo‘limi, `ErpApiCoexistenceTest`.

## Yondashuvlar

| Yondashuv | Tanlov |
|---|---|
| **A.** Mavjud integratsiya API’sini kengaytirish: shu kirish, shu javob shakli, uzoq ishlar 20 soniyalik bo‘laklarda | **Tanlandi** |
| **B.** Alohida `/api/v2` va o‘z kaliti. Bir tizim ikki xil kirish bilan ishlaydi, scope va token kodi takrorlanadi | Yo‘q |
| **C.** Fon vazifasi (queue) va holat so‘rovi. Serverda queue worker yo‘q, vazifa bajarilmay qolardi | Yo‘q |

## Endpointlar

| So‘rov | Ruxsat | Kimniki |
|---|---|---|
| `GET /api/categories` | Integratsiya API (super-admin ham) | hammasi |
| `POST /api/devices` | Qurilmalar API | egasi — API foydalanuvchisi |
| `PATCH /api/devices/{id}` | Qurilmalar API | faqat o‘zi qo‘shgan |
| `POST /api/devices/{id}/connect` | Qurilmalar API | o‘ziniki va biriktirilgan |
| `DELETE /api/devices/{id}` (`?remove_employees=1`) | Qurilmalar API | faqat o‘zi qo‘shgan |
| `POST /api/devices/{id}/sync` | Integratsiya API | o‘ziniki va biriktirilgan |
| `POST /api/integration/employees/{jshshir}/sync` | Integratsiya API | o‘z bo‘limi xodimi |

Yozish yo‘llari super-admin’ga yopiq (403 `SUPER_ADMIN`), bo‘limsizga ham (403 `NO_DEPARTMENT`). Ko‘rinmaydigan qurilma
404, ko‘rinadigan lekin o‘zi qo‘shmagani (PATCH, DELETE) 403 `NOT_OWNER`.

**Maydonlar:** `name`, `category_id`, `ip` (faqat IPv4; loopback, link-local, 0.x va multicast rad etiladi), `port`
(sukut 80), `use_https` (sukut false), `login`, `password`, `type` (`entry` / `exit` / `both`). Javob maydonlari
`GET /api/devices` niki bilan bir xil: port, login va parol chiqmaydi.

**Takror:** bir xil IP + port tizimda (boshqa foydalanuvchiniki ham) bo‘lsa 422 `errors.ip`. NAT ortida bir IP’da bir nechta
terminal turishi mumkin, shuning uchun faqat IP emas. Bir vaqtda kelgan ikki so‘rov `Cache::lock` bilan ajratiladi.

**Tekshiruv natijasi** (`connection`): `status` = `success` / `failed`, `code` = `null` / `TERMINAL_OFFLINE` /
`TERMINAL_UNAUTHORIZED` / `TERMINAL_ERROR`, `message` manzilsiz. Faqat **berilgan** port va protokol sinaladi: boshqa
portlarni qidirish parol noto‘g‘ri bo‘lganda terminal hisobini tezroq bloklaydi va takror qurilma yaratishi mumkin.
Qo‘shish va tahrirlashda natija javob ichida keladi (qurilma baribir saqlanadi); `connect` da xato 502.

**Tahrirlash:** IP, port, HTTPS, login yoki parol o‘zgarsa eski onlayn holati bekor bo‘ladi va aloqa qayta tekshiriladi.
Boshqa maydonlarda terminalga murojaat yo‘q, `connection: null`.

**O‘chirish:** sukutda terminalga murojaat yo‘q, `remaining` terminalda qolganlar sonini aytadi. `remove_employees=1` da
avval odamlar olinadi: odamlar = `device_employee` bog‘lanishlari (hamma bo‘lim, terminaldan tortib olinganlari ham) va
`device_removals` dagi kutilayotganlar. Boshqa tizim yozgan, bizda yo‘q odamlarga tegilmaydi. 20 soniyada tugamasa 202 va
`done: false`. Terminal rad etsa yoki javob bermasa 502, qurilma qoladi.

**Qurilmani sinxronlash:** foydalanuvchi bo‘limining muddati tugamagan va ERP o‘chirmagan xodimlari `id` tartibida
yuboriladi. 20 soniyada tugamasa `done: false` va `next_after`; mijoz `after` bilan davom etadi. Terminal o‘rtada
o‘chib qolsa 502 va `next_after` — o‘sha joydan davom etiladi. Yuborilmaganlar ro‘yxatida faqat `employee_id` va sabab.

**Bitta xodimni sinxronlash:** `PUT` dagi terminal natijalari bilan bir xil. ERP o‘chirgan xodim 409 `EMPLOYEE_INACTIVE`:
keyingi ERP sinxroni uni baribir olib tashlardi.

**ERP:** qurilma qo‘shilishi va o‘chirilishi `Device` model hodisalari orqali `erp_device_syncs` ga hozirgidek tushadi.

**Jurnal:** har yozish amali `user_id` va `device_id` bilan yoziladi; parol, login, JSHSHIR va ism yozilmaydi.
