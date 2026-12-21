<?php

namespace App\Services\Erp;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * ERP javob bermasa, 401 yoki 429 qaytarsa, shu yo'nalish (events, devices, employees) bir muddat to'xtaydi:
 * 1, 2, 4, 8, 16, 30 daqiqa; 429 da ERP aytgan vaqt. Muvaffaqiyatli so'rovdan keyin hisob nolga tushadi.
 * Holat keshda: production'da `database` store, shu sabab jarayonlar o'rtasida umumiy.
 */
class ErpBackoff
{
    public const MAX_DELAY_MINUTES = 30;

    public function ready(string $channel): bool
    {
        $until = Cache::get($this->key($channel, 'until'));

        return $until === null || CarbonImmutable::now()->getTimestamp() >= (int) $until;
    }

    /** Keyingi urinish vaqti (o'tgan bo'lsa null). */
    public function until(string $channel): ?CarbonImmutable
    {
        $until = Cache::get($this->key($channel, 'until'));

        return $until !== null && (int) $until > CarbonImmutable::now()->getTimestamp()
            ? CarbonImmutable::createFromTimestamp((int) $until)
            : null;
    }

    public function fail(string $channel, ?int $retryAfterSeconds = null): void
    {
        $failures = (int) Cache::get($this->key($channel, 'failures'), 0) + 1;
        $seconds = $retryAfterSeconds !== null
            ? max(60, min($retryAfterSeconds, self::MAX_DELAY_MINUTES * 60))
            : min(2 ** ($failures - 1), self::MAX_DELAY_MINUTES) * 60;

        Cache::put($this->key($channel, 'failures'), $failures, now()->addDay());
        Cache::put($this->key($channel, 'until'), CarbonImmutable::now()->addSeconds($seconds)->getTimestamp(), now()->addDay());
    }

    public function succeed(string $channel): void
    {
        Cache::forget($this->key($channel, 'failures'));
        Cache::forget($this->key($channel, 'until'));
    }

    private function key(string $channel, string $name): string
    {
        return "erp:backoff:{$channel}:{$name}";
    }
}
