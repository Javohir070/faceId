# ERP'ga davomat: tashkilotlarni belgilash

Sana: 2026-12-24. Holat: keyinga qoldirildi. Foydalanuvchi qarori: "hozir Ilmiy-texnik axborot markazi davomati ketib
tursin, qolgani keyin". Hozircha bitta bo'lim `.env` dagi `ERP_ATT_DEPARTMENT_ID` bilan belgilanadi, bu sahifa qurilganda
sozlama o'rnini jadval egallaydi.

## Maqsad

ERP'da tashkilot ko'p, hammasi ulanadi. Super-admin qaysi tashkilotning davomati ERP'ga borishini paneldan **o'zi
belgilaydi**, har tashkilotning o'tishlari ERP'dagi **o'z tashkilotiga** tushadi.

Hozir `.env` da bitta `ERP_ATT_KEY` bor, `erp:push-attendance` shu kalit bilan hamma bo'lim o'tishlarini yuboradi. ERP
begona xodimning o'tishini "bog'lanmagan" deb qabul qiladi (`accepted`, `unmatched`), Biocontrol esa uni yuborilgan deb
belgilaydi. Natijada boshqa tashkilot davomati noto'g'ri joyga tushadi va qayta yuborilmaydi.

## Nima qilinadi, nima qilinmaydi

Qilinadi:

- "ERP davomati" sahifasi: bo'limlar ro'yxati, har biriga ERP kaliti va yoqish belgisi;
- o'tish xodimning bo'limiga qarab o'sha bo'lim kaliti bilan yuboriladi;
- terminallar har tashkilotda alohida ro'yxatga olinadi.

Qilinmaydi (alohida ish):

- ERP'dan terminal va xodimlarni boshqarish (INT-18) hozircha bitta tashkilotga ishlaydi. Uni ko'p tashkilotli qilish ERP
  reposidagi ish;
- `erp:sync-employees` o'zgarmaydi va o'chiq qoladi (`ERP_SYNC_EMPLOYEES=false`);
- kalitni ERP'da avtomatik yaratish.

Yo'l qo'yib bo'lmaydigan holat: bir tashkilot xodimining o'tishi yoki JSHSHIR'i boshqa tashkilotga ketishi.

## Variantlar

1. **Alohida sahifa, har bo'limga o'z kaliti (tanlandi).** ERP'da o'zgarish kerak emas: shlyuz kaliti allaqachon
   tashkilotga bog'langan, qurilma ham har tashkilotda alohida (`organization_id` + `external_device_id`). Bir kalit
   bloklansa, qolganlari ishlayveradi.
2. **Kalitni bo'lim formasiga qo'shish.** Kod kamroq, lekin bo'limlarni tahrirlay oladigan har kim kalitni almashtira
   oladi va yuborish holati ko'rinmaydi.
3. **Hamma tashkilotga bitta umumiy kalit.** ERP'ni ham o'zgartirish kerak, bitta kalit o'g'irlansa hamma tashkilot
   ochiladi.

## Sahifa

Admin → Sozlamalar → **ERP davomati**. Zaxira nusxalari kabi faqat `role:super-admin`, ruxsat qatori yo'q.

```
Tashkilot (bo'lim)        Kalit        Tekshiruv                    Holat                          Yuborish
Agentlik                  •••• 4f2a    ERP'da 98, shu yerda 95 mos  oxirgi yuborish 14:32, kutmoqda 0   [ yoqilgan ]
Ilmiy-texnik axborot m.   •••• 91bc    ERP'da 40, shu yerda 38 mos  kalit qabul qilinmadi                [ yoqilgan ]
Fond                      —            —                            kutmoqda 1 240                       [ o'chiq ]
```

- **Kalit kiritish** o'ngdagi drawer'da. Saqlangan kalit qayta ko'rsatilmaydi, faqat oxirgi 4 belgisi.
- **Tekshirish** saqlashda o'zi ishlaydi: shu kalit bilan ERP xodimlari ro'yxati o'qiladi va bo'limdagi JSHSHIR'lar bilan
  solishtiriladi. Faqat sonlar saqlanadi, ism va JSHSHIR saqlanmaydi va logga yozilmaydi.
- **Yoqish** faqat tekshiruv o'tgan va kamida bitta xodim mos kelgan bo'lsa mumkin. Mos kelganlar bo'lim xodimlarining
  yarmidan kam bo'lsa, tasdiqlash oynasi chiqadi: kalit boshqa tashkilotniki bo'lishi mumkin.
- Bitta kalitni ikki bo'limga yozib bo'lmaydi.
- `ERP_ATT_ENABLED=false` yoki `ERP_ATT_URL` bo'sh bo'lsa, sahifa tepasida shu haqda ogohlantirish turadi.

## Ma'lumotlar

`erp_connections` (yangi):

| Ustun | Izoh |
|---|---|
| `department_id` | noyob, bo'lim o'chsa qator ham o'chadi |
| `api_key` | `encrypted` cast, `$hidden` |
| `key_last4` | ko'rsatish uchun |
| `is_enabled` | sukutda `false` |
| `erp_count`, `matched_count`, `checked_at` | oxirgi tekshiruv |
| `last_sent_at`, `last_error` | oxirgi natija. Xato faqat HTTP status yoki ERP kodi |

`erp_device_syncs`: `erp_connection_id` qo'shiladi, noyoblik `external_id` dan (`erp_connection_id`, `external_id`) ga
o'tadi. Eski qatorlar migratsiyada o'chiriladi: bu faqat navbat, yangi tartibda o'zi qayta to'ladi.

Kalit bo'lim modelida emas, alohida jadvalda: bo'limlar sahifalarga va API'ga chiqadi, kalit u bilan birga chiqib
ketmasin.

## Yuborish

`erp:push-attendance` (har daqiqa) yoqilgan har bir ulanish uchun:

1. Shu bo'lim xodimlarining yuborilmagan o'tishlarini oladi (`employees.department_id`, `card` = `employee_no`; qolgan
   shartlar hozirgidek: 5/75, 14 raqam, oxirgi 45 kun).
2. Terminal shu tashkilotda hali ro'yxatda bo'lmasa, avval `PUT /devices/{ip}` yuboradi, keyin o'tishlarni.
3. Natijani hozirgidek `erp_sent_at` / `erp_status` ga yozadi.

Qoidalar:

- **Terminal birinchi o'tishda ro'yxatga olinadi.** Shunda umumiy eshik undan o'tadigan har tashkilotda paydo bo'ladi,
  begona terminal esa ko'rinmaydi. Keyingi nom, tur, IP o'zgarishi va o'chirilishini `erp:sync-devices` shu terminal
  ro'yxatda turgan hamma tashkilotga yuboradi.
- **Xatolar alohida.** `ErpBackoff` kanali ulanish bo'yicha: `events:{id}`, `devices:{id}`. Bittasida 401 yoki 429
  bo'lsa, faqat o'sha to'xtaydi.
- **Navbat adolatli.** Vaqt va so'rov chegarasi ulanishlarga bo'linadi, eng uzoq kutgani birinchi. Bitta tashkilotning 45
  kunlik qoldig'i boshqalarni to'xtatib qo'ymaydi.
- **Belgilanmagan bo'lim** o'tishlari yuborilmaydi va belgilanmaydi. Keyin yoqilsa, oxirgi 45 kundagisi ketadi.
- **O'chirilsa** yangi o'tishlar to'xtaydi, ERP'ga ketganlari u yerda qoladi.
- **Bo'limi o'zgargan xodimning** yuborilmagan o'tishlari yangi bo'limiga ketadi.

`ERP_ATT_ENABLED` va `ERP_ATT_URL` umumiy kalit va manzil sifatida `.env` da qoladi. `ERP_ATT_KEY` endi o'tish va
qurilmalarga ishlatilmaydi, faqat o'chiq turgan `erp:sync-employees` uchun qoladi.

## Cheklovlar

- Xodim eidora'da bitta bo'limda turadi (`card` noyob). Ikki tashkilotda ishlaydigan odamning davomati bittasiga boradi.
- Terminal ERP'da IP bo'yicha taniladi. Bir tashkilotga ikki xil tarmoqdagi bir xil IP tushsa, ular bitta qurilma bo'ladi.
- Bir nechta o'rnatma bitta terminalni o'qisa, davomat faqat bittasidan yuborilsin (o'zgarmagan qoida).

## Testlar

- ikki bo'lim, ikki kalit: har o'tish faqat o'z kaliti bilan ketadi; umumiy terminal ikkala tashkilotda ro'yxatga olinadi;
- belgilanmagan yoki o'chirilgan bo'lim o'tishi yuborilmaydi va belgilanmaydi, yoqilgach ketadi;
- birinchi kalit 401 bersa, ikkinchisi yuborishda davom etadi;
- katta qoldiq boshqa ulanishni to'xtatmaydi;
- terminal nomi o'zgarsa yoki o'chirilsa, hamma tegishli tashkilotga boradi;
- sahifani super-admin'dan boshqasi ocholmaydi; kalit javobda, logda va Inertia prop'larida yo'q;
- mos xodim topilmasa yoqib bo'lmaydi; bitta kalit ikki bo'limga yozilmaydi;
- mavjud `PushErpAttendanceCommandTest`, `SyncErpDevicesCommandTest`, `ErpApiCoexistenceTest` yangi tartibga moslanadi.

## Serverga chiqarish

1. `git pull`, `composer install`, `php artisan migrate --force`, `npm run build`, `php artisan optimize`.
2. `.env`: `ERP_ATT_URL=https://erp.ilmiy1.uz`, `ERP_ATT_ENABLED=true`. Hech bir tashkilot belgilanmaguncha hech narsa ketmaydi.
3. ERP'da har tashkilotning HR mas'uli yoki administratori shlyuz kaliti yaratadi, super-admin uni sahifaga yozadi.
4. Bittasidan boshlang: yoqing, bir kun ERP'dagi davomatni solishtiring, keyin qolganlarini belgilang.

`docs/erp-attendance.md`, `docs/tashqi-tizim-integratsiyasi.md` (11-bo'lim), `.env.example` va `CLAUDE.md` shu ish bilan
yangilanadi.
