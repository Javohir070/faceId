<?php

namespace App\Services;

use App\Enums\AttendanceReportType;
use App\Enums\NoteType;
use App\Models\Employee;
use App\Models\Note;
use App\Models\Report;
use App\Services\Reports\AttendanceCalculator;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

class ReportQueryService
{
    public function __construct(
        private readonly AttendanceCalculator $calculator,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array{key: string, label: string}>
     */
    public function columns(array $filters): array
    {
        $type = $this->resolveType($filters);

        return match ($type) {
            AttendanceReportType::Late => [
                ['key' => 'employee_name', 'label' => 'Ism'],
                ['key' => 'group_name', 'label' => 'Guruh'],
                ['key' => 'position', 'label' => 'Lavozim'],
                ['key' => 'date', 'label' => 'Sana'],
                ['key' => 'time', 'label' => 'Vaqt'],
                ['key' => 'late', 'label' => 'Kechikish'],
                ['key' => 'reason', 'label' => 'Sabab'],
            ],
            AttendanceReportType::LeftEarly => [
                ['key' => 'employee_name', 'label' => 'Ism'],
                ['key' => 'group_name', 'label' => 'Guruh'],
                ['key' => 'position', 'label' => 'Lavozim'],
                ['key' => 'date', 'label' => 'Sana'],
                ['key' => 'time', 'label' => 'Vaqt'],
                ['key' => 'early', 'label' => 'Erta'],
                ['key' => 'reason', 'label' => 'Sabab'],
            ],
            AttendanceReportType::Present => [
                ['key' => 'employee_name', 'label' => 'Ism'],
                ['key' => 'group_name', 'label' => 'Guruh'],
                ['key' => 'position', 'label' => 'Lavozim'],
                ['key' => 'date', 'label' => 'Sana'],
            ],
            AttendanceReportType::Absent => [
                ['key' => 'employee_name', 'label' => 'Ism'],
                ['key' => 'group_name', 'label' => 'Guruh'],
                ['key' => 'position', 'label' => 'Lavozim'],
                ['key' => 'date', 'label' => 'Sana'],
                ['key' => 'reason', 'label' => 'Sabab'],
            ],
            AttendanceReportType::WorkTime => $this->workTimeColumns($filters),
            AttendanceReportType::Individual => [
                ['key' => 'employee_name', 'label' => 'Ism'],
                ['key' => 'group_name', 'label' => 'Guruh'],
                ['key' => 'position', 'label' => 'Lavozim'],
                ['key' => 'date', 'label' => 'Sana'],
                ['key' => 'check_in', 'label' => 'Kirish'],
                ['key' => 'check_out', 'label' => 'Chiqish'],
            ],
            default => [
                ['key' => 'employee_name', 'label' => 'Ism'],
                ['key' => 'group_name', 'label' => 'Guruh'],
                ['key' => 'position', 'label' => 'Lavozim'],
                ['key' => 'device_name', 'label' => 'Qurilma'],
                ['key' => 'type_label', 'label' => 'Tur'],
                ['key' => 'occurred_at', 'label' => 'Sana va vaqt'],
            ],
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $type = $this->resolveType($filters);

        if ($type === null || $type === AttendanceReportType::Entry || $type === AttendanceReportType::Exit) {
            return $this->paginateRaw($filters, $perPage);
        }

        $rows = $this->buildComputedRows($filters, $type);
        $page = max(1, (int) request()->input('page', 1));
        $slice = $rows->slice(($page - 1) * $perPage, $perPage)->values();

        return new Paginator($slice, $rows->count(), $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'query' => request()->query(),
        ]);
    }

    /**
     * Xom kirish/chiqish yozuvlari bazadan 1000 tadan o‘qiladi: butun jadval xotiraga yuklanmaydi.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>|LazyCollection<int, array<string, mixed>>
     */
    public function forExport(array $filters): Collection|LazyCollection
    {
        $type = $this->resolveType($filters);

        if ($type === null || $type === AttendanceReportType::Entry || $type === AttendanceReportType::Exit) {
            return $this->rawQuery($filters)
                ->lazy(1000)
                ->map(fn (Report $report): array => $this->mapRawReport($report));
        }

        return $this->buildComputedRows($filters, $type);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array{key: string, label: string}>
     */
    private function workTimeColumns(array $filters): array
    {
        [$from, $to] = $this->resolveDateBounds($filters, AttendanceReportType::WorkTime);

        $columns = [
            ['key' => 'employee_name', 'label' => 'Ism'],
            ['key' => 'group_name', 'label' => 'Guruh'],
            ['key' => 'position', 'label' => 'Lavozim'],
        ];

        for ($day = $from->copy()->startOfDay(); $day->lte($to); $day->addDay()) {
            $key = $day->toDateString();
            $columns[] = ['key' => $key, 'label' => $key];
        }

        $columns[] = ['key' => 'total', 'label' => 'Jami'];

        return $columns;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: Carbon, 1: Carbon}
     */
    public function resolveDateBounds(array $filters, AttendanceReportType $type): array
    {
        $from = ! empty($filters['date_from'])
            ? Carbon::parse($filters['date_from'])
            : now()->startOfDay();
        $to = ! empty($filters['date_to'])
            ? Carbon::parse($filters['date_to'])
            : now()->endOfDay();

        if (! $type->requiresBoundedDates() && empty($filters['date_from']) && empty($filters['date_to'])) {
            return [$from, $to];
        }

        if (empty($filters['date_from'])) {
            $from = now()->startOfDay();
        }
        if (empty($filters['date_to'])) {
            $to = now()->endOfDay();
        }

        return [$from, $to];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function buildComputedRows(array $filters, AttendanceReportType $type): Collection
    {
        return match ($type) {
            AttendanceReportType::Late => $this->buildLateRows($filters),
            AttendanceReportType::LeftEarly => $this->buildLeftEarlyRows($filters),
            AttendanceReportType::Present => $this->buildPresentRows($filters),
            AttendanceReportType::Absent => $this->buildAbsentRows($filters),
            AttendanceReportType::WorkTime => $this->buildWorkTimeRows($filters),
            AttendanceReportType::Individual => $this->buildIndividualRows($filters),
            default => collect(),
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function buildLateRows(array $filters): Collection
    {
        $groups = $this->scheduledPunchGroups($filters, Report::TYPE_ENTRY);
        $notes = $this->notesForGroups($groups, NoteType::CameLate);
        $rows = collect();

        foreach ($groups as $group) {
            $employee = $group['employee'];
            $schedule = $group['schedule'];
            $first = $this->moment($group['first']);

            $late = $this->calculator->lateSeconds($first, $schedule['enter'], $schedule['night']);
            if ($late <= max(0, $schedule['grace']) * 60) {
                continue; // AttendanceCalculator::isLate() bilan bir xil: ruxsat faqat chegara.
            }

            $date = $group['date'];
            $rows->push([
                'employee_name' => $employee->name,
                'group_name' => $employee->group?->name,
                'position' => $employee->position,
                'date' => $date,
                'time' => $first->format('H:i:s'),
                'late' => $this->formatDuration($late),
                'reason' => $notes[$employee->id.'|'.$date] ?? null,
            ]);
        }

        return $rows->sortBy(['date', 'employee_name'])->values();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function buildLeftEarlyRows(array $filters): Collection
    {
        $groups = $this->scheduledPunchGroups($filters, Report::TYPE_EXIT);
        $notes = $this->notesForGroups($groups, NoteType::LeftEarly);
        $rows = collect();

        foreach ($groups as $group) {
            $employee = $group['employee'];
            $schedule = $group['schedule'];
            $last = $this->moment($group['last']);

            $early = $this->calculator->earlySeconds($last, $schedule['exit'], $schedule['night']);
            if ($early <= 0) {
                continue;
            }

            $date = $group['date'];
            $rows->push([
                'employee_name' => $employee->name,
                'group_name' => $employee->group?->name,
                'position' => $employee->position,
                'date' => $date,
                'time' => $last->format('H:i:s'),
                'early' => $this->formatDuration($early),
                'reason' => $notes[$employee->id.'|'.$date] ?? null,
            ]);
        }

        return $rows->sortBy(['date', 'employee_name'])->values();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function buildPresentRows(array $filters): Collection
    {
        [$from, $to] = $this->resolveDateBounds($filters, AttendanceReportType::Present);
        $employees = $this->filteredEmployees($filters);
        $punchedDates = $this->employeePunchDates($filters, $from, $to);
        $rows = collect();

        foreach ($this->eachDate($from, $to) as $date) {
            foreach ($employees as $employee) {
                if (! isset($punchedDates[$employee->id][$date])) {
                    continue;
                }

                $rows->push([
                    'employee_name' => $employee->name,
                    'group_name' => $employee->group?->name,
                    'position' => $employee->position,
                    'date' => $date,
                ]);
            }
        }

        return $rows->values();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function buildAbsentRows(array $filters): Collection
    {
        [$from, $to] = $this->resolveDateBounds($filters, AttendanceReportType::Absent);
        $employees = $this->filteredEmployees($filters);
        $punchedDates = $this->employeePunchDates($filters, $from, $to);
        $notes = $this->notesByEmployeeDate($employees->pluck('id')->all(), NoteType::Absent, $from->toDateString(), $to->toDateString());
        $rows = collect();

        foreach ($this->eachDate($from, $to) as $date) {
            foreach ($employees as $employee) {
                if (isset($punchedDates[$employee->id][$date])) {
                    continue;
                }

                $rows->push([
                    'employee_name' => $employee->name,
                    'group_name' => $employee->group?->name,
                    'position' => $employee->position,
                    'date' => $date,
                    'reason' => $notes[$employee->id.'|'.$date] ?? null,
                ]);
            }
        }

        return $rows->values();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function buildIndividualRows(array $filters): Collection
    {
        $rows = collect();

        foreach ($this->scheduledPunchGroups($filters, null) as $group) {
            $employee = $group['employee'];

            $rows->push([
                'employee_name' => $employee->name,
                'group_name' => $employee->group?->name,
                'position' => $employee->position,
                'date' => $group['date'],
                'check_in' => $group['first_entry'] !== null ? date('Y-m-d H:i:s', $group['first_entry']) : '—',
                'check_out' => $group['last_exit'] !== null ? date('Y-m-d H:i:s', $group['last_exit']) : '—',
            ]);
        }

        return $rows->sortBy(['date', 'employee_name'])->values();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function buildWorkTimeRows(array $filters): Collection
    {
        [$from, $to] = $this->resolveDateBounds($filters, AttendanceReportType::WorkTime);
        $dates = $this->eachDate($from, $to);

        /** @var array<int, array<string, mixed>> $byEmployee */
        $byEmployee = [];

        foreach ($this->scheduledPunchGroups($filters, null) as $group) {
            $employee = $group['employee'];
            $id = $employee->id;

            if (! isset($byEmployee[$id])) {
                $byEmployee[$id] = [
                    'employee_name' => $employee->name,
                    'group_name' => $employee->group?->name,
                    'position' => $employee->position,
                    'total_seconds' => 0,
                ];
                foreach ($dates as $date) {
                    $byEmployee[$id][$date] = '—';
                }
            }

            // AttendanceCalculator::workedSeconds() bilan bir xil, timestamplar bilan.
            $seconds = $group['first_entry'] !== null && $group['last_exit'] !== null
                ? max(0, $group['last_exit'] - $group['first_entry'])
                : 0;
            $date = $group['date'];
            if (array_key_exists($date, $byEmployee[$id])) {
                $byEmployee[$id][$date] = $seconds > 0 ? $this->formatDuration($seconds) : '—';
                $byEmployee[$id]['total_seconds'] += $seconds;
            }
        }

        return collect($byEmployee)
            ->map(function (array $row): array {
                $row['total'] = $this->formatDuration((int) $row['total_seconds']);
                unset($row['total_seconds']);

                return $row;
            })
            ->sortBy('employee_name')
            ->values();
    }

    /**
     * Jadvalli xodimlarning o‘tishlari xodim va ish kuni (tungi smenada 12 soat siljitilgan) bo‘yicha.
     * Har kun uchun faqat birinchi va oxirgi o‘tish, birinchi kirish va oxirgi chiqish (timestamp) saqlanadi;
     * yozuvlar bazadan oqim bilan o‘qiladi, Report modeli yaratilmaydi — oylik hisobot minglab xodimda yuz minglab qator.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array{
     *     employee_id: int,
     *     employee: Employee,
     *     schedule: array{enter: string, exit: string, night: bool, grace: int},
     *     date: string,
     *     first: int,
     *     last: int,
     *     first_entry: ?int,
     *     last_exit: ?int,
     * }>
     */
    private function scheduledPunchGroups(array $filters, ?int $punchType): array
    {
        $employees = $this->scheduledEmployees($filters);
        if ($employees->isEmpty()) {
            return [];
        }

        $schedules = $employees->map(fn (Employee $employee): array => $this->scheduleInfo($employee))->all();

        $query = Report::query()
            ->whereNotNull('employee_id')
            ->whereHas('employee', fn (Builder $q) => $q->whereNotNull('schedule_id'));

        $this->applyCommonReportFilters($query, $filters);

        if ($punchType !== null) {
            $query->where('type', $punchType);
        }

        $rows = $query->toBase()
            ->select(['reports.employee_id', 'reports.type', 'reports.occurred_at'])
            ->orderBy('reports.occurred_at')
            ->orderBy('reports.id')
            ->cursor();

        /** @var array<string, array{employee_id: int, date: string, first: int, last: int, first_entry: ?int, last_exit: ?int}> $buckets */
        $buckets = [];

        foreach ($rows as $row) {
            $employeeId = (int) $row->employee_id;
            if (! isset($schedules[$employeeId]) || $row->occurred_at === null) {
                continue;
            }

            $timestamp = (int) strtotime((string) $row->occurred_at);
            // AttendanceCalculator::workDate() bilan bir xil: tungi smenada vaqt 12 soat orqaga suriladi.
            $date = date('Y-m-d', $schedules[$employeeId]['night'] ? $timestamp - 43200 : $timestamp);
            $key = $employeeId.'|'.$date;
            $type = (int) $row->type;

            $bucket = $buckets[$key] ?? [
                'employee_id' => $employeeId,
                'date' => $date,
                'first' => $timestamp,
                'last' => $timestamp,
                'first_entry' => null,
                'last_exit' => null,
            ];
            $bucket['last'] = $timestamp;
            if ($type === Report::TYPE_ENTRY) {
                $bucket['first_entry'] ??= $timestamp;
            } elseif ($type === Report::TYPE_EXIT) {
                $bucket['last_exit'] = $timestamp;
            }
            $buckets[$key] = $bucket;
        }

        $groups = [];
        foreach ($buckets as $bucket) {
            $bucket['employee'] = $employees[$bucket['employee_id']];
            $bucket['schedule'] = $schedules[$bucket['employee_id']];
            $groups[] = $bucket;
        }

        return $groups;
    }

    /** Timestamp → ilova vaqt zonasidagi Carbon (Report::occurred_at kabi). Faqat kerak bo‘lgan joyda yaratiladi. */
    private function moment(int $timestamp): Carbon
    {
        return Carbon::createFromTimestamp($timestamp, date_default_timezone_get());
    }

    /**
     * Jadvali bor, foydalanuvchiga ko‘rinadigan xodimlar (id bo‘yicha). Bo‘lim va guruh filtrlari
     * o‘tishlar so‘rovida qo‘llanadi — bu yerda faqat nomi, guruhi va jadvali uchun.
     *
     * @param  array<string, mixed>  $filters
     * @return EloquentCollection<int, Employee>
     */
    private function scheduledEmployees(array $filters): EloquentCollection
    {
        $query = Employee::query()
            ->select(['id', 'name', 'position', 'group_id', 'schedule_id'])
            ->with(['group:id,name', 'schedule'])
            ->whereNotNull('schedule_id');

        if (! empty($filters['employee_id'])) {
            $query->where('id', $filters['employee_id']);
        }
        if (! empty($filters['schedule_id'])) {
            $query->where('schedule_id', $filters['schedule_id']);
        }

        return $query->get()
            ->filter(fn (Employee $employee): bool => $employee->schedule !== null)
            ->keyBy('id');
    }

    /**
     * @return array{enter: string, exit: string, night: bool, grace: int}
     */
    private function scheduleInfo(Employee $employee): array
    {
        $schedule = $employee->schedule;
        $enter = (string) $schedule?->enter_time?->format('H:i:s');
        $exit = (string) $schedule?->exit_time?->format('H:i:s');

        return [
            'enter' => $enter,
            'exit' => $exit,
            'night' => $this->calculator->isNightShift($enter, $exit),
            'grace' => (int) $schedule?->late_grace_minutes,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, Employee>
     */
    private function filteredEmployees(array $filters): Collection
    {
        $query = Employee::query()->with('group:id,name')->orderBy('name');

        if (! empty($filters['employee_id'])) {
            $query->where('id', $filters['employee_id']);
        }

        $departmentIds = array_values(array_unique(array_filter(array_map(
            'intval',
            $filters['department_ids'] ?? [],
        ))));
        $groupIds = array_values(array_unique(array_filter(array_map(
            'intval',
            $filters['group_ids'] ?? [],
        ))));

        if ($departmentIds !== []) {
            $query->whereIn('department_id', $departmentIds);
        }
        if ($groupIds !== []) {
            $query->whereIn('group_id', $groupIds);
        }
        if (! empty($filters['schedule_id'])) {
            $query->where('schedule_id', $filters['schedule_id']);
        }

        return $query->get();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, true>>
     */
    private function employeePunchDates(array $filters, Carbon $from, Carbon $to): array
    {
        $query = Report::query()
            ->whereNotNull('employee_id')
            ->whereBetween('occurred_at', [
                $from->format('Y-m-d H:i:s'),
                $to->format('Y-m-d H:i:s'),
            ]);

        $this->applyCommonReportFilters($query, array_merge($filters, [
            'date_from' => $from->format('Y-m-d H:i:s'),
            'date_to' => $to->format('Y-m-d H:i:s'),
        ]));

        // Faqat (xodim, sana) juftlari kerak: model yaratilmaydi, sana qatorning o‘zidan olinadi.
        $map = [];
        foreach ($query->toBase()->select(['reports.employee_id', 'reports.occurred_at'])->cursor() as $report) {
            if ($report->employee_id === null || $report->occurred_at === null) {
                continue;
            }
            $map[(int) $report->employee_id][substr((string) $report->occurred_at, 0, 10)] = true;
        }

        return $map;
    }

    /**
     * @param  list<array{employee: Employee, date: string}>  $groups
     * @return array<string, string>
     */
    private function notesForGroups(array $groups, NoteType $type): array
    {
        if ($groups === []) {
            return [];
        }

        $dates = array_column($groups, 'date');

        return $this->notesByEmployeeDate(
            array_map(fn (array $group): int => $group['employee']->id, $groups),
            $type,
            min($dates),
            max($dates),
        );
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array<string, string>
     */
    private function notesByEmployeeDate(array $employeeIds, NoteType $type, string $fromDate, string $toDate): array
    {
        $employeeIds = array_values(array_unique(array_filter($employeeIds)));
        if ($employeeIds === []) {
            return [];
        }

        $notes = Note::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('type', $type)
            ->whereDate('dt', '>=', $fromDate)
            ->whereDate('dt', '<=', $toDate)
            ->get(['employee_id', 'dt', 'note']);

        $map = [];
        foreach ($notes as $note) {
            $map[$note->employee_id.'|'.$note->dt?->toDateString()] = (string) $note->note;
        }

        return $map;
    }

    /**
     * @return list<string>
     */
    private function eachDate(Carbon $from, Carbon $to): array
    {
        $dates = [];
        for ($day = $from->copy()->startOfDay(); $day->lte($to); $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        return $dates;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function paginateRaw(array $filters, int $perPage): LengthAwarePaginator
    {
        $paginator = $this->rawQuery($filters)
            ->paginate($perPage)
            ->withQueryString();

        $paginator->getCollection()->transform(
            fn (Report $report): array => $this->mapRawReport($report),
        );

        return $paginator;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Report>
     */
    private function rawQuery(array $filters): Builder
    {
        $query = Report::query()
            ->with(['employee.group:id,name', 'device:id,name'])
            ->latest('occurred_at');

        $this->applyCommonReportFilters($query, $filters);

        $type = $this->resolveType($filters);
        if ($type === AttendanceReportType::Entry || $type === AttendanceReportType::Exit) {
            $query->where('type', $type->value);
        }

        return $query;
    }

    /**
     * @param  Builder<Report>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyCommonReportFilters(Builder $query, array $filters): void
    {
        if (! empty($filters['employee_id'])) {
            $query->where('employee_id', $filters['employee_id']);
        }

        $departmentIds = array_values(array_unique(array_filter(array_map(
            'intval',
            $filters['department_ids'] ?? [],
        ))));
        $groupIds = array_values(array_unique(array_filter(array_map(
            'intval',
            $filters['group_ids'] ?? [],
        ))));

        if ($departmentIds !== [] || $groupIds !== []) {
            $query->where(function (Builder $builder) use ($departmentIds, $groupIds): void {
                if ($departmentIds !== []) {
                    $builder->whereIn('department_id', $departmentIds);
                }

                if ($groupIds !== []) {
                    $method = $departmentIds !== [] ? 'orWhereHas' : 'whereHas';
                    $builder->{$method}(
                        'employee',
                        fn (Builder $employeeQuery) => $employeeQuery->whereIn('group_id', $groupIds),
                    );
                }
            });
        }

        if (! empty($filters['device_id'])) {
            $query->where('device_id', $filters['device_id']);
        }

        if (! empty($filters['category_id'])) {
            $query->whereHas('device', fn ($deviceQuery) => $deviceQuery->where('category_id', $filters['category_id']));
        }

        if (! empty($filters['schedule_id'])) {
            $query->whereHas('employee', fn ($employeeQuery) => $employeeQuery->where('schedule_id', $filters['schedule_id']));
        }

        if (! empty($filters['date_from'])) {
            $query->where('occurred_at', '>=', Carbon::parse($filters['date_from'])->format('Y-m-d H:i:s'));
        }

        if (! empty($filters['date_to'])) {
            $to = Carbon::parse($filters['date_to']);
            if ($this->isDateOnly((string) $filters['date_to'])) {
                $to = $to->endOfDay();
            }
            $query->where('occurred_at', '<=', $to->format('Y-m-d H:i:s'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function mapRawReport(Report $report): array
    {
        return [
            'id' => $report->id,
            'employee_name' => $report->employee_name,
            'group_name' => $report->employee?->group?->name,
            'position' => $report->employee?->position,
            'device_name' => $report->device?->name,
            'type' => $report->type,
            'type_label' => $report->type_label,
            'occurred_at' => $report->occurred_at?->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function resolveType(array $filters): ?AttendanceReportType
    {
        if (! isset($filters['type']) || $filters['type'] === '' || $filters['type'] === null) {
            return null;
        }

        return AttendanceReportType::tryFrom((int) $filters['type']);
    }

    private function isDateOnly(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
    }

    public function formatDuration(int $seconds): string
    {
        $seconds = max(0, $seconds);

        return sprintf(
            '%02d:%02d:%02d',
            intdiv($seconds, 3600),
            intdiv($seconds % 3600, 60),
            $seconds % 60,
        );
    }
}
