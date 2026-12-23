<?php

namespace App\Http\Controllers;

use App\Enums\NoteType;
use App\Exports\AttendanceExport;
use App\Http\Requests\StoreNoteRequest;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Group;
use App\Models\Note;
use App\Services\Attendance\AttendanceGridService;
use App\Services\Attendance\AttendancePeriod;
use App\Services\NoteService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AttendanceController extends Controller
{
    private const PER_PAGE = 50;

    private const NOTES_PAGE = 'notes_page';

    /** Sahifalash havolalariga o‘tmaydigan parametrlar. */
    private const TRANSIENT_QUERY = ['page', self::NOTES_PAGE, 'day_employee_id', 'day_date'];

    public function __construct(
        private readonly AttendanceGridService $grid,
        private readonly NoteService $noteService,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate($this->filterRules());
        $now = now();
        $period = AttendancePeriod::make($filters['period'] ?? '2weeks', Carbon::parse($filters['date'] ?? $now->toDateString()));
        $isNotesTab = ($filters['tab'] ?? null) === 'notes';

        // Jadval bir so‘rovda bir marta hisoblanadi; qisman qayta yuklashda (masalan faqat `day`) umuman hisoblanmaydi.
        // Kataklar faqat joriy sahifa uchun; statistika keshlangan hissalardan (AttendanceGridService::page()).
        $pageNumber = max(1, (int) $request->query('page', 1));
        $result = null;
        $build = function () use (&$result, $filters, $period, $now, $request, $pageNumber): array {
            return $result ??= $this->grid->page(
                $this->employees($filters),
                $period,
                $now,
                $request->user(),
                $pageNumber,
                self::PER_PAGE,
            );
        };

        return Inertia::render('Admin/Attendance/Index', [
            'period' => $period->toArray(),
            'days' => $period->columns($now),
            'filters' => [
                'period' => $period->type,
                'date' => $period->anchor->toDateString(),
                'department_id' => isset($filters['department_id']) ? (int) $filters['department_id'] : null,
                'group_id' => isset($filters['group_id']) ? (int) $filters['group_id'] : null,
                'search' => $filters['search'] ?? null,
                'tab' => $filters['tab'] ?? 'attendance',
            ],
            // Arizalar tabida jadval umuman hisoblanmaydi; tab almashganda frontend to‘liq qayta yuklaydi.
            'stats' => fn () => $isNotesTab ? null : $build()['stats'],
            'rows' => fn () => $isNotesTab ? null : $this->paginateRows($build(), $pageNumber, $request),
            'department_counts' => fn () => $isNotesTab ? null : $build()['department_counts'],
            'day' => fn () => $this->dayDetail($filters, $now, $request),
            'notes' => fn () => $isNotesTab ? $this->notes($filters, $period, $request) : null,
            'departments' => fn () => Department::query()->visibleTo($request->user())->orderBy('name')->get(['id', 'name']),
            'groups' => fn () => Group::query()->orderBy('name')->get(['id', 'name', 'department_id']),
            'employees' => fn () => Employee::query()->orderBy('name')->get(['id', 'name']),
            'types' => array_map(
                fn (NoteType $type): array => ['value' => $type->value, 'label' => $type->label()],
                NoteType::cases(),
            ),
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        $filters = $request->validate($this->filterRules());
        $now = now();
        $period = AttendancePeriod::make($filters['period'] ?? '2weeks', Carbon::parse($filters['date'] ?? $now->toDateString()));
        $range = $period->toArray();

        return Excel::download(
            new AttendanceExport(
                collect($this->grid->build($this->employees($filters)->get(), $period, $now)['rows']),
                $period->columns($now),
            ),
            'davomat_'.$range['start'].'_'.$range['end'].'.xlsx',
        );
    }

    public function storeNote(StoreNoteRequest $request): RedirectResponse
    {
        $this->noteService->create($request->validated());

        return back()->with('success', 'Izoh muvaffaqiyatli yaratildi.');
    }

    /**
     * @return array<string, list<string>>
     */
    private function filterRules(): array
    {
        return [
            'period' => ['nullable', 'in:'.implode(',', AttendancePeriod::TYPES)],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'department_id' => ['nullable', 'integer'],
            'group_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'tab' => ['nullable', 'in:attendance,notes'],
            'day_employee_id' => ['nullable', 'integer'],
            'day_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * Filtrga mos xodimlar: bo‘lim nomi, so‘ng ism bo‘yicha (teng bo‘lsa id — sahifalar orasida qator sakramasin).
     * Bo‘lim cheklovi global scope orqali.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Employee>
     */
    private function employees(array $filters): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));

        return Employee::query()
            ->select('employees.*')
            ->join('departments', 'departments.id', '=', 'employees.department_id')
            ->with(['schedule', 'department:id,name'])
            ->when(! empty($filters['department_id']), fn (Builder $q) => $q->where('employees.department_id', $filters['department_id']))
            ->when(! empty($filters['group_id']), fn (Builder $q) => $q->where('employees.group_id', $filters['group_id']))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('employees.name', 'like', '%'.$search.'%')
                ->orWhere('employees.card', 'like', '%'.$search.'%')))
            ->orderBy('departments.name')
            ->orderBy('employees.name')
            ->orderBy('employees.id');
    }

    /**
     * @param  array{rows: list<array<string, mixed>>, total: int}  $page
     */
    private function paginateRows(array $page, int $pageNumber, Request $request): LengthAwarePaginator
    {
        return new LengthAwarePaginator(
            $page['rows'],
            $page['total'],
            self::PER_PAGE,
            $pageNumber,
            ['path' => $request->url(), 'query' => $request->except(self::TRANSIENT_QUERY)],
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>|null
     */
    private function dayDetail(array $filters, Carbon $now, Request $request): ?array
    {
        if (empty($filters['day_employee_id']) || empty($filters['day_date'])) {
            return null;
        }

        $employee = Employee::query()->find($filters['day_employee_id']);
        // Yuz rasmi `admin.employees.face` orqali keladi va u faqat Xodimlar ruxsatini qabul qiladi.
        $withFaces = $request->user()->can(config('menu_permissions.resources')['employees']);

        return $employee === null ? null : $this->grid->day($employee, $filters['day_date'], $now, $withFaces);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function notes(array $filters, AttendancePeriod $period, Request $request): LengthAwarePaginator
    {
        $range = $period->toArray();
        $notes = $this->noteService->paginate(20, [
            'date_from' => $range['start'],
            'date_to' => $range['end'],
            'search' => $filters['search'] ?? null,
            'department_id' => $filters['department_id'] ?? null,
            'group_id' => $filters['group_id'] ?? null,
        ], self::NOTES_PAGE);

        // Havolalarda kun oynasi parametrlari qolmasin — aks holda sahifa almashganda oyna qayta ochiladi.
        return new LengthAwarePaginator(
            collect($notes->items())->map(fn (Note $note): array => [
                'id' => $note->id,
                'employee' => $note->employee?->only(['id', 'name']),
                'type' => $note->type->value,
                'type_label' => $note->type->label(),
                'dt' => $note->dt?->toDateString(),
                'note' => (string) $note->note,
            ]),
            $notes->total(),
            $notes->perPage(),
            $notes->currentPage(),
            ['path' => $request->url(), 'query' => $request->except(self::TRANSIENT_QUERY), 'pageName' => self::NOTES_PAGE],
        );
    }
}
