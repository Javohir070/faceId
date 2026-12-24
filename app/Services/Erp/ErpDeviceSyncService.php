<?php

namespace App\Services\Erp;

use App\Models\Device;
use App\Models\ErpDeviceSync;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Qurilmalarni ERP'da ro'yxatga oladi: PUT {url}/ext/att/v1/devices/{externalDeviceId}.
 *
 * externalDeviceId — terminal IP'si, hodisalardagi deviceExternalId bilan bir xil (ErpAttendancePushService).
 * Qurilma yaratilsa, nomi, IP'si, turi yoki toifasi o'zgarsa yoki o'chirilsa, erp_device_syncs ga belgi qo'yiladi
 * (Device modeli hodisalari); erp:sync-devices har daqiqa belgilanganlarni yuboradi. Birinchi ishga tushishda
 * hali yuborilmagan barcha qurilmalar qo'shiladi. IP'da qurilma qolmasa (o'chirilgan yoki IP o'zgargan),
 * ERP'da u DISABLED bo'ladi. Bir IP ortida bir nechta terminal bo'lsa (NAT), ular ERP'da bitta qurilma.
 *
 * Faqat ERP_ATT_DEPARTMENT_ID bo'limi xodimlari o'tgan terminallar yuboriladi: kalit bitta tashkilotniki, boshqa
 * tashkilotlarning terminallari unga ko'rinmasin. Qolganlari belgilangancha, birinchi o'tishgacha kutadi.
 */
class ErpDeviceSyncService
{
    public const BACKOFF_CHANNEL = 'devices';

    /** Kalit uchun daqiqasiga 60 so'rov chegarasining yarmi: hodisalarga ham joy qolsin. */
    public const MAX_PER_RUN = 30;

    public const TIME_BUDGET_SECONDS = 40;

    /** Rad etilgan qurilma uchun eng uzoq kutish (daqiqa). */
    private const MAX_RETRY_MINUTES = 1440;

    /** ERP'dagi qurilmaga ta'sir qiladigan maydonlar. */
    private const TRACKED = ['name', 'ip_address', 'type', 'category_id'];

    public function __construct(
        private readonly ErpClient $client,
        private readonly ErpBackoff $backoff,
        private readonly ErpAttendancePushService $attendance,
    ) {}

    public function isEnabled(): bool
    {
        return $this->attendance->isEnabled() && (bool) config('services.erp_att.sync_devices', true);
    }

    public function deviceCreated(Device $device): void
    {
        $this->mark($device->ip_address, $device->name);
    }

    /** `updated` hodisasida getOriginal() hali eski qiymatni beradi. */
    public function deviceUpdated(Device $device): void
    {
        if (! $device->wasChanged(self::TRACKED)) {
            return;
        }

        $this->mark($device->ip_address, $device->name);

        if ($device->wasChanged('ip_address')) {
            $this->mark($device->getOriginal('ip_address'), $device->getOriginal('name'));
        }
    }

    public function deviceDeleted(Device $device): void
    {
        $this->mark($device->ip_address, $device->name);
    }

    /**
     * @return array{sent: int, failed: int, waiting: bool}
     */
    public function sync(bool $force = false): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'waiting' => false];

        if (! $this->isEnabled()) {
            return $result;
        }

        if (! $force && ! $this->backoff->ready(self::BACKOFF_CHANNEL)) {
            $result['waiting'] = true;

            return $result;
        }

        $this->seed();
        $startedAt = microtime(true);

        $rows = ErpDeviceSync::query()
            ->whereNull('synced_at')
            ->whereIn('external_id', $this->attendance->passes()->distinct()->pluck('device_ip'))
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('id')
            ->limit(self::MAX_PER_RUN)
            ->get();

        foreach ($rows as $row) {
            if (microtime(true) - $startedAt >= self::TIME_BUDGET_SECONDS) {
                break;
            }

            $outcome = $this->send($row);

            if ($outcome === 'ok') {
                $result['sent']++;

                continue;
            }

            $result['failed']++;

            if ($outcome === 'stop') {
                break;
            }
        }

        return $result;
    }

    /** ERP yo'nalishi: hammasi kirish → IN, hammasi chiqish → OUT, aks holda BOTH. */
    public static function direction(Collection $devices): string
    {
        $types = $devices->pluck('type')->map(fn ($type): int => (int) $type)->unique();

        if ($types->count() === 1) {
            return match ($types->first()) {
                Device::TYPE_ENTRY => 'IN',
                Device::TYPE_EXIT => 'OUT',
                default => 'BOTH',
            };
        }

        return 'BOTH';
    }

    private function mark(?string $ip, ?string $name): void
    {
        $ip = trim((string) $ip);

        if ($ip === '') {
            return;
        }

        // Qurilmani saqlash ERP tufayli hech qachon buzilmasin (masalan, migratsiya hali ishlamagan bo'lsa).
        try {
            $row = ErpDeviceSync::query()->firstOrNew(['external_id' => $ip]);
            $row->fill([
                'name' => filled($name) ? $name : $row->name,
                'synced_at' => null,
                'attempts' => 0,
                'next_attempt_at' => null,
                'last_error' => null,
            ])->save();
        } catch (Throwable $exception) {
            Log::warning('ERP qurilma: sinxronlash uchun belgilab bo\'lmadi.', [
                'device_ip' => $ip,
                'error' => class_basename($exception),
            ]);
        }
    }

    /** Hali ERP'ga yuborilmagan (jadvalda yo'q) IP'lar: birinchi ishga tushishda hamma qurilma. */
    private function seed(): void
    {
        $known = ErpDeviceSync::query()->pluck('external_id')->flip();

        Device::withoutGlobalScopes()
            ->whereNotNull('ip_address')
            ->where('ip_address', '!=', '')
            ->orderBy('id')
            ->get(['id', 'ip_address', 'name'])
            ->unique('ip_address')
            ->reject(fn (Device $device): bool => $known->has($device->ip_address))
            ->each(fn (Device $device) => ErpDeviceSync::query()->create([
                'external_id' => $device->ip_address,
                'name' => $device->name,
            ]));
    }

    /**
     * @return 'ok'|'skip'|'stop'
     */
    private function send(ErpDeviceSync $row): string
    {
        $body = $this->body($row);

        try {
            $response = $this->client->put('devices/'.rawurlencode($row->external_id), $body);
        } catch (ConnectionException) {
            Log::warning('ERP qurilma: ERP bilan aloqa yo\'q, keyinroq qayta yuboriladi.', ['device_ip' => $row->external_id]);
            $this->backoff->fail(self::BACKOFF_CHANNEL);

            return 'stop';
        }

        if ($response->successful()) {
            $row->fill([
                'synced_at' => now(),
                'attempts' => 0,
                'next_attempt_at' => null,
                'last_error' => null,
            ])->save();
            $this->backoff->succeed(self::BACKOFF_CHANNEL);

            return 'ok';
        }

        $status = $response->status();
        $context = ['device_ip' => $row->external_id, 'status' => $status, 'code' => ErpClient::errorCode($response)];

        if (in_array($status, [401, 403], true)) {
            Log::error('ERP qurilma: kalit qabul qilinmadi (ERP_ATT_KEY tashkilot shlyuz kaliti bo\'lishi kerak).', $context);
            $this->backoff->fail(self::BACKOFF_CHANNEL);

            return 'stop';
        }

        if ($status === 429 || $response->serverError()) {
            Log::warning('ERP qurilma: ERP hozir qabul qilmadi, keyinroq qayta yuboriladi.', $context);
            $this->backoff->fail(self::BACKOFF_CHANNEL, $status === 429 ? ErpClient::retryAfterSeconds($response) : null);

            return 'stop';
        }

        // 422 va boshqa 4xx: shu qurilmaning ma'lumoti xato, boshqalari davom etadi.
        $attempts = $row->attempts + 1;
        $row->fill([
            'attempts' => $attempts,
            'next_attempt_at' => now()->addMinutes(min(2 ** min($attempts - 1, 11), self::MAX_RETRY_MINUTES)),
            'last_error' => mb_substr((string) ($context['code'] ?? $status), 0, 64),
        ])->save();
        Log::error('ERP qurilma: ERP qurilmani qabul qilmadi.', $context);

        return 'skip';
    }

    /**
     * @return array<string, mixed>
     */
    private function body(ErpDeviceSync $row): array
    {
        $devices = Device::withoutGlobalScopes()
            ->with('category')
            ->where('ip_address', $row->external_id)
            ->orderBy('id')
            ->get();

        if ($devices->isEmpty()) {
            return [
                'name' => $row->name ?: $row->external_id,
                'kind' => 'FACE_TERMINAL',
                'direction' => 'BOTH',
                'status' => 'DISABLED',
            ];
        }

        $name = mb_substr($devices->pluck('name')->filter()->unique()->implode(' / '), 0, 255) ?: $row->external_id;
        $location = $devices->map(fn (Device $device): ?string => $device->category?->name)->filter()->unique()->implode(', ');

        if ($row->name !== $name) {
            $row->name = $name;
            $row->save();
        }

        $body = [
            'name' => $name,
            'kind' => 'FACE_TERMINAL',
            'direction' => self::direction($devices),
            'status' => 'ACTIVE',
        ];

        if ($location !== '') {
            $body['location'] = mb_substr($location, 0, 255);
        }

        return $body;
    }
}
