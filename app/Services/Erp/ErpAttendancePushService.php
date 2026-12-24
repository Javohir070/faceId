<?php

namespace App\Services\Erp;

use App\Models\AccessControllerEvent;
use App\Models\Device;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Yuz bilan muvaffaqiyatli o'tishlarni ERP davomat API'siga (INT-12) yuboradi.
 *
 * POST {url}/ext/att/v1/events, Authorization: Bearer {kalit}. Bitta so'rovda bitta qurilma (device_ip)
 * va ko'pi bilan 500 ta hodisa. personCode — xodimning PINFL'i (employees.card, 14 belgi): ERP shlyuz kaliti
 * bilan kelganda xodimni o'zi bog'laydi. Faqat ERP_ATT_DEPARTMENT_ID bo'limi xodimlarining o'tishi yuboriladi:
 * boshqa bo'limniki va tizimda yo'q raqamlar (terminal umumiy) belgilanmay qoladi. 207 javobidagi har hodisa
 * natijasi erp_sent_at / erp_status ga yoziladi:
 * accepted, duplicate va rejected qayta yuborilmaydi. 401/403/422 da hech narsa belgilanmaydi (sozlamani
 * tuzatish kerak), 429, 5xx va tarmoq xatosida keyingi ishga tushishda qayta uriniladi. 401, 429, 5xx va
 * tarmoq xatosidan keyin yuborish ErpBackoff bo'yicha bir muddat to'xtaydi.
 *
 * Kalit faqat sarlavhaga yoziladi: log va xato matnlarida yo'q. Hujjat: docs/erp-attendance.md
 */
class ErpAttendancePushService
{
    /** ERP bitta so'rovda qabul qiladigan eng ko'p hodisa. */
    public const BATCH_SIZE = 500;

    /** ERP bundan eski hodisani rad etadi (EVENT_TIME_OUT_OF_RANGE). */
    public const MAX_AGE_DAYS = 45;

    /** Kalit uchun daqiqasiga 60 so'rov chegarasidan pastda qolish uchun. */
    public const MAX_REQUESTS_PER_RUN = 50;

    /** Scheduler har daqiqada ishga tushiradi: bitta ishga tushish shundan uzoq cho'zilmasin. */
    public const TIME_BUDGET_SECONDS = 40;

    private const MAJOR_EVENT_TYPE = 5;

    private const SUB_EVENT_TYPE = 75;

    private const STATUSES = ['accepted', 'duplicate', 'rejected'];

    public const BACKOFF_CHANNEL = 'events';

    public function __construct(
        private readonly ErpClient $client,
        private readonly ErpBackoff $backoff,
    ) {}

    public function isEnabled(): bool
    {
        return $this->client->isConfigured() && $this->client->attendanceDepartmentId() !== null;
    }

    /**
     * Bo'lim xodimlarining yuz bilan o'tishlari, ERP qabul qiladigan muddat ichida. personCode — PINFL, shuning uchun
     * faqat 14 belgili raqamlar. ErpDeviceSyncService ham shundan foydalanadi: qaysi terminal shu bo'limga tegishli.
     *
     * @return Builder<AccessControllerEvent>
     */
    public function passes(): Builder
    {
        return AccessControllerEvent::query()
            ->where('major_event_type', self::MAJOR_EVENT_TYPE)
            ->where('sub_event_type', self::SUB_EVENT_TYPE)
            ->whereRaw('LENGTH(employee_no) = 14')
            // Global scope'siz: fon buyrug'i hamma bo'limni ko'radi, bo'lim shu yerda cheklanadi.
            ->whereIn('employee_no', fn ($query) => $query->select('card')
                ->from('employees')
                ->where('department_id', $this->client->attendanceDepartmentId()))
            ->whereNotNull('device_ip')
            ->where('device_ip', '!=', '')
            ->where('event_time', '>=', $this->cutoff());
    }

    /**
     * @param  bool  $force  ERP xatosidan keyingi kutishni e'tiborsiz qoldirish (qo'lda ishga tushirish)
     * @return array{requests: int, accepted: int, duplicate: int, rejected: int, failed: int, waiting: bool}
     */
    public function push(bool $force = false): array
    {
        $result = ['requests' => 0, 'accepted' => 0, 'duplicate' => 0, 'rejected' => 0, 'failed' => 0, 'waiting' => false];

        if (! $this->isEnabled()) {
            return $result;
        }

        if (! $force && ! $this->backoff->ready(self::BACKOFF_CHANNEL)) {
            $result['waiting'] = true;

            return $result;
        }

        $startedAt = microtime(true);
        $directions = $this->directionsByIp();
        $skippedIps = [];

        while (true) {
            $ips = $this->pendingQuery()
                ->whereNotIn('device_ip', $skippedIps)
                ->distinct()
                ->orderBy('device_ip')
                ->pluck('device_ip');

            if ($ips->isEmpty()) {
                break;
            }

            foreach ($ips as $ip) {
                if ($result['requests'] >= self::MAX_REQUESTS_PER_RUN
                    || microtime(true) - $startedAt >= self::TIME_BUDGET_SECONDS) {
                    return $result;
                }

                $events = $this->pendingQuery()
                    ->where('device_ip', $ip)
                    ->orderBy('id')
                    ->limit(self::BATCH_SIZE)
                    ->get(['id', 'employee_no', 'event_time', 'device_ip']);

                if ($events->isEmpty()) {
                    continue;
                }

                $result['requests']++;
                $outcome = $this->sendBatch((string) $ip, $events, $directions[$ip] ?? null);

                if (is_array($outcome)) {
                    foreach ($outcome as $status => $count) {
                        $result[$status] += $count;
                    }

                    // Javobda hech bir hodisa belgilanmasa, shu qurilmani aylanib yubormaslik uchun to'xtatamiz.
                    if (array_sum($outcome) === 0) {
                        $skippedIps[] = $ip;
                    }

                    continue;
                }

                $result['failed']++;

                if ($outcome === 'stop') {
                    return $result;
                }

                $skippedIps[] = $ip;
            }
        }

        return $result;
    }

    /**
     * Natija: har holat bo'yicha son; 'skip' — shu qurilmani bu safar qoldirish; 'stop' — ishga tushishni to'xtatish.
     *
     * @param  Collection<int, AccessControllerEvent>  $events
     * @return array{accepted: int, duplicate: int, rejected: int}|'skip'|'stop'
     */
    private function sendBatch(string $ip, Collection $events, ?string $direction): array|string
    {
        $timezone = $this->timezone();
        $body = [
            'deviceExternalId' => $ip,
            'events' => $events->values()->map(function (AccessControllerEvent $event) use ($timezone, $direction): array {
                $item = [
                    'externalEventId' => (string) $event->id,
                    'personCode' => (string) $event->employee_no,
                    // event_time bazada hikvision.event_timezone bo'yicha devor vaqti sifatida saqlanadi.
                    'occurredAt' => CarbonImmutable::parse($event->getRawOriginal('event_time'), $timezone)->toRfc3339String(),
                ];

                if ($direction !== null) {
                    $item['direction'] = $direction;
                }

                return $item;
            })->all(),
        ];

        try {
            $response = $this->client->post('events', $body);
        } catch (ConnectionException) {
            Log::warning('ERP davomat: ERP bilan aloqa yo\'q, keyingi safar qayta yuboriladi.', [
                'device_ip' => $ip,
                'events' => $events->count(),
            ]);
            $this->backoff->fail(self::BACKOFF_CHANNEL);

            return 'stop';
        }

        if ($response->status() === 207 || $response->successful()) {
            $this->backoff->succeed(self::BACKOFF_CHANNEL);

            return $this->markResults($ip, $events, $response);
        }

        $context = [
            'device_ip' => $ip,
            'status' => $response->status(),
            'code' => ErpClient::errorCode($response),
            'events' => $events->count(),
        ];

        if ($response->status() === 401) {
            Log::error('ERP davomat: kalit noto\'g\'ri yoki aylantirilgan (ERP_ATT_KEY ni tekshiring).', $context);
            $this->backoff->fail(self::BACKOFF_CHANNEL);

            return 'stop';
        }

        if (in_array($response->status(), [403, 422], true)) {
            Log::error('ERP davomat: ERP to\'plamni qabul qilmadi (qurilma ERP\'da yo\'q yoki o\'chirilgan bo\'lishi mumkin).', $context);

            return 'skip';
        }

        if ($response->status() === 429) {
            Log::warning('ERP davomat: so\'rovlar chegarasi (429), keyingi safar davom etadi.', $context + [
                'retry_after' => ErpClient::retryAfterSeconds($response),
            ]);
            $this->backoff->fail(self::BACKOFF_CHANNEL, ErpClient::retryAfterSeconds($response));

            return 'stop';
        }

        Log::warning('ERP davomat: ERP xatosi, keyingi safar qayta yuboriladi.', $context);

        if ($response->serverError()) {
            $this->backoff->fail(self::BACKOFF_CHANNEL);

            return 'stop';
        }

        return 'skip';
    }

    /**
     * @param  Collection<int, AccessControllerEvent>  $events
     * @return array{accepted: int, duplicate: int, rejected: int}
     */
    private function markResults(string $ip, Collection $events, Response $response): array
    {
        $counts = ['accepted' => 0, 'duplicate' => 0, 'rejected' => 0];
        $events = $events->values();
        $idsByStatus = [];

        foreach ((array) $response->json('payload.items', []) as $item) {
            $index = data_get($item, 'index');
            $status = data_get($item, 'status');

            if (! is_int($index) || ! in_array($status, self::STATUSES, true) || ! $events->has($index)) {
                continue;
            }

            $event = $events[$index];
            $externalId = data_get($item, 'externalEventId');

            // Indeks boshqa hodisaga to'g'ri kelsa, xato belgilamaslik uchun o'tkazib yuboramiz.
            if ($externalId !== null && (string) $externalId !== (string) $event->id) {
                continue;
            }

            $idsByStatus[$status][] = $event->id;
            $counts[$status]++;

            if ($status === 'rejected') {
                Log::warning('ERP davomat: hodisa rad etildi, qayta yuborilmaydi.', [
                    'event_id' => $event->id,
                    'device_ip' => $ip,
                    'code' => data_get($item, 'code'),
                ]);
            }
        }

        $now = now();

        foreach ($idsByStatus as $status => $ids) {
            AccessControllerEvent::query()
                ->whereIn('id', $ids)
                ->toBase()
                ->update(['erp_sent_at' => $now, 'erp_status' => $status]);
        }

        return $counts;
    }

    private function pendingQuery(): Builder
    {
        return $this->passes()->whereNull('erp_sent_at');
    }

    /**
     * IP → IN / OUT. "Kirish va chiqish" qurilmasi, noma'lum IP yoki turi har xil bo'lgan bir nechta qurilma
     * uchun yo'nalish yuborilmaydi: ERP uni o'zi aniqlaydi.
     *
     * @return array<string, string>
     */
    private function directionsByIp(): array
    {
        return Device::withoutGlobalScopes()
            ->whereNotNull('ip_address')
            ->get(['ip_address', 'type'])
            ->groupBy('ip_address')
            ->map(function (Collection $devices): ?string {
                $types = $devices->pluck('type')->map(fn ($type): int => (int) $type)->unique();

                if ($types->count() !== 1) {
                    return null;
                }

                return match ($types->first()) {
                    Device::TYPE_ENTRY => 'IN',
                    Device::TYPE_EXIT => 'OUT',
                    default => null,
                };
            })
            ->filter()
            ->all();
    }

    private function cutoff(): string
    {
        // ERP 45 kunlik chegarani o'z vaqtida tekshiradi: chegaradagi hodisa rad etilmasligi uchun 1 soat zaxira.
        return CarbonImmutable::now($this->timezone())
            ->subDays(self::MAX_AGE_DAYS)
            ->addHour()
            ->format('Y-m-d H:i:s');
    }

    private function timezone(): string
    {
        return (string) (config('hikvision.event_timezone') ?: config('app.timezone'));
    }
}
