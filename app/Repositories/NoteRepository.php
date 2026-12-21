<?php

namespace App\Repositories;

use App\Interfaces\NoteRepositoryInterface;
use App\Models\Note;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class NoteRepository implements NoteRepositoryInterface
{
    /**
     * @param  array{employee_id?:?int, department_id?:?int, group_id?:?int, type?:?int, date_from?:?string, date_to?:?string, search?:?string}  $filters
     * @return Builder<Note>
     */
    public function filteredQuery(array $filters = []): Builder
    {
        $query = Note::query()
            ->with(['employee:id,name'])
            ->whereHas('employee');

        if (! empty($filters['employee_id'])) {
            $query->where('employee_id', $filters['employee_id']);
        }

        if (! empty($filters['department_id'])) {
            $query->whereHas('employee', fn (Builder $employee) => $employee->where('department_id', $filters['department_id']));
        }

        if (! empty($filters['group_id'])) {
            $query->whereHas('employee', fn (Builder $employee) => $employee->where('group_id', $filters['group_id']));
        }

        if (! empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate('dt', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->whereDate('dt', '<=', $filters['date_to']);
        }

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $query->where(function ($builder) use ($search): void {
                $builder
                    ->where('note', 'like', '%'.$search.'%')
                    ->orWhereHas(
                        'employee',
                        fn ($employeeQuery) => $employeeQuery->where('name', 'like', '%'.$search.'%'),
                    );
            });
        }

        // id — birlamchi kalit: indeks bilan saralanadi va bir soniyada yaratilganlar sahifalar orasida aralashmaydi.
        return $query->orderByDesc('id');
    }

    /**
     * @param  array{employee_id?:?int, department_id?:?int, group_id?:?int, type?:?int, date_from?:?string, date_to?:?string, search?:?string}  $filters
     */
    public function paginate(int $perPage = 20, array $filters = [], string $pageName = 'page'): LengthAwarePaginator
    {
        return $this->filteredQuery($filters)
            ->paginate($perPage, ['*'], $pageName)
            ->withQueryString();
    }

    public function create(array $data): Note
    {
        return Note::query()->create($data);
    }

    public function update(Note $note, array $data): Note
    {
        $note->update($data);

        return $note->fresh();
    }

    public function delete(Note $note): void
    {
        $note->delete();
    }
}
