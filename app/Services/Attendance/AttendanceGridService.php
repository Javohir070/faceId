<?php

namespace App\Services\Attendance;

use App\Http\Resources\EmployeeResource;
use App\Models\Employee;
use App\Models\Note;
use App\Models\Report;
use App\Models\User;
use App\Services\Reports\AttendanceCalculator;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Davomat jadvali: xodim × ish kuni kataklari va statistika. Faqat bazadan o‘qiydi.
 *
 * Qoidalar spec'da: docs/superpowers/specs/2026-10-23-attendance-grid-design.md
 */
class AttendanceGridService
{
    public const LUNCH_SECONDS = 3600;

    /** Statistikaga hissalar keshi necha soniya yashaydi (sahifa, qidiruv va filtr almashganda qayta ishlatiladi). */
    public const SUMMARY_TTL = 60;

    private const COUNTED = ['on_time', 'late', 'excused', 'absent'];

    /** Bitta xodimning statistikaga hissasi; tartibi keshdagi satr tartibi. */
    private const TOTALS = [...self::COUNTED, 'early', 'arrival_sum', 'arrival_count', 'worked', 'plan'];

    public function __construct(
        private readonly AttendanceCalculator $calculator,
    ) {}

    /**
     * @param  Collection<int, Employee>  $employees
     * @return array{rows: list<array<string, mixed>>, stats: array<string, mixed>}
     */
    public function build(Collection $employees, AttendancePeriod $period, CarbonInterface $now): array
    {
        $employees = EloquentCollection::make($employees->all())->loadMissing(['schedule', 'department:id,name']);
        $rows = [];
        $totals = [];

        foreach ($this->employeeDays($employees, $period, $now) as [$employee, $cells, $employeeTotals]) {
            if ($cells === null) {
                continue;
            }

            $totals[] = $employeeTotals;
            $rows[] = [
                'id' => $employee->id,
                'name' => $employee->name,
                'position' => $employee->position,
                'department' => [
                    'id' => (int) $employee->department_id,
                    'name' => (string) $employee->department?->name,
                ],
                'worked_seconds' => $employeeTotals['worked'],
                'worked' => self::formatDuration($employeeTotals['worked']),
                'cells' => $cells,
            ];
        }

        return [
            'rows' => $rows,
            'stats' => $this->stats($totals, $period, $now),
        ];
    }

    /**
     * Davomat sahifasi: statistika va bo‘lim sonlari filtrga mos barcha xodimlar bo‘yicha, kataklar esa faqat
     * joriy sahifadagi xodimlar uchun hisoblanadi — natija build() + array_slice bilan bir xil.
     *
     * Xodimlarning statistikaga hissasi foydalanuvchi ko‘radigan barcha xodimlar uchun bir marta hisoblanib, qisqa
     * muddat keshlanadi: sahifa, qidiruv va filtr almashganda butun jadval qayta hisoblanmaydi. Xodim, jadval yoki
     * izoh o‘zgarsa kesh qayta hisoblanadi (yangi ariza darhol ko‘rinadi); yangi o‘tishlar esa ko‘pi bilan
     * SUMMARY_TTL soniya kechikib statistikaga qo‘shiladi (sahifadagi kataklar doim yangi).
     *
     * @param  Builder<Employee>  $employees  filtrga mos xodimlar, jadvaldagi tartibda
     * @return array{rows: list<array<string, mixed>>, total: int, stats: array<string, mixed>, department_counts: array<int, int>}
     */
    public function page(Builder $employees, AttendancePeriod $period, CarbonInterface $now, User $user, int $page, int $perPage): array
    {
        $summaries = $this->cachedSummaries($period, $now, $user);

        // Davrda birorta amal qiladigan ish kuni bo‘lmagan xodimning jadvalda qatori yo‘q (build() dagi kabi).
        $visible = (clone $employees)->toBase()
            ->select(['employees.id', 'employees.department_id'])
            ->get()
            ->filter(fn (object $employee): bool => ($summaries[$employee->id] ?? null) !== null)
            ->values();

        $pageIds = $visible->slice(($page - 1) * $perPage, $perPage)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $position = array_flip($pageIds);
        $pageEmployees = $pageIds === []
            ? new EloquentCollection
            : Employee::query()
                ->with(['schedule', 'department:id,name'])
                ->whereKey($pageIds)
                ->get()
                ->sortBy(fn (Employee $employee): int => $position[$employee->id])
                ->values();

        return [
            'rows' => $this->build($pageEmployees, $period, $now)['rows'],
            'total' => $visible->count(),
            'stats' => $this->stats(
                $visible->map(fn (object $employee): array => $this->decodeTotals($summaries[$employee->id])),
                $period,
                $now,
            ),
            'department_counts' => $visible->countBy(fn (object $employee): int => (int) $employee->department_id)->all(),
        ];
    }

    /**
     * Bitta xodim-kun tafsiloti (kun oynasi uchun). Holat va vaqtlar build() dagi katak bilan bir xil.
     * $withFaces — yuz rasmi havolasi; u `admin.employees.face` orqali ochiladi, shuning uchun faqat Xodimlar ruxsati bilan.
     *
     * @return array<string, mixed>
     */
    public function day(Employee $employee, string $date, CarbonInterface $now, bool $withFaces = false): array
    {
        $employee->loadMissing(['schedule', 'department:id,name']);
        if ($withFaces) {
            $employee->loadMax('face', 'updated_at');
        }
        $period = AttendancePeriod::make('week', Carbon::parse($date));
        $row = $this->build(EloquentCollection::make([$employee]), $period, $now)['rows'][0] ?? null;
        $cell = collect($row['cells'] ?? [])->firstWhere('date', $date) ?? $this->emptyCell($date, 'inactive');
        $schedule = $this->scheduleInfo($employee);

        $punches = Report::query()
            ->with('device.category:id,name')
            ->where('employee_id', $employee->id)
            ->where('occurred_at', '>=', Carbon::parse($date)->format('Y-m-d H:i:s'))
            ->where('occurred_at', '<', Carbon::parse($date)->addDay()->addHours(12)->format('Y-m-d H:i:s'))
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (Report $report): bool => $this->calculator->workDate($report->occurred_at, $schedule['night']) === $date)
            ->map(fn (Report $report): array => [
                'time' => $report->occurred_at->format('H:i'),
                'type' => $report->type === Report::TYPE_ENTRY ? 'entry' : 'exit',
                'label' => $report->type === Report::TYPE_ENTRY ? 'Kirdi' : 'Chiqdi',
                'place' => $report->device === null
                    ? 'Noma’lum qurilma'
                    : implode(' · ', array_filter([$report->device->category?->name, $report->device->name])),
            ])
            ->values()
            ->all();

        $notes = Note::query()
            ->where('employee_id', $employee->id)
            ->whereDate('dt', $date)
            ->orderBy('id')
            ->get()
            ->map(fn (Note $note): array => [
                'id' => $note->id,
                'type' => $note->type->value,
                'type_label' => $note->type->label(),
                'note' => (string) $note->note,
            ])
            ->all();

        return [
            'employee' => [
                'id' => $employee->id,
                'name' => $employee->name,
                'position' => $employee->position,
                'face_url' => $withFaces
                    ? EmployeeResource::faceThumbnailUrl($employee->id, $employee->face_max_updated_at)
                    : null,
            ],
            'date' => $date,
            'status' => $cell['status'],
            'in' => $cell['in'],
            'out' => $cell['out'],
            'inside' => $cell['inside'],
            'worked' => self::formatDuration($cell['worked_seconds']),
            'schedule' => substr($schedule['enter'], 0, 5).'–'.substr($schedule['exit'], 0, 5),
            'punches' => $punches,
            'notes' => $notes,
        ];
    }

    public static function formatDuration(int $seconds): string
    {
        $seconds = max(0, $seconds);

        return sprintf('%d s %02d d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    }

    /**
     * @param  array{first_entry: ?int, last_exit: ?int, last_type: ?int}|null  $day  kunning yig‘ma o‘tishlari (timestamp)
     * @param  array{enter: string, exit: string, night: bool, grace: int, plan: int}  $schedule
     * @param  string  $today  xodim uchun bugungi ish kuni (tungi smenada siljitilgan)
     * @return array{public: array<string, mixed>, completed: bool, arrival: ?int}
     */
    private function cell(string $date, ?array $day, bool $hasNote, array $schedule, string $today, int $nowTs): array
    {
        if ($date > $today) {
            return ['public' => $this->emptyCell($date, 'future'), 'completed' => false, 'arrival' => null];
        }

        $timezone = date_default_timezone_get();
        $firstEntry = isset($day['first_entry']) ? Carbon::createFromTimestamp($day['first_entry'], $timezone) : null;
        $lastExit = isset($day['last_exit']) ? Carbon::createFromTimestamp($day['last_exit'], $timezone) : null;
        $isToday = $date === $today;
        $lastIsEntry = ($day['last_type'] ?? null) === Report::TYPE_ENTRY;
        // Bugungi kun faqat kelgan, oxirgi o‘tishi chiqish va jadvaldagi ketish vaqti o‘tgan bo‘lsa yakunlangan:
        // tushlikka chiqish raqamlarni kun davomida o‘stirib-tushirmasligi uchun.
        $completed = ! $isToday || (
            $firstEntry !== null
            && ($day['last_type'] ?? null) === Report::TYPE_EXIT
            && $nowTs >= $this->scheduledExitTimestamp($date, $schedule)
        );

        $status = match (true) {
            $hasNote => 'excused',
            $firstEntry !== null => $this->calculator->isLate($firstEntry, $schedule['enter'], $schedule['night'], $schedule['grace'])
                ? 'late'
                : 'on_time',
            ! $isToday => 'absent',
            default => 'pending',
        };

        $early = $completed
            && $firstEntry !== null
            && $lastExit !== null
            && $this->calculator->earlySeconds($lastExit, $schedule['exit'], $schedule['night']) > 0;

        $worked = $completed
            ? max(0, $this->calculator->workedSeconds($firstEntry, $lastExit) - self::LUNCH_SECONDS)
            : 0;

        $arrival = null;
        if ($firstEntry !== null) {
            $moment = $schedule['night'] ? $this->calculator->shiftMoment($firstEntry) : $firstEntry;
            $arrival = $moment->secondsSinceMidnight();
        }

        return [
            'public' => [
                'date' => $date,
                'status' => $status,
                'in' => $firstEntry?->format('H:i'),
                'out' => $lastExit?->format('H:i'),
                'inside' => $isToday && $lastIsEntry,
                'early' => $early,
                'worked_seconds' => $worked,
            ],
            'completed' => $completed,
            'arrival' => $arrival,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyCell(string $date, string $status): array
    {
        return [
            'date' => $date,
            'status' => $status,
            'in' => null,
            'out' => null,
            'inside' => false,
            'early' => false,
            'worked_seconds' => 0,
        ];
    }

    /**
     * Har xodim uchun: ish kunlari kataklari (davrda amal qiladigan kuni bo‘lmasa null) va statistikaga hissasi.
     *
     * @param  EloquentCollection<int, Employee>  $employees  `schedule` yuklangan bo‘lishi kerak
     * @return \Generator<int, array{0: Employee, 1: list<array<string, mixed>>|null, 2: array<string, int>}>
     */
    private function employeeDays(EloquentCollection $employees, AttendancePeriod $period, CarbonInterface $now): \Generator
    {
        $dates = $period->workDates();
        $nowTs = $now->getTimestamp();

        $punches = $this->punchesByEmployeeDate($employees, $period);
        $notes = $this->noteKeys($employees->modelKeys(), $period);

        foreach ($employees as $employee) {
            $schedule = $this->scheduleInfo($employee);
            // Tungi smenada "bugun" ham siljitiladi: soat 03:00 da kechagi smena hali davom etmoqda.
            $today = $this->calculator->workDate(Carbon::instance($now), $schedule['night']);
            $validFrom = $employee->valid_from_dt?->toDateString();
            $validTo = $employee->valid_to_dt?->toDateString();
            $cells = [];
            $hasValidDay = false;
            $totals = array_fill_keys(self::TOTALS, 0);

            foreach ($dates as $date) {
                if (($validFrom !== null && $date < $validFrom) || ($validTo !== null && $date > $validTo)) {
                    $cells[] = $this->emptyCell($date, 'inactive');

                    continue;
                }

                $hasValidDay = true;
                $cell = $this->cell(
                    $date,
                    $punches[$employee->id][$date] ?? null,
                    isset($notes[$employee->id.'|'.$date]),
                    $schedule,
                    $today,
                    $nowTs,
                );
                $cells[] = $cell['public'];

                if (in_array($cell['public']['status'], self::COUNTED, true)) {
                    $totals[$cell['public']['status']]++;
                }
                if ($cell['public']['early']) {
                    $totals['early']++;
                }
                if ($cell['arrival'] !== null) {
                    $totals['arrival_sum'] += $cell['arrival'];
                    $totals['arrival_count']++;
                }
                if ($cell['completed']) {
                    // secondsSinceMidnight() float qaytaradi; statistika butun soniyalarda.
                    $totals['plan'] += (int) $schedule['plan'];
                }
                $totals['worked'] += $cell['public']['worked_seconds'];
            }

            yield [$employee, $hasValidDay ? $cells : null, $totals];
        }
    }

    /**
     * Foydalanuvchi ko‘radigan barcha xodimlarning statistikaga hissasi (xodim id => decodeTotals() satri yoki null).
     *
     * @return array<int, string|null>
     */
    private function cachedSummaries(AttendancePeriod $period, CarbonInterface $now, User $user): array
    {
        // Kalit faqat ko‘rinish va davr turiga bog‘liq, sana va ma’lumot versiyasi qiymat ichida: bazadagi kesh
        // eskirgan qatorlarni o‘zi tozalamaydi, shuning uchun har tahrir yangi qator qoldirmasligi kerak.
        $scope = $user->isDepartmentScoped() ? 'department:'.($user->department_id ?? '-') : 'all';
        $key = 'attendance-grid:'.$scope.':'.$period->type;
        $version = implode('|', [$period->start->toDateString(), $period->end->toDateString(), $this->dataFingerprint()]);

        $cached = Cache::get($key);
        if (is_array($cached) && ($cached['version'] ?? null) === $version) {
            return $cached['summaries'];
        }

        $summaries = [];
        $employees = Employee::query()->with('schedule')->get();
        foreach ($this->employeeDays($employees, $period, $now) as [$employee, $cells, $totals]) {
            // Kesh yengil bo‘lsin: har xodimga bitta qisqa satr.
            $summaries[$employee->id] = $cells === null ? null : implode(',', $totals);
        }

        Cache::put($key, ['version' => $version, 'summaries' => $summaries], self::SUMMARY_TTL);

        return $summaries;
    }

    /**
     * @return array<string, int>
     */
    private function decodeTotals(string $encoded): array
    {
        return array_combine(self::TOTALS, array_map('intval', explode(',', $encoded)));
    }

    /**
     * Hissalarga ta’sir qiladigan ma’lumot (xodimning muddati va jadvali, jadval vaqtlari, izohlar) o‘zgarsa,
     * keshdagi hissalar qayta hisoblanadi. O‘tishlar bu yerga kirmaydi: ular har daqiqada keladi, ularni SUMMARY_TTL yangilaydi.
     */
    private function dataFingerprint(): string
    {
        $row = DB::query()
            ->selectSub(DB::table('employees')->selectRaw('count(*)'), 'employees')
            ->selectSub(DB::table('employees')->selectRaw('max(updated_at)'), 'employees_at')
            ->selectSub(DB::table('schedules')->selectRaw('max(updated_at)'), 'schedules_at')
            ->selectSub(DB::table('notes')->selectRaw('count(*)'), 'notes')
            ->selectSub(DB::table('notes')->selectRaw('max(updated_at)'), 'notes_at')
            ->first();

        return implode('|', (array) $row);
    }

    /**
     * @param  iterable<array<string, int>>  $totals  har xodimning hissasi
     * @return array<string, mixed>
     */
    private function stats(iterable $totals, AttendancePeriod $period, CarbonInterface $now): array
    {
        $sum = array_fill_keys(self::TOTALS, 0);
        foreach ($totals as $employeeTotals) {
            foreach (self::TOTALS as $key) {
                $sum[$key] += $employeeTotals[$key];
            }
        }

        $dates = $period->workDates();
        $today = $now->toDateString();
        $counts = array_intersect_key($sum, array_flip(self::COUNTED));
        $total = array_sum($counts);
        $percent = [];
        foreach (self::COUNTED as $key) {
            $percent[$key] = $total === 0 ? 0 : (int) round($counts[$key] * 100 / $total);
        }

        $avgArrival = null;
        if ($sum['arrival_count'] > 0) {
            $avg = (int) round($sum['arrival_sum'] / $sum['arrival_count']);
            $avgArrival = sprintf('%02d:%02d', intdiv($avg, 3600), intdiv($avg % 3600, 60));
        }

        return [
            'work_days' => count($dates),
            'elapsed_days' => count(array_filter($dates, fn (string $date): bool => $date <= $today)),
            'avg_arrival' => $avgArrival,
            ...$counts,
            'early' => $sum['early'],
            'percent' => $percent,
            'worked_seconds' => $sum['worked'],
            'worked' => self::formatDuration($sum['worked']),
            'plan_seconds' => $sum['plan'],
            'plan' => self::formatDuration($sum['plan']),
        ];
    }

    /**
     * @return array{enter: string, exit: string, night: bool, grace: int, plan: int}
     */
    private function scheduleInfo(Employee $employee): array
    {
        $enter = (string) $employee->schedule?->enter_time?->format('H:i:s');
        $exit = (string) $employee->schedule?->exit_time?->format('H:i:s');
        $night = $enter !== '' && $exit !== '' && $this->calculator->isNightShift($enter, $exit);

        $duration = 0;
        if ($enter !== '' && $exit !== '') {
            $duration = Carbon::parse($exit)->secondsSinceMidnight() - Carbon::parse($enter)->secondsSinceMidnight();
            if ($night) {
                $duration += 86400;
            }
        }

        return [
            'enter' => $enter ?: '00:00:00',
            'exit' => $exit ?: '23:59:59',
            'night' => $night,
            'grace' => (int) $employee->schedule?->late_grace_minutes,
            'plan' => max(0, $duration - self::LUNCH_SECONDS),
        ];
    }

    private function scheduledExitTimestamp(string $date, array $schedule): int
    {
        return (int) strtotime($date.' '.$schedule['exit']) + ($schedule['night'] ? 86400 : 0);
    }

    /**
     * Davr o‘tishlarini xodim va ish kuni (tungi smenada siljitilgan) bo‘yicha yig‘adi. Har o‘tish saqlanmaydi —
     * faqat birinchi kirish, oxirgi chiqish va oxirgi o‘tish turi (oy × 750 xodimda xotira tejaladi).
     *
     * @param  EloquentCollection<int, Employee>  $employees
     * @return array<int, array<string, array{first_entry: ?int, last_exit: ?int, last_type: ?int}>>
     */
    private function punchesByEmployeeDate(EloquentCollection $employees, AttendancePeriod $period): array
    {
        if ($employees->isEmpty()) {
            return [];
        }

        $night = [];
        foreach ($employees as $employee) {
            $night[$employee->id] = $this->scheduleInfo($employee)['night'];
        }

        $dates = array_flip($period->workDates());
        $map = [];

        // Tungi smena chiqishi ertasi kuni ertalab bo‘ladi — oxirgi kundan keyin 12 soat ham olinadi.
        $reports = Report::query()
            ->whereIn('employee_id', $employees->modelKeys())
            ->where('occurred_at', '>=', $period->start->format('Y-m-d H:i:s'))
            ->where('occurred_at', '<', $period->end->addDay()->startOfDay()->addHours(12)->format('Y-m-d H:i:s'))
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->toBase()
            ->select(['employee_id', 'type', 'occurred_at'])
            ->cursor();

        foreach ($reports as $report) {
            $employeeId = (int) $report->employee_id;
            $timestamp = (int) strtotime((string) $report->occurred_at);
            // AttendanceCalculator::workDate() bilan bir xil: tungi smenada vaqt 12 soat orqaga suriladi.
            $date = date('Y-m-d', ($night[$employeeId] ?? false) ? $timestamp - 43200 : $timestamp);

            if (! isset($dates[$date])) {
                continue;
            }

            $type = (int) $report->type;
            $day = $map[$employeeId][$date] ?? ['first_entry' => null, 'last_exit' => null, 'last_type' => null];
            if ($type === Report::TYPE_ENTRY) {
                $day['first_entry'] ??= $timestamp;
            } elseif ($type === Report::TYPE_EXIT) {
                $day['last_exit'] = $timestamp;
            }
            $day['last_type'] = $type;
            $map[$employeeId][$date] = $day;
        }

        return $map;
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array<string, true>
     */
    private function noteKeys(array $employeeIds, AttendancePeriod $period): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $keys = [];
        $notes = Note::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('dt', '>=', $period->start->toDateString())
            ->whereDate('dt', '<=', $period->end->toDateString())
            ->get(['employee_id', 'dt']);

        foreach ($notes as $note) {
            $keys[$note->employee_id.'|'.$note->dt?->toDateString()] = true;
        }

        return $keys;
    }
}
