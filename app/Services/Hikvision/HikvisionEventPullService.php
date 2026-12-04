<?php

namespace App\Services\Hikvision;

use App\Exceptions\HikvisionConnectionException;
use App\Models\AccessControllerEvent;
use App\Models\Device;
use App\Services\ReportService;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class HikvisionEventPullService
{
    /** Ko‘p Hikvision qurilmalar maxResults ni 30 ga kesadi. */
    private const MAX_RESULTS_PER_PAGE = 30;

    /** Bir qurilma / bir so‘rov uchun xavfsizlik limiti (sahifa emas — event soni). */
    private const MAX_EVENTS_PER_DEVICE = 100000;

    /** Belgi hali yo‘q qurilmada shuncha kun orqaga qaraladi. */
    private const FIRST_PULL_LOOKBACK_DAYS = 3;

    /** Qurilma soatidagi kichik farq uchun oldingi oraliq bilan ustma-ust olinadi. */
    private const PULL_OVERLAP_MINUTES = 5;

    /**
     * Qo‘lda tortishda bitta so‘rovning vaqt chegarasi. Nginx odatda 60 soniya kutadi; chegara sahifalar orasida
     * tekshiriladi, shuning uchun oxirgi sahifaga (ulanish + javob) joy qoldirilgan.
     */
    private const MANUAL_PULL_SECONDS = 20;

    public function __construct(
        private readonly IsapiClient $client,
        private readonly ReportService $reportService,
        private readonly HikvisionDeviceService $deviceService,
    ) {}

    /**
     * @return array{imported:int, skipped:int, failed:int}
     */
    public function pullAllDevices(): array
    {
        $imported = 0;
        $skipped = 0;
        $failed = 0;

        Device::query()
            ->where('is_online', true)
            ->orderBy('id')
            ->each(function (Device $device) use (&$imported, &$skipped, &$failed): void {
                try {
                    $result = $this->pullDevice($device);
                    $imported += $result['imported'];
                    $skipped += $result['skipped'];
                } catch (\Throwable $exception) {
                    $failed++;
                    Log::warning('Hikvision: eventlarni tortib olishda xatolik', [
                        'device_id' => $device->id,
                        'message' => $exception->getMessage(),
                    ]);
                }
            });

        if ($imported > 0) {
            Log::info('Hikvision: eventlar tortib olindi', [
                'imported' => $imported,
                'skipped' => $skipped,
                'failed' => $failed,
            ]);
        }

        return compact('imported', 'skipped', 'failed');
    }

    /**
     * Qo‘lda tortish: bitta qurilmaning bitta kuni. Ko‘p kun × qurilma bitta so‘rovda tortilsa, nginx 504 qaytarardi.
     * Kun MANUAL_PULL_SECONDS ga sig‘masa `next_position` qaytadi va sahifa shu joydan davom ettiradi.
     *
     * @return array{status:'success'|'failed', device_id:int, device_name:string, device_ip:?string, date:string, imported:int, duplicates:int, invalid:int, next_position:?int, message:?string}
     */
    public function pullDay(Device $device, Carbon $date, int $position = 0): array
    {
        $answer = [
            'status' => 'failed',
            'device_id' => $device->id,
            'device_name' => $device->name,
            'device_ip' => $device->ip_address,
            'date' => $date->toDateString(),
            'imported' => 0,
            'duplicates' => 0,
            'invalid' => 0,
            'next_position' => null,
            'message' => null,
        ];

        if (! $device->hasIsapiCredentials()) {
            return [...$answer, 'message' => 'Login/parol sozlanmagan'];
        }

        try {
            $result = $this->pullDeviceRange(
                $device,
                $date->copy()->startOfDay(),
                $date->copy()->endOfDay(),
                position: $position,
                maxSeconds: self::MANUAL_PULL_SECONDS,
            );
        } catch (\Throwable $exception) {
            Log::warning('Hikvision: qo‘lda event tortishda xatolik', [
                'device_id' => $device->id,
                'date' => $answer['date'],
                'position' => $position,
                'message' => $exception->getMessage(),
            ]);

            return [...$answer, 'message' => Str::limit($exception->getMessage(), 250)];
        }

        if ($result['imported'] > 0) {
            Log::info('Hikvision: qo‘lda eventlar tortib olindi', [
                'device_id' => $device->id,
                'date' => $answer['date'],
                'imported' => $result['imported'],
            ]);
        }

        return [
            ...$answer,
            'status' => 'success',
            'imported' => $result['imported'],
            'duplicates' => $result['skipped_duplicate'],
            'invalid' => $result['skipped_invalid'],
            'next_position' => $result['next_position'],
        ];
    }

    /**
     * @return array{imported:int, skipped:int, skipped_duplicate:int, skipped_invalid:int, truncated:bool}
     */
    public function pullDevice(Device $device): array
    {
        if (! $device->hasIsapiCredentials()) {
            return [
                'imported' => 0,
                'skipped' => 0,
                'skipped_duplicate' => 0,
                'skipped_invalid' => 0,
                'truncated' => false,
            ];
        }

        $startTime = $this->pullStart($device);
        $endTime = $this->resolveDeviceNow($device);

        if ($endTime->lessThanOrEqualTo($startTime)) {
            $startTime = $endTime->copy()->subDay();
        }

        $result = $this->pullDeviceRange($device, $startTime, $endTime);

        // Belgi faqat oraliq oxirigacha o‘qilganda suriladi; xato bo‘lsa pullDeviceRange exception tashlaydi.
        if (! $result['truncated']) {
            $device->forceFill([
                'events_pulled_until' => $endTime->copy()->setTimezone($this->eventTimezone())->format('Y-m-d H:i:s'),
            ])->save();
        }

        return $result;
    }

    /**
     * Faqat bugungi yangi eventlar — jonli monitor uchun tez-tez chaqiriladi.
     * alertStream qurilmada to‘planib qolgan eski eventlarni yuborayotgan paytda ham
     * bugungi o‘tishlar kechikmasligi uchun.
     *
     * @return array{imported:int, skipped:int, skipped_duplicate:int, skipped_invalid:int, truncated:bool}
     */
    public function pullToday(Device $device): array
    {
        $dayStart = now()->startOfDay();

        $lastToday = AccessControllerEvent::query()
            ->where('device_ip', $device->ip_address)
            ->where('event_time', '>=', $dayStart)
            ->max('event_time');

        $startTime = $lastToday !== null
            ? Carbon::parse($lastToday)->subSeconds(5)
            : $dayStart;

        // Qurilma soati serverdan oldinda bo‘lishi mumkin — yuqori chegara keng olinadi.
        return $this->pullDeviceRange($device, $startTime, now()->addDay());
    }

    /**
     * @param  (\Closure(string, string, string): void)|null  $inspect  har bir odamli event uchun: raqam, Toshkent vaqti (Y-m-d H:i:s), natija
     * @param  int  $position  oldingi chaqiruv qaytargan `next_position` (shu oraliq uchun)
     * @param  int|null  $maxSeconds  shu vaqtdan keyin sahifalar orasida to‘xtaydi; null — oxirigacha o‘qiydi
     * @return array{imported:int, skipped:int, skipped_duplicate:int, skipped_invalid:int, truncated:bool, next_position:?int}
     */
    public function pullDeviceRange(
        Device $device,
        Carbon $startTime,
        Carbon $endTime,
        ?\Closure $inspect = null,
        int $position = 0,
        ?int $maxSeconds = null,
    ): array {
        if ($endTime->lessThan($startTime)) {
            return [
                'imported' => 0,
                'skipped' => 0,
                'skipped_duplicate' => 0,
                'skipped_invalid' => 0,
                'truncated' => false,
                'next_position' => null,
            ];
        }

        $imported = 0;
        $skippedDuplicate = 0;
        $skippedInvalid = 0;
        $processed = 0;
        $truncated = false;
        $nextPosition = null;
        $status = '';
        $startedAt = now();
        // Hikvision pagination: bir xil searchID + o‘sib boruvchi searchResultPosition.
        $searchId = sprintf('biocontrol-%d-%s', $device->id, $startTime->format('YmdHis'));

        while ($processed < self::MAX_EVENTS_PER_DEVICE) {
            $response = $this->fetchAcsEvents($device, $startTime, $endTime, $position, $searchId);
            $payload = $response->json();
            $items = $this->normalizeInfoList(data_get($payload, 'AcsEvent.InfoList', []));
            $status = (string) data_get($payload, 'AcsEvent.responseStatusStrg', '');
            $totalMatches = (int) data_get($payload, 'AcsEvent.totalMatches', 0);

            foreach ($items as $item) {
                $outcome = $this->importEventItem($device, $item);

                if ($inspect !== null) {
                    $employeeNo = $this->itemEmployeeNo($item);
                    $eventTime = data_get($item, 'time') ?? data_get($item, 'dateTime');

                    if ($employeeNo !== '' && $eventTime) {
                        $inspect($employeeNo, ReportService::localEventTime($eventTime), $outcome);
                    }
                }

                if ($outcome === 'imported') {
                    $imported++;
                } elseif ($outcome === 'duplicate') {
                    $skippedDuplicate++;
                } else {
                    $skippedInvalid++;
                }
                $processed++;
            }

            $matchCount = count($items);
            if ($matchCount === 0 || $status !== 'MORE') {
                break;
            }

            $position += $matchCount;

            if ($totalMatches > 0 && $position >= $totalMatches) {
                break;
            }

            if ($maxSeconds !== null && $startedAt->diffInSeconds(now()) >= $maxSeconds) {
                $nextPosition = $position;
                break;
            }
        }

        if ($status === 'MORE' && $processed >= self::MAX_EVENTS_PER_DEVICE) {
            $truncated = true;
            Log::warning('Hikvision: event tortish limiti yetdi', [
                'device_id' => $device->id,
                'processed' => $processed,
                'start' => $startTime->toDateTimeString(),
                'end' => $endTime->toDateTimeString(),
            ]);
        }

        return [
            'imported' => $imported,
            'skipped' => $skippedDuplicate + $skippedInvalid,
            'skipped_duplicate' => $skippedDuplicate,
            'skipped_invalid' => $skippedInvalid,
            'truncated' => $truncated,
            'next_position' => $nextPosition,
        ];
    }

    /**
     * @return Response
     */
    private function fetchAcsEvents(
        Device $device,
        Carbon $startTime,
        Carbon $endTime,
        int $position,
        string $searchId,
    ) {
        try {
            $response = $this->client->request(
                $device,
                'POST',
                '/ISAPI/AccessControl/AcsEvent',
                ['format' => 'json'],
                [
                    'AcsEventCond' => [
                        'searchID' => $searchId,
                        'searchResultPosition' => $position,
                        'maxResults' => self::MAX_RESULTS_PER_PAGE,
                        // major=5: AccessControllerEvent; minor=0: barcha turlar
                        // (identifikatorsiz eshik eventlari import qilinmaydi).
                        'major' => 5,
                        'minor' => 0,
                        'startTime' => $startTime->format('Y-m-d\TH:i:sP'),
                        'endTime' => $endTime->format('Y-m-d\TH:i:sP'),
                    ],
                ],
            );
        } catch (ConnectionException $exception) {
            throw HikvisionConnectionException::fromThrowable($device, $exception);
        }

        if ($response->failed()) {
            throw new \RuntimeException(
                'AcsEvent javob bermadi: HTTP '.$response->status().' — '.$response->body(),
                $response->status(),
            );
        }

        return $response;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeInfoList(mixed $items): array
    {
        if (! is_array($items) || $items === []) {
            return [];
        }

        if (array_key_exists('employeeNoString', $items) || array_key_exists('major', $items)) {
            return [$items];
        }

        return array_values(array_filter($items, 'is_array'));
    }

    /**
     * @param  array<string, mixed>  $item
     * @return 'imported'|'duplicate'|'invalid'
     */
    private function importEventItem(Device $device, array $item): string
    {
        $employeeNo = $this->itemEmployeeNo($item);
        $cardNo = (string) (data_get($item, 'cardNo') ?? '');
        $name = (string) (data_get($item, 'name') ?? '');

        if ($employeeNo === '' && $name === '') {
            return 'invalid';
        }

        $eventTime = data_get($item, 'time') ?? data_get($item, 'dateTime');

        if (! $eventTime) {
            return 'invalid';
        }

        $parsedTime = ReportService::localEventTime($eventTime);

        if ($employeeNo !== '' && $this->eventAlreadyStored($device, $employeeNo, $parsedTime)) {
            return 'duplicate';
        }

        $payload = [
            'ipAddress' => $device->ip_address,
            'dateTime' => Carbon::parse($eventTime)->toIso8601String(),
            'AccessControllerEvent' => [
                'employeeNoString' => $employeeNo !== '' ? $employeeNo : null,
                'cardNo' => $cardNo !== '' ? $cardNo : null,
                'name' => $name !== '' ? $name : null,
                'majorEventType' => data_get($item, 'major'),
                'subEventType' => data_get($item, 'minor'),
                'currentVerifyMode' => data_get($item, 'currentVerifyMode', 'face'),
                'attendanceStatus' => data_get($item, 'attendanceStatus'),
            ],
        ];

        $report = $this->reportService->createFromWebhookPayload($payload, $device);

        // Xom event muddati o‘tib o‘chirilgan kunda ham kirish-chiqish reports da qoladi: u qayta "import" emas.
        return $report?->wasRecentlyCreated ? 'imported' : 'duplicate';
    }

    private function eventAlreadyStored(Device $device, string $employeeNo, string $eventTime): bool
    {
        return AccessControllerEvent::query()
            ->where('device_ip', $device->ip_address)
            ->where('employee_no', $employeeNo)
            ->where('event_time', $eventTime)
            ->exists();
    }

    /**
     * Zaxira tortish qurilmadan oxirgi marta to‘liq o‘qilgan joydan davom etadi. Eng yangi eventga qaralmaydi:
     * internet tiklangach alertStream yoki webhook yangi eventni birinchi yozsa, uzilish paytidagilar
     * o‘tkazib yuborilardi. IP bo‘yicha ham emas: NAT ortidagi bir nechta terminal bitta IP’da bo‘lishi mumkin.
     */
    private function pullStart(Device $device): Carbon
    {
        $pulledUntil = $device->getRawOriginal('events_pulled_until');

        if ($pulledUntil === null) {
            // Birinchi marta: oxirgi kunlar qayta ko‘riladi, takrorlar yozilmaydi.
            return now()->subDays(self::FIRST_PULL_LOOKBACK_DAYS);
        }

        return Carbon::parse((string) $pulledUntil, $this->eventTimezone())->subMinutes(self::PULL_OVERLAP_MINUTES);
    }

    /**
     * Terminal odamni employeeNo (JSHSHIR) bilan, ba’zan faqat karta raqami bilan yuboradi.
     *
     * @param  array<string, mixed>  $item
     */
    private function itemEmployeeNo(array $item): string
    {
        $employeeNo = (string) (data_get($item, 'employeeNoString') ?? data_get($item, 'employeeNo') ?? '');

        return $employeeNo !== '' ? $employeeNo : (string) (data_get($item, 'cardNo') ?? '');
    }

    private function eventTimezone(): string
    {
        return (string) config('hikvision.event_timezone', config('app.timezone'));
    }

    private function resolveDeviceNow(Device $device): Carbon
    {
        try {
            $info = $this->deviceService->getDeviceInfo($device);
            $localTime = data_get($info, 'DeviceInfo.localTime')
                ?? data_get($info, 'localTime');

            if (is_string($localTime) && $localTime !== '') {
                return Carbon::parse($localTime);
            }
        } catch (\Throwable) {
            // Qurilma vaqtini o‘qib bo‘lmadi — server vaqtidan foydalanamiz.
        }

        return now();
    }
}
