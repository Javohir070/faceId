# Hikvision Face ID — Laravel integratsiya qo'llanmasi

Bu hujjat BioControl tizimida Hikvision Face ID qurilmalari bilan ISAPI orqali to'liq integratsiyani tavsiflaydi. Asosiy manba — Spring Boot amaliy qo'llanma; Laravel/PHP uchun moslashtirilgan.

## ISAPI nima?

ISAPI — Hikvision qurilmalari bilan HTTP orqali muloqot qilish uchun standart API. BioControl quyidagi operatsiyalarni bajaradi:

| Operatsiya | Endpoint | HTTP |
|----------|----------|------|
| Foydalanuvchi qo'shish | `/ISAPI/AccessControl/UserInfo/Record?format=json` | POST |
| Foydalanuvchi yangilash | `/ISAPI/AccessControl/UserInfo/Modify?format=json` | PUT |
| Foydalanuvchi o'chirish | `/ISAPI/AccessControl/UserInfo/Delete?format=json` | PUT |
| Yuz yuklash | `/ISAPI/Intelligent/FDLib/FDSetUp?format=json` | PUT (multipart) |
| Yuz o'chirish | `/ISAPI/Intelligent/FDLib/FDDelete?format=json` | PUT |
| Qurilma ma'lumoti | `/ISAPI/System/deviceInfo?format=json` | GET |
| Webhook sozlash | `/ISAPI/Event/notification/httpHosts/1` | PUT |
| Real-time event stream | `/ISAPI/Event/notification/alertStream` | GET |
| Eshik ochish | `/ISAPI/AccessControl/RemoteControl/door/{doorNo}` | PUT |
| Qayta yuklash | `/ISAPI/System/reboot` | PUT |

## Autentifikatsiya

Hikvision **HTTP Digest Authentication** ishlatadi (oddiy Basic emas). Laravel `Http` klienti Guzzle orqali digest auth qo'llab-quvvatlaydi:

```php
Http::withOptions([
    'auth' => [$username, $password, 'digest'],
])->get($url);
```

Implementatsiya: `app/Services/Hikvision/IsapiClient.php`

## BioControl arxitekturasi

```
Admin panel (Qurilmalar / Xodimlar)
        │
        ▼
EmployeeSyncService / HikvisionDeviceService
        │
        ▼
IsapiClient (HTTP Digest)
        │
        ▼
Hikvision qurilma (ISAPI)
        │
        ▼ (webhook POST)
/api/webhooks/hikvision/events  →  AccessControllerEvent
```

## Konfiguratsiya

### `.env` (faqat server sozlamalari)

```env
HIKVISION_WEBHOOK_SECRET=your-secret-here
HIKVISION_WEBHOOK_TRUST_DEVICE_IP=true
APP_URL=http://your-server.example
HIKVISION_TIMEOUT=10
```

`HIKVISION_WEBHOOK_TRUST_DEVICE_IP=true` bo‘lsa, ro‘yxatdagi qurilma IP sidan kelgan webhook secret’siz qabul qilinadi. IP ulanish manzilidan (`REMOTE_ADDR`) olinadi; `X-Forwarded-For` faqat so‘rov shu serverdagi proksidan (127.0.0.1 / ::1) kelganda hisobga olinadi (`App\Http\ClientIp`). Terminal boshqa xostdagi proksi yoki Cloudflare orqali kelsa, URL ga secret qo‘shing.

### Admin → Qurilmalar (`devices` jadvali)

Har bir Face ID qurilma uchun alohida saqlanadi — `.env` da emas:

| Maydon | Tavsif |
|--------|--------|
| `ip_address` | Qurilma IP |
| `port` | Port (odatda **80** yoki **443**, 8000 emas) |
| `use_https` | HTTPS yoqilganmi |
| `user` | ISAPI login |
| `password` | ISAPI parol (shifrlangan) |
| `type` | Kirish (1) / Chiqish (2) |
| `is_online` | Ulanish holati |

Bir nechta qurilma qo'shishingiz mumkin — har biri o'z IP/login/parol bilan ishlaydi.

## Xodim ↔ qurilma sinxronizatsiyasi

| BioControl maydoni | Hikvision maydoni |
|--------------------|-------------------|
| `employees.card` (JSHSHIR, 14 raqam) | `employeeNo` |
| `employees.name` | `name` |
| `valid_from_dt` | `Valid.beginTime` |
| `valid_to_dt` | `Valid.endTime` |
| `faces.face` (base64) | multipart `img` |

Xodim yaratish/yangilash **avtomatik** qurilmaga yubormaydi. Qurilmaga yuborish faqat:

- Admin → **Sinxronizatsiya** (tanlangan xodim + qurilma)
- Qurilma amali → **Sync** (shu qurilmaga barcha xodimlar)

Bu amallar `EmployeeSyncService` orqali **so‘rovning o‘zida (sinxron)** bajariladi va natija flash xabarda qaytadi. Sinxronizatsiya sahifasi har bir xodim × qurilma juftligi uchun `POST /admin/sync/transfer-one` ni alohida chaqirib, progress oynasida ko‘rsatadi.

**Event tortish** sahifasi ham shunday ishlaydi: har bir qurilma × kun uchun `POST /admin/reports/pull-one`. So‘rov 20 soniyadan oshsa `next_position` qaytadi va sahifa shu kunni o‘sha joydan davom ettiradi (butun oraliq bitta so‘rovda nginx ning 60 soniyasiga sig‘masdi — 504).

**Xodim tortish** sahifasi qurilmadagi xodimlarni 30 tadan oladi: `POST /admin/employees/pull-one`. Vaqtning ko‘pi yuz rasmlariga ketadi, shuning uchun 10 soniyadan keyin so‘rov to‘xtaydi va `next_position` qaytaradi; sahifa u `null` bo‘lguncha davom ettiradi.

**Xodimni o‘chirish** (panelda bittalab yoki ommaviy) uni bog‘langan terminallardan shu so‘rovning o‘zida olib tashlaydi (`DeviceRemovalService`, ko‘pi bilan 20 soniya). Ulgurmagani va javob bermagani `device_removals` jadvalida qoladi; `devices:process-removals` har daqiqa takrorlaydi (scheduler kerak, queue worker kerak emas). Terminal rad etsa: 1, 5, 15, 60 daqiqadan keyin, 10-rad etishdan boshlab kuniga bir marta va bitta Telegram xabari. Shu JSHSHIR bilan xodim tizimda yana bor bo‘lsa, u terminaldan o‘chirilmaydi; terminalga qayta yuborilsa, kutilayotgan o‘chirish bekor bo‘ladi. Kimlar kutilayotgani qurilma sahifasida ko‘rinadi.

**Tahrirda yuzni olib tashlash** ham shunday: yuz terminallardan shu so‘rovning o‘zida olinadi, xodimning o‘zi qoladi (`device_removals.kind = face`). `FDDelete` haqiqiy terminalda tasdiqlanmagan, shuning uchun keyin `FDSearch` bilan yuz qolmagani tekshiriladi.

**Queue** endi ishlatilmaydi.

## Qurilma amallari (admin jadvali)

| Amal | Route | Tavsif |
|------|-------|--------|
| Ulanish | `POST /admin/devices/{id}/connect` | Ping + webhook + onlayn holat |
| Uzish | `POST /admin/devices/{id}/disconnect` | Onlayn holatni o'chirish |
| Ochish | `POST /admin/devices/{id}/open` | Eshikni masofadan ochish |
| Qayta yuklash | `POST /admin/devices/{id}/restart` | Qurilmani reboot |
| Tozalash | `POST /admin/devices/{id}/clear` | Qurilmaga bog‘langan barcha xodimlarni qurilmadan o'chirish |
| Sync | `POST /admin/devices/{id}/sync-employees` | Qurilmaga bog‘langan xodimlarni qayta yuborish |

## Webhook

Qurilma ulanish paytida avtomatik webhook sozlanadi:

- URL: `{APP_URL}/api/webhooks/hikvision/events`
- Secret: `HIKVISION_WEBHOOK_SECRET` (header, query yoki path orqali)

Qabul qiluvchi: `app/Http/Controllers/WebhookController.php`

## Real-time alertStream

Face ID yoki eshik ochilishi eventlarini **real vaqtda** olish uchun Hikvision `alertStream` endpointidan foydalaniladi:

```
GET /ISAPI/Event/notification/alertStream
```

Bu uzluksiz HTTP stream — qurilma har bir eventni multipart/XML ko‘rinishida yuboradi.

**Qurilmalar `.env` dan emas — `devices` jadvalidan olinadi** (IP, port, login, parol admin panelda saqlangan).

### Yoqish

`.env`:

```env
HIKVISION_ALERT_STREAM_ENABLED=true
HIKVISION_EVENTS_PULL_ENABLED=false
```

`events_pull` ni o‘chirish tavsiya etiladi — eventlar dublikat bo‘lmasligi uchun.

### Ishga tushirish

Manager ishlamasa jonli monitor faqat `devices:pull-events` ga qoladi va eventlar daqiqalab kechikib chiqadi.

Serverda `.env` ga `HIKVISION_ALERT_STREAM_AUTOSTART=true` qo‘ying — scheduler (`schedule:run` cron) har daqiqa
`devices:stream-events --ensure` ni chaqiradi: manager ishlayotgan bo‘lsa jim chiqadi, o‘lgan bo‘lsa 1–2 daqiqa ichida
qayta ishga tushiradi. Supervisor/systemd bo‘lmagan serverlar uchun shu yetarli.

Qurilma faqat **bitta** alertStream ulanishini qabul qiladi (ikkinchisi HTTP 404 oladi). Lokal kompyuterda manager
ishlab tursa, server ulanishni ololmaydi — u holda eventlar jonli tortish (`HIKVISION_LIVE_PULL_INTERVAL`) orqali keladi.

Qo‘lda:

```bash
# Bazadagi barcha ISAPI qurilmalar
php artisan devices:stream-events

# Bitta qurilma (devices.id)
php artisan devices:stream-events --device=1
```

Supervisor yoki systemd bor bo‘lsa, autostart o‘rniga shular orqali ham doimiy ishlatish mumkin:

```ini
[program:biocontrol-alert-stream]
command=php /path/to/artisan devices:stream-events
autostart=true
autorestart=true
user=www-data
```

Kod: `app/Services/Hikvision/HikvisionAlertStreamService.php`

## Xom eventlar (`access_controller_events`) va ularni tozalash

Uchala kanal (webhook, alertStream, tortish) har bir o‘tishni avval `access_controller_events` ga yozadi, keyin
`ReportService` undan `reports` qatorini yaratadi. Hisobotlar, Davomat, solishtirish va Telegram faqat `reports` ni
o‘qiydi. Xom eventlar faqat bir xil event qayta yozilmasligi, jonli tortish (bugungi oxirgi event) va o‘tishlarni ERP'ga
yuborish ([erp-attendance.md](erp-attendance.md)) uchun kerak, shuning uchun ular muddat o‘tgach o‘chiriladi:

- Har kecha **00:30** da `model:prune --model="App\Models\AccessControllerEvent"` `event_time` i
  `HIKVISION_EVENTS_RETENTION_DAYS` (standart **45**) kundan eski eventlarni 1000 tadan o‘chiradi. `event_time` i
  bo‘sh qatorlar qabul qilingan vaqti (`created_at`) bo‘yicha o‘chiriladi. `reports` ga tegilmaydi. Solishtirish
  (01:00) va kunlik zaxiradan (01:30) oldin ishlaydi.
- Muddat **45 kundan** kam bo‘lmaydi (`AccessControllerEvent::MIN_RETENTION_DAYS`), kichik qiymat 45 ga ko‘tariladi.
  ERP birinchi yoqilganda oxirgi 45 kundagi o‘tishlarni oladi: oldinroq o‘chirilsa, ular ERP'ga yetmaydi, qayta
  tortilgan kun esa yangi `id` bilan ikkinchi marta yuboriladi. Kechki solishtirish (4 kun) va birinchi tortish
  (3 kun) oynasi bundan qisqa.
- Muddatdan eski kunni qayta tortish (Event tortish, Solishtirish → qayta tekshirish) dublikat yaratmaydi:
  kirish-chiqish `reports` bo‘yicha ham tekshiriladi va bor o‘tish "dublikat" deb sanaladi, "import" yoki
  "tiklandi" deb emas. Xom event qatori qayta yoziladi va keyingi kecha yana o‘chadi.
- To‘liq JSON (`payload`) va webhook bilan keladigan surat (`Picture`) saqlanmaydi: ularni hech narsa o‘qimasdi.
  Surat umuman qabul qilinmaydi, shuning uchun yaroqsiz yoki katta surat endi eventni rad etmaydi (avval 422 edi).
  Ustunlar qoldi; eski qatorlardagi `payload` muddat o‘tishi bilan o‘zi o‘chib ketadi.
- Ishlatilmagan `(card_no, event_time)` indeksi olib tashlandi. Qolganlari: `(device_ip, event_time)` va
  `(employee_no, event_time)` — dublikat va jonli tortish uchun, `event_time` — tozalash uchun,
  `ace_erp_pending_index` — ERP'ga yuborish uchun.

### Serverga chiqarish

1. `php artisan migrate --force` — `2026_12_04_100000_drop_unused_access_controller_event_indexes` bitta indeksni
   o‘chiradi (InnoDB'da `DROP INDEX` jadvalni qayta qurmaydi, katta jadvalda ham tez).
2. Konfiguratsiya keshlangan bo‘lsa `php artisan config:cache`. Uzoqroq saqlansin desangiz, avval `.env` ga
   masalan `HIKVISION_EVENTS_RETENTION_DAYS=90` qo‘ying.
3. Scheduler cron (`* * * * * php artisan schedule:run`) ishlayotgan bo‘lsa yangi vazifa o‘zi qo‘shiladi. Tekshirish:
   `php artisan schedule:list | grep model:prune`.
4. Birinchi kecha jadval katta bo‘lsa uzoqroq ishlaydi (1000 tadan bo‘lib, jadval qulflanmaydi). Nechta qator
   o‘chishini oldindan ko‘rish (hech narsa o‘chirmaydi):

   ```bash
   php artisan model:prune --model="App\Models\AccessControllerEvent" --pretend
   ```

5. Eski suratlar: `storage/app/public/hikvision` endi to‘ldirilmaydi va undagi fayllarni hech narsa ko‘rsatmaydi.
   Ular kunlik Spatie zip'iga ham kiradi. O‘chirish **qaytarib bo‘lmaydi**, avval hajmini ko‘ring:

   ```bash
   cd /var/www/faceId
   du -sh storage/app/public/hikvision
   rm -rf storage/app/public/hikvision
   ```

## Qurilma ping (fon monitoring)

Har `HIKVISION_PING_INTERVAL` daqiqada barcha qurilmalarga ISAPI ping yuboriladi:

```bash
php artisan devices:ping
```

Ishlatish uchun scheduler yoqilgan bo‘lishi kerak:

```bash
# development
php artisan schedule:work

# production cron
* * * * * php /path/to/artisan schedule:run
```

`.env`:

```env
HIKVISION_PING_ENABLED=true
HIKVISION_PING_INTERVAL=1
```

Jadvalda **Ping: 2026-07-21 16:30** — oxirgi tekshiruv vaqti.

## Yuz rasmi optimizatsiyasi

Terminal **200 KB** dan katta rasmni qabul qilmaydi: 2026-11-04 da Nukus terminalida 207–253 KB rasmlar rad etildi, 318–478 KB da ulanish uzildi, xodim esa terminalda yuzsiz qoldi. `FaceImageOptimizer` yuborishdan oldin har bir rasmni JPEG va `hikvision.max_face_image_bytes` ichiga keltiradi: avval sifatni, keyin o‘lchamni kamaytiradi, EXIF burilishini saqlaydi. Bazadagi asl rasm o‘zgarmaydi.

Eski yuz faqat terminal `...AlreadyExist...` deb javob bersa o‘chirilib qayta yuklanadi. Boshqa rad etishda eski yuz terminalda qoladi.

## Xatoliklarni hal qilish

| Muammo | Yechim |
|--------|--------|
| 401 Unauthorized | Digest auth, login/parolni tekshiring |
| employeeNoAlreadyExist | Avtomatik Modify rejimiga o'tiladi |
| `Terminal yuz rasmini qabul qilmadi: <sabab>` | Terminalning o‘z javobi (`subStatusCode`). Log: `Hikvision: yuz yuklashda xatolik` |
| `Terminal bilan aloqa uzildi (cURL N)` | Terminal Digest 401 yuborgandan keyin ulanish uzilgan, parol xato emas. Laravel buni `HTTP request returned status code 401` deb ko‘rsatadi, `EmployeeSyncService::failureMessage()` tarjima qiladi |
| `login yoki parol rad etildi (HTTP 401)` | Haqiqiy 401: qurilma login/parolini tekshiring |
| Port yoki protokol noto‘g‘ri | Port **80** (HTTP) yoki **443** (HTTPS) ni sinab ko‘ring; 8000 ko‘pincha ISAPI emas |
| Connection was reset (cURL 56) | HTTP o‘rniga HTTPS yoqing yoki portni 80/443 ga o‘zgartiring |
| Holat yangilanmayapti | `php artisan schedule:work` yoki cron ishlayotganini tekshiring |
| Webhook kelmayapti | `HIKVISION_WEBHOOK_SECRET`, firewall, APP_URL |

## Kod joylashuvi

```
app/Services/Hikvision/
  IsapiClient.php           — HTTP Digest klient
  HikvisionUserService.php  — User CRUD + face
  HikvisionDeviceService.php — ulanish, webhook, reboot, eshik
  HikvisionAlertStreamService.php — real-time alertStream
  HikvisionEventParser.php — XML/multipart event parsing
  FaceImageOptimizer.php    — rasm siqish
  EmployeeSyncService.php   — xodim ↔ qurilma sync (+ queue dispatch)

app/Jobs/Hikvision/
  SyncEmployeeJob.php
  TransferEmployeesJob.php
  SyncDeviceEmployeesJob.php
  RemoveHikvisionUsersJob.php
  RemoveHikvisionFacesJob.php
  ClearDeviceUsersJob.php

app/Http/Controllers/
  DeviceActionController.php
  BiocontrolController.php  — global diagnostika
  WebhookController.php     — event qabul (mavjud)

config/hikvision.php
docs/hikvision-integration.md  — ushbu fayl
```

## Best practices

1. Har bir HTTP chaqiruvda timeout (`connect_timeout`, `timeout`)
2. Barcha ISAPI javoblarini log qilish (`storage/logs/laravel.log`)
3. Serverda scheduler (`schedule:run` har daqiqa) ishlashi shart; `queue:work` kerak emas
4. Har bir qurilma modeli uchun rasmiy Hikvision API hujjatini tekshirish

## Eslatma

Qurilma modellari biroz farq qilishi mumkin. Endpoint yoki payload mos kelmasa, Hikvision Developer Portal dan o'z modelingiz hujjatini oling.
