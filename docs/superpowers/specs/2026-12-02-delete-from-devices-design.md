# Xodim o‘chirilganda terminallardan ham darhol o‘chirish (dizayn)

Holati: tasdiqlangan (“Ha, qur”, 2026-12-02) va qurilgan.

## Maqsad

Foydalanuvchi so‘rovi (2026-12-02): tizimda xodim o‘chirilsa, qurilmalardan ham real vaqtda o‘chishi kerak.

Hozir panelda xodim o‘chirilganda `RemoveHikvisionUsersJob` navbatga qo‘yiladi. Ikki muammo bor:

1. Serverda navbatni bajaradigan jarayon (queue worker) yo‘q bo‘lsa, ish bajarilmaydi: xodim tizimda yo‘q, lekin
   terminalda qoladi va eshikdan o‘taveradi.
2. Jarayon bo‘lsa ham, terminal javob bermasa `removeCardFromDevices()` xatoni yutadi: ish “bajarildi” deb yopiladi va
   qayta urinilmaydi.

## Qarorlar (foydalanuvchi)

- Yo‘nalish: faqat **tizim → qurilma**. Terminalda o‘chirilgan odam tizimda qoladi.
- Terminal javob bermasa: xodim tizimdan **o‘chadi**, terminal eslab qolinadi va keyin qayta urinib o‘chiriladi.

## Yondashuvlar

| Yondashuv | Tanlov |
|---|---|
| **A.** So‘rovning o‘zida o‘chirish + `device_removals` jadvali + har daqiqa ishlaydigan `devices:process-removals`. Server cron’i bor, yangi jarayon kerak emas | **Tavsiya** |
| **B.** Navbat + serverda doimiy queue worker. Serverda yangi xizmat sozlash kerak; to‘xtab qolsa, hozirgi xato qaytadi | Yo‘q |
| **C.** Cron har daqiqa navbatni bo‘shatadi. Darhol emas, va `jobs` jadvalida yig‘ilib qolgan eski ishlar ham birdan bajarilib ketadi | Yo‘q |

## Dizayn

**Jadval `device_removals`:** `device_id` (FK, cascade), `employee_card`, `employee_name`, `attempts`, `rejections`,
`last_error`, `next_attempt_at`, vaqtlar. `device_id` + `employee_card` yagona.

**O‘chirish (bitta va ommaviy):**

1. Bitta tranzaksiyada: xodim yozilgan har bir terminal uchun `device_removals` yozuvi (`AssignedDevicesScope` siz, hozirgi
   kabi), keyin xodim o‘chadi. Server shu joyda to‘xtasa ham yozuv saqlanib qoladi.
2. Tranzaksiyadan keyin shu so‘rovning o‘zida terminallardan o‘chiriladi, ko‘pi bilan 20 soniya (nginx 504 bermasin).
   Muvaffaqiyatli bo‘lsa, yozuv o‘chadi.
3. Ulgurmagani, oflayn terminal (`is_online = false`) va xato bergani jadvalda qoladi.
4. Xabar haqiqiy natijani aytadi: “Xodim o‘chirildi. 3 ta terminaldan olib tashlandi. 1 tasidan hali olib tashlanmadi,
   tizim o‘zi qayta urinadi: Kirish 2.” Foydalanuvchiga ko‘rinmaydigan terminalning nomi aytilmaydi, faqat soni.

**Qayta urinish `devices:process-removals`** (har daqiqa, `withoutOverlapping`): faqat onlayn terminallar va vaqti kelgan
yozuvlar. Ulanish xatosi: 1 daqiqadan keyin, muddatsiz; shu ishga tushishda o‘sha terminalning qolgan yozuvlari
o‘tkaziladi. Terminal rad etsa (ulanadi, lekin o‘chirmaydi): avval odam terminalda bor-yo‘qligi so‘raladi, yo‘q bo‘lsa —
bajarilgan. Bor bo‘lsa: 1, 5, 15, keyin 60 daqiqa; 10-rad etishdan boshlab kuniga bir marta va `notifyDevice()` orqali
bitta Telegram xabari (ismsiz: uni boshqa bo‘lim foydalanuvchisi ham oladi).

**Qayta qo‘shilgan xodim himoyasi:**

- Xodim shu terminalga qayta yuborilsa (Sinxronizatsiya, API), yuborishdan oldin uning kutilayotgan yozuvi bekor qilinadi.
- Kutilayotgan yozuvi bor odam “Xodim tortish” da o‘tkazib yuboriladi: aks holda o‘chirilgan xodim terminaldan qayta
  tizimga tushib qolardi.

**Ko‘rinishi:** qurilma sahifasida “O‘chirilishi kutilmoqda: N xodim” (ismlar, oxirgi xato). Bo‘sh bo‘lsa ko‘rinmaydi. Bo‘limli foydalanuvchi faqat o‘z bo‘limi xodimlarini ko‘radi.

**Tekshiruvdan keyin qo‘shilgan himoyalar** (mustaqil tekshiruv, 2026-12-02):

- JSHSHIR tizimda yana bor bo‘lsa, yozuv bajarilmaydi (qurilma sahifasida “Qayta qo‘shilgan”); xodim yana o‘chirilsa,
  yozuv davom etadi. Bunday xodimni tortib ham bo‘ladi.
- Bitta odamni bitta terminalga yozish va undan o‘chirish bitta qulf ostida: bir vaqtda ketmaydi.
- Yuborish davomida xodim o‘chirilsa, u terminalda qolmaydi: bog‘lanish o‘rniga o‘chirish ishi yoziladi.
- Hozirgina olingan odam 1 soat davomida tortilmaydi: ro‘yxat undan oldin o‘qilgan bo‘lishi mumkin.
- 20 soniya javob bermagan terminallarni va ommaviy o‘chirishda yozuvlar vaqtini ham sanaydi.
- Terminal paroli noto‘g‘ri bo‘lsa (401), bu rad etish emas: 15 daqiqadan keyin qayta uriniladi.

## O‘zgarmaydi

- Faqat xodim yozilgan (`device_employee`) terminallarga va faqat uning raqami bo‘yicha yoziladi. Terminalning boshqa
  foydalanuvchilariga tegilmaydi.
- Integratsiya API `DELETE` o‘zgarmaydi: biror terminal xato bersa, xodim tizimda qoladi (502). Eski API ham shunday.
- “Qurilmadan o‘chirish” va “Tozalash” tugmalari o‘zgarmaydi (ular allaqachon darhol ishlaydi).

## Anti-maqsad

Boshqa tizim foydalanuvchisini yoki qayta qo‘shilgan xodimni terminaldan o‘chirib yuborish.

## Xavf

- Terminal yo‘q odamni o‘chirish so‘roviga nima deyishi haqiqiy qurilmada tekshirilmagan. Xato qaytarsa, odam
  terminaldan qidiriladi va topilmasa ish yopiladi.
- Oldin panelda o‘chirilgan xodimlar terminallarda qolgan bo‘lishi mumkin: bu ish ularni o‘zi tozalamaydi. Navbatda
  qolgan eski `RemoveHikvisionUsersJob` bajarilsa ham, shu JSHSHIR bilan qayta qo‘shilgan xodimga tegmaydi.

## Tekshirish

Testlar terminalga chiqmaydi (`Http::fake` / mock): darhol o‘chirish, oflayn terminal, xato va qayta urinish, 20 soniya
chegarasi, ommaviy o‘chirish, rad etish chegarasi, qayta qo‘shilgan xodim, tortishda o‘tkazish, bo‘lim cheklovi.
Brauzerda soxta terminal bilan tekshirildi: biri darhol o‘chirdi, javob bermagani yoqilgach keyingi urinishda o‘chirdi.
Haqiqiy terminalda tekshirilmagan.

## Qo‘shimcha: yuz rasmi (2026-12-02)

Foydalanuvchi: “yuz rasmini ham queue:work siz o‘chadigan qil”. Shu mexanizm, `device_removals.kind = face`:

- Tahrirda yuz olib tashlansa, u terminallardan shu so‘rovda olinadi; xodim tizimda va terminalda qoladi. Ulgurmagani va
  javob bermagani har daqiqa takrorlanadi, qurilma sahifasida “Faqat yuzi” deb ko‘rinadi.
- `FDDelete` manzili haqiqiy terminalda tasdiqlanmagan va rasmiy hujjatda topilmadi. Boshqa, sinalmagan o‘chirish manzili
  ham qo‘shilmadi (terminallar umumiy). Buning o‘rniga “OK” dan keyin `FDSearch` bilan so‘raladi: yuz hali bor bo‘lsa —
  rad etilgan hisoblanadi va ko‘rinadi; yo‘q bo‘lsa — bajarilgan.
- Yuz yuborilayotganda olib tashlansa yoki eski ro‘yxat bilan sinxronlansa, u terminalga qaytmaydi. Kutilayotgan yuz
  “Xodim tortish” da ham qaytarilmaydi. Yangi yuz yuborilsa, kutilayotgan ish bekor bo‘ladi.
