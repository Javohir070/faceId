# ERP integratsiyasi: qurilmalar, xodimlar, o'tishlar

faceId ERP'ning INT-12 davomat API'si bilan uch yo'nalishda ishlaydi. Hammasi bitta **tashkilot shlyuz kaliti** (`ATT_GATEWAY`, qiymati `erpk_...`) bilan ishlaydi. To'liq kontrakt ERP repozitoriyasida: `FACEID_ERP_ulanish.md`, API-ATT-010, 017, 018.

```
faceId qurilmalari     → PUT {ERP_ATT_URL}/ext/att/v1/devices/{ip}   (erp:sync-devices, har daqiqa)
ERP xodimlari          → GET {ERP_ATT_URL}/ext/att/v1/employees      (erp:sync-employees, har 10 daqiqa)
yuz bilan o'tishlar    → POST {ERP_ATT_URL}/ext/att/v1/events        (erp:push-attendance, har daqiqa)
```

Kalit (`ERP_ATT_KEY`) faqat `Authorization: Bearer` sarlavhasiga yoziladi. U ham, PINFL ham logga yozilmaydi. Loglarda faqat HTTP status, ERP xato kodi, IP va son ko'rinadi. Hikvision loglarida JSHSHIR niqoblanadi, faqat oxirgi 4 belgisi qoladi.

## Qaysi tashkilot (`ERP_ATT_DEPARTMENT_ID`)

Shlyuz kaliti ERP'da bitta tashkilotniki, terminallar esa bir nechta tashkilotga umumiy. Shuning uchun o'tishlar va terminallar faqat **bitta bo'limdan** yuboriladi. Uning id'si `ERP_ATT_DEPARTMENT_ID` da turadi va kalit egasi bo'lgan tashkilotga mos bo'lishi kerak.

- Sozlama bo'sh bo'lsa, o'tishlar ham, terminallar ham yuborilmaydi. ERP begona xodimning o'tishini "bog'lanmagan" deb qabul qiladi va u o'z tashkilotiga qayta ketmaydi.
- Boshqa bo'limlarning o'tishlari belgilanmay qoladi. Bo'lim keyin ulansa, oxirgi 45 kundagisi ketadi.
- Bir nechta tashkilotni birga ulash hali yo'q: [dizayn](superpowers/specs/2026-12-24-erp-tashkilotlar-davomati-design.md).

## Qurilmalar (`erp:sync-devices`)

`externalDeviceId` sifatida terminal IP'si (`devices.ip_address`) ishlatiladi. Hodisalarda ham `deviceExternalId` sifatida shu IP ketadi.

- Qurilma yaratilganda, nomi, IP'si, turi yoki toifasi o'zgarganda yoki qurilma o'chirilganda `erp_device_syncs` jadvaliga belgi qo'yiladi (`Device` modeli hodisalari). Buyruq belgilangan qurilmalarni har daqiqa yuboradi. Ping yoki holat o'zgarishi qayta yuborishga sabab bo'lmaydi.
- Faqat `ERP_ATT_DEPARTMENT_ID` bo'limi xodimi oxirgi 45 kunda o'tgan terminal yuboriladi. Yangi terminal ERP'da birinchi o'tishdan keyin paydo bo'ladi, boshqa tashkilotlarniki ko'rinmaydi.
- Birinchi ishga tushishda shunday terminallarning hammasi bir marta yuboriladi.
- Bitta IP ortida bir nechta terminal bo'lsa (NAT), ERP'da ular bitta qurilma bo'ladi. Nomlar ` / ` bilan qo'shiladi.

| ERP maydoni | Qiymat |
|---|---|
| `name` | qurilma nomi |
| `kind` | `FACE_TERMINAL` |
| `direction` | Kirish → `IN`, Chiqish → `OUT`, "Kirish va chiqish" yoki turlar aralash → `BOTH` |
| `location` | qurilma toifasi nomi (bo'lsa) |
| `status` | `ACTIVE`. IP'da qurilma qolmasa, ya'ni qurilma o'chirilgan yoki IP o'zgargan bo'lsa → `DISABLED` |

Javoblar:
- `200`/`201` bo'lsa, qurilma yuborilgan deb belgilanadi.
- `422` va boshqa 4xx bo'lsa, faqat shu qurilma keyinroq qayta yuboriladi. Kutish 1, 2, 4 … daqiqa, eng ko'pi 1 kun. Xato kodi `erp_device_syncs.last_error` da saqlanadi.
- `401`/`403` bo'lsa, kalit shlyuz kaliti emas. `429`, `5xx` yoki tarmoq xatosida ham yo'nalish to'xtaydi (pastda "Qayta urinish" bo'limiga qarang).

## Xodimlar (`erp:sync-employees`)

ERP ro'yxati `GET /ext/att/v1/employees?page=N&size=500` orqali ketma-ket o'qiladi, javob `payload.items` ichida keladi. Sinxronlash har `ERP_SYNC_EMPLOYEES_INTERVAL` daqiqada bir marta bo'ladi. Scheduler buyruqni har daqiqa chaqiradi, oraliq vaqti kelmagan bo'lsa buyruq hech narsa qilmaydi. ERP bu ro'yxat uchun daqiqasiga 10 tagacha so'rov qabul qiladi. Shuning uchun 9-sahifadan keyin har so'rovdan oldin 7 soniya kutiladi.

| ERP | faceId |
|---|---|
| `pinfl` (14 raqam) | `employees.card` (JSHSHIR, terminaldagi `employeeNo`) |
| `personId` | `employees.erp_person_id` |
| `fullName` | `name`, `last_name`, `first_name`, `middle_name` |
| `positions[]` | `position` (vergul bilan) |
| `departments[]` | Nomi faceId guruhi nomiga mos kelsa (katta-kichik harf farqsiz), o'sha guruh tanlanadi |

- **Mavjud xodim** JSHSHIR bo'yicha topiladi. Uning ismi va lavozimi yangilanadi. Guruh faqat xodimning o'z bo'limida bo'lsa o'zgaradi.
- **Yangi xodim** uchun bo'lim `ERP_SYNC_DEPARTMENT_ID` dan olinadi, mos guruh bo'lsa guruhning bo'limidan. Ish jadvali `ERP_SYNC_SCHEDULE_ID` dan olinadi. Muddati bugundan boshlanib, 10 yil amal qiladi. Ikkala sozlama bo'sh bo'lsa, yangi xodim yaratilmaydi, faqat mavjudlari yangilanadi.
- `pinfl` `null` bo'lgan xodim o'tkazib yuboriladi. Logga faqat ularning soni yoziladi.
- Yuz rasmi ERP'da yo'q va unga tegilmaydi: yuz terminalda olinadi.
- Yangi xodim terminalga o'zi yozilmaydi: buning uchun Sinxronizatsiya ishlatiladi.

**Bu yo'nalish o'chiq turadi** (qaror, 2026-12-22): xodimlarni ERP API orqali o'zi yozadi ([tashqi-tizim-integratsiyasi.md](tashqi-tizim-integratsiyasi.md#11-erp-ulanganda)), shuning uchun `ERP_SYNC_EMPLOYEES=false`. Yoqilsa, API orqali o'chirilgan xodim ro'yxatdan qayta yaratiladi, ismi va lavozimi bosib yoziladi. Qurilmalar va o'tishlar yo'nalishi yoqilganicha qoladi.

**Ro'yxatda yo'q xodim.** ERP'dan kelgan (`erp_person_id` bor), lekin ro'yxatda endi yo'q xodim o'chirilmaydi, deaktiv qilinadi:
- `erp_deactivated_at` yoziladi, amal qilish muddati shu daqiqada tugaydi.
- `ERP_SYNC_REMOVE_FROM_DEVICES=true` bo'lsa, xodim yozilgan **onlayn** terminallardan olib tashlanadi (`EmployeeSyncService::removeFromLinkedDevices`). Olinmagan terminallar keyingi sinxronlashda qayta uriniladi.
- Operator deaktiv xodimni Sinxronizatsiya orqali terminalga qayta yozsa, keyingi sinxronlash uni yana olib tashlaydi.
- Xodim ERP ro'yxatiga qaytsa, `erp_deactivated_at` tozalanadi va muddati yana 10 yilga uzaytiriladi.

Ommaviy xatodan himoya. Quyidagi hollarda bu safar hech kim deaktiv qilinmaydi:
- biror sahifa olinmasa;
- sahifalar orasida `totalElements` o'zgarsa;
- ro'yxat bo'sh kelsa;
- faol ERP xodimlarining yarmidan ko'pi (kamida 3 tadan ko'pi) birdan yo'qolsa. Bu holat logga `error` sifatida yoziladi.

## O'tishlar (`erp:push-attendance`)

`access_controller_events` dan quyidagilar olinadi:
- hali yuborilmagan (`erp_sent_at IS NULL`);
- yuz bilan o'tish (`5/75`);
- oxirgi 45 kun ichida;
- `employee_no` 14 belgili va tizimdagi xodimning JSHSHIR'i.

Terminal boshqa tizimlar bilan umumiy, shuning uchun tizimda yo'q raqamlar yuborilmaydi. Hodisalar `device_ip` bo'yicha guruhlanadi, `id` tartibida, bitta so'rovda ko'pi bilan 500 ta.

| ERP | faceId |
|---|---|
| `deviceExternalId` | `device_ip` (qurilmalar bo'limidagi `externalDeviceId`) |
| `externalEventId` | `id` (satr) |
| `personCode` | `employee_no` = xodimning PINFL'i. ERP shlyuz kaliti bilan kelgan hodisada xodimni o'zi bog'laydi |
| `occurredAt` | `event_time`, `HIKVISION_EVENT_TIMEZONE` zonasi bilan RFC 3339 (`2026-12-21T08:55:12+05:00`) |
| `direction` | Kirish → `IN`, Chiqish → `OUT`. "Kirish va chiqish" yoki noma'lum IP uchun yuborilmaydi |

| Javob | Natija |
|---|---|
| `207`, har hodisa `accepted` / `duplicate` / `rejected` | `erp_sent_at` va `erp_status` yoziladi. Uchchala holatda ham hodisa qayta yuborilmaydi. `rejected` hodisa logga kodi bilan yoziladi |
| Javobda hodisa yo'q | Belgilanmaydi, keyingi safar qayta yuboriladi |
| `403`, `422` | Shu qurilma bu safar o'tkazib yuboriladi, boshqalari davom etadi |
| `401`, `429`, `5xx`, tarmoq xatosi | Hech narsa belgilanmaydi, yo'nalish to'xtaydi |

Bitta ishga tushishda ko'pi bilan 50 ta so'rov yuboriladi va 40 soniyadan keyin to'xtatiladi. Birinchi yoqilganda oxirgi 45 kundagi o'tishlar yuboriladi. Xom eventlar shu sabab kamida 45 kun saqlanadi ([hikvision-integration.md](hikvision-integration.md), "Xom eventlar").

## Qayta urinish

ERP javob bermasa yoki `401`, `429`, `5xx` qaytarsa, faqat shu yo'nalish (`events`, `devices` yoki `employees`) to'xtaydi. Kutish 1, 2, 4, 8, 16 va 30 daqiqa. `429` javobida ERP aytgan vaqt (`Retry-After`) kutiladi. Muvaffaqiyatli so'rovdan keyin hisob nolga tushadi. Holat keshda saqlanadi (`erp:backoff:*`). Kutish paytida buyruqlar "kutilmoqda" deb chiqadi. `--force` kutishni (xodimlarda oraliqni ham) chetlab o'tadi.

## Sozlash

1. **ERP'da** HR mas'uli shlyuz kalitini yaratadi: `POST /api/v1/att/gateway-keys`. Kalit qiymati bir marta ko'rsatiladi. Qurilmalarni ERP'da qo'lda yaratish va xodimlarni qo'lda bog'lash kerak emas.
2. **faceId serverida** `.env`:

   ```dotenv
   ERP_ATT_ENABLED=true
   ERP_ATT_URL=https://erp.example.uz   # oxirida /ext/att/v1/... YO'Q
   ERP_ATT_KEY=erpk_...                  # shlyuz kaliti
   ERP_ATT_DEPARTMENT_ID=2               # shu kalit egasi bo'lgan tashkilotning bo'limi (faceId id'si)
   ERP_ATT_TIMEOUT=15
   ERP_SYNC_DEVICES=true
   ERP_SYNC_EMPLOYEES=false              # xodimlarni ERP API orqali yozadi (yuqoridagi izoh)
   ERP_SYNC_EMPLOYEES_INTERVAL=10
   # Quyidagilar faqat ERP_SYNC_EMPLOYEES=true bo'lsa ishlaydi:
   ERP_SYNC_DEPARTMENT_ID=1              # yangi xodimlar bo'limi
   ERP_SYNC_SCHEDULE_ID=1                # yangi xodimlar ish jadvali (umumiy yoki shu bo'limniki)
   ERP_SYNC_REMOVE_FROM_DEVICES=true
   ```

3. `php artisan migrate` va `php artisan config:cache`. Migratsiyalar `access_controller_events.erp_*`, `employees.erp_*` ustunlarini va `erp_device_syncs` jadvalini qo'shadi.
4. Scheduler (`schedule:run` cron'i) ishlayotgan bo'lsin. Uchala buyruq faqat `ERP_ATT_ENABLED=true` bo'lsa ishlaydi. Qurilmalar va xodimlarni `ERP_SYNC_DEVICES` / `ERP_SYNC_EMPLOYEES` bilan alohida o'chirish mumkin.

## Tekshirish

```bash
php artisan erp:sync-devices --force
php artisan erp:sync-employees --force
php artisan erp:push-attendance --force
```

Xato bo'lsa, `storage/logs/laravel.log` da `ERP qurilma:`, `ERP xodimlar:` va `ERP davomat:` yozuvlarini qidiring.

```sql
SELECT external_id, synced_at, last_error FROM erp_device_syncs;
SELECT COUNT(*), COUNT(erp_deactivated_at) FROM employees WHERE erp_person_id IS NOT NULL;
SELECT erp_status, COUNT(*) FROM access_controller_events WHERE major_event_type = 5 AND sub_event_type = 75 GROUP BY erp_status;
```

Belgilangan hodisani qayta yuborish uchun uning `erp_sent_at` va `erp_status` ustunlarini `NULL` qiling: ERP takrorni `duplicate` deb qaytaradi. Qurilmani qayta yuborish uchun `erp_device_syncs.synced_at` ni `NULL` qiling.
