# Event tortish — 504 xatosi va kunma-kun tortish (qisqa dizayn)

## Muammo

Foydalanuvchi (2026-12-02): Event tortish sahifasida 2 ta qurilma, 01.11–20.11 tanlanganda nginx
`504 Gateway Time-out` qaytardi.

Sabab: `POST /admin/reports/pull` hamma kun va qurilmani **bitta so‘rovda** tortardi. Terminal bir sahifada
ko‘pi bilan 30 ta event beradi, har sahifa esa digest sababli 2 ta HTTP so‘rov. 20 kun × 2 qurilma nginx ning
odatdagi 60 soniyasiga sig‘masdi. Baza sabab emas: kerakli indekslar bor.

## Yechim

Sinxronizatsiya sahifasidagi usul: brauzer ishni kichik so‘rovlarga bo‘ladi va progress oynasida ko‘rsatadi.

- `POST /admin/reports/pull-one` (`admin.reports.pull-one`, ruxsat `'Event tortish'`): `device_id` (`VisibleDevice`),
  `date` (kelajak emas), `position` (ixtiyoriy). Bitta qurilmaning bitta kuni.
- Javob: `status` (`success` | `failed`), `device_id`, `device_name`, `device_ip`, `date`, `imported`, `duplicates`,
  `invalid`, `next_position`, `message`.
- So‘rov 20 soniyadan oshsa, sahifalar orasida to‘xtaydi va `next_position` qaytaradi; brauzer shu kunni o‘sha joydan
  davom ettiradi. `searchID` qurilma va kun boshidan tuziladi, shuning uchun davomida o‘zgarmaydi.
- Terminal javob bermasa — HTTP 200 va `status: failed` sababi bilan. Qurilma ketma-ket 2 kun xato bersa, uning qolgan
  kunlari o‘tkaziladi.
- Takror tortish xavfsiz: mavjud event qayta yozilmaydi.

Eski `POST /admin/reports/pull` va `pullDevicesInRange()` olib tashlandi: sahifa ularni chaqirmaydi.

## Claude qarorlari

- Nginx vaqtini oshirish yechim emas: oraliq kattalashsa xato qaytadi, foydalanuvchi esa jarayonni ko‘rmaydi.
- Kun ichida ham vaqt chegarasi bor: gavjum terminalda bitta kunning o‘zi 60 soniyadan oshishi mumkin.
- 31 kunlik chegara sahifada qoldi. Tugagach hisobotlarga o‘zi o‘tmaydi — oynada «Hisobotlarni ko‘rish» tugmasi
  (`Hisobotlar` ruxsati bo‘lsa).
- `ProgressModal` va `utils/http.js` (`postJson`, `httpError`) Sinxronizatsiya sahifasidan umumiy joyga chiqarildi.
- `position` 100000 dan oshmaydi: terminal doim “yana bor” desa ham sahifa cheksiz aylanmasin.

## Tekshirish

- `ReportPullPageTest`: bitta kun, takrorsizlik, begona qurilma, vaqt chegarasi va davom ettirish, javob bermagan
  terminal, login/parolsiz qurilma, kelajakdagi kun.
- Brauzerda soxta terminal bilan: har biri ~2 soniyalik 12 sahifali kun 22,8 + 11,5 soniyaga bo‘lindi, 720 tadan 720 ta
  event saqlandi. Haqiqiy terminalda tekshirilmagan.

## Qo‘shimcha: Xodim tortish (2026-12-02)

Foydalanuvchi: “Ha, qil”. `POST /admin/employees/pull` ham hamma qurilmani bitta so‘rovda tortardi. Avgustdagi dizayn
(`2026-08-06-employee-pull-progress-design.md`) “bitta so‘rov — bitta qurilma” degan edi va amalga oshirilmagan; xodimi
ko‘p terminalda u ham 504 berardi, chunki har xodimning yuziga 1–5 ta so‘rov ketadi.

- `POST /admin/employees/pull-one` (`admin.employees.pull-one`, ruxsat `'Xodim tortish'`): `device_id` (`VisibleDevice`),
  `position` (ixtiyoriy). Qurilmadagi xodimlarning bitta sahifasi (30 ta).
- 10 soniyadan oshsa, xodimlar orasida to‘xtaydi. Javob: `created`, `updated`, `linked`, `skipped`, `faces`, `failed`,
  `position`, `total`, `next_position`, `status`, `message`.
- Bitta xodim saqlanmasa, qolganlari davom etadi va `failed` da sanaladi. Terminal javob bermasa, shu qurilma to‘xtaydi,
  keyingisiga o‘tiladi.
- Raqamsiz foydalanuvchi o‘tkaziladi, lekin joy hisobida qoladi: aks holda keyingi sahifa siljib ketardi.
- `pullDevices()` va eski POST olib tashlandi. `devices:pull-employees` va `pullDevice()` ishi o‘zgarmadi.
- Avgustdagi dizayndan farqi: oflayn qurilma oldindan o‘tkazilmaydi (holat eskirgan bo‘lishi mumkin) — ulanmasa, sababi
  jurnalda chiqadi; `Qurilmalar` sahifasidagi amal esa avvalroq olib tashlangan.

Tekshirish: `EmployeePullPageTest`; brauzerda soxta terminal bilan 70 xodim va 70 yuz saqlandi, eng uzun so‘rov 10,9
soniya. Haqiqiy terminalda tekshirilmagan.
