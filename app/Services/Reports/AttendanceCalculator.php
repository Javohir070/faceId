<?php

namespace App\Services\Reports;

use Carbon\Carbon;

class AttendanceCalculator
{
    public function isNightShift(string $enterTime, string $exitTime): bool
    {
        return $this->normalizeTime($enterTime) > $this->normalizeTime($exitTime);
    }

    public function shiftMoment(Carbon $occurredAt): Carbon
    {
        return $occurredAt->copy()->subHours(12);
    }

    public function workDate(Carbon $occurredAt, bool $nightShift): string
    {
        $moment = $nightShift ? $this->shiftMoment($occurredAt) : $occurredAt;

        return $moment->toDateString();
    }

    public function lateSeconds(Carbon $firstEntry, string $enterTime, bool $nightShift): int
    {
        $actual = $nightShift ? $this->shiftMoment($firstEntry) : $firstEntry;
        $diff = $actual->getTimestamp() - $this->scheduledTimestampOnSameDay($actual, $enterTime, $nightShift);

        return $diff > 0 ? $diff : 0;
    }

    /**
     * Jadvaldagi kechikishga ruxsat ichida kelgan xodim kechikkan emas. Ruxsat faqat chegara: undan keyin
     * kelganning kechikishi baribir kirish vaqtidan hisoblanadi (lateSeconds()).
     */
    public function isLate(Carbon $firstEntry, string $enterTime, bool $nightShift, int $graceMinutes = 0): bool
    {
        return $this->lateSeconds($firstEntry, $enterTime, $nightShift) > max(0, $graceMinutes) * 60;
    }

    public function earlySeconds(Carbon $lastExit, string $exitTime, bool $nightShift): int
    {
        $actual = $nightShift ? $this->shiftMoment($lastExit) : $lastExit;
        $diff = $this->scheduledTimestampOnSameDay($actual, $exitTime, $nightShift) - $actual->getTimestamp();

        return $diff > 0 ? $diff : 0;
    }

    public function workedSeconds(?Carbon $firstEntry, ?Carbon $lastExit): int
    {
        if ($firstEntry === null || $lastExit === null) {
            return 0;
        }

        $seconds = $lastExit->getTimestamp() - $firstEntry->getTimestamp();

        return $seconds > 0 ? $seconds : 0;
    }

    /**
     * Jadvaldagi vaqtning shu kundagi timestampi (tungi smenada vaqt ham 12 soat suriladi). Davomat jadvali
     * buni har katak uchun chaqiradi: Carbon obyektlari yaratilmaydi, oddiy arifmetika va strtotime.
     */
    private function scheduledTimestampOnSameDay(Carbon $reference, string $time, bool $nightShift): int
    {
        $normalized = $this->normalizeTime($time);

        if ($nightShift) {
            [$hours, $minutes, $seconds] = array_map('intval', explode(':', $normalized));
            $shifted = ($hours * 3600 + $minutes * 60 + $seconds - 43200 + 86400) % 86400;
            $normalized = sprintf('%02d:%02d:%02d', intdiv($shifted, 3600), intdiv($shifted % 3600, 60), $shifted % 60);
        }

        return (int) strtotime($reference->toDateString().' '.$normalized);
    }

    private function normalizeTime(string $time): string
    {
        if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $time) === 1) {
            return $time;
        }

        if (preg_match('/^\d{2}:\d{2}$/', $time) === 1) {
            return $time.':00';
        }

        return Carbon::parse($time)->format('H:i:s');
    }
}
