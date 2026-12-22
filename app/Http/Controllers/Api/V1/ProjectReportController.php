<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\AuthorizesDeskRoles;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Data for the project and budget report. The frontend turns it into Excel or
 * PDF, so this returns plain rows with names already resolved.
 *
 * Project filters (ids, status, priority, department, lead) choose which
 * projects are in the report. The period (date_from/date_to) narrows the dated
 * records inside them: expenses by expense date, logged hours by entry date,
 * tasks and milestones by due date. Budget totals (budget, spent to date,
 * remaining) always cover all time so they stay comparable.
 */
class ProjectReportController extends Controller
{
    use AuthorizesDeskRoles;

    private const SPENT_STATUSES = ['approved', 'paid'];

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'project_ids' => ['array'], 'project_ids.*' => ['uuid'],
            'statuses' => ['array'], 'statuses.*' => ['in:planning,active,on_hold,completed,cancelled'],
            'priorities' => ['array'], 'priorities.*' => ['in:critical,high,medium,low'],
            'department_id' => ['nullable', 'uuid'],
            'owner_id' => ['nullable', 'uuid'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'expense_statuses' => ['array'], 'expense_statuses.*' => ['in:pending,approved,paid,rejected'],
        ]);
        $from = $f['date_from'] ?? null;
        $to = $f['date_to'] ?? null;
        $inPeriod = function ($query, string $column) use ($from, $to) {
            return $query
                ->when($from, fn ($q) => $q->where($column, '>=', $from))
                ->when($to, fn ($q) => $q->where($column, '<=', $to));
        };

        $query = DB::table('projects');
        if (! $this->isIt($request)) {
            $userId = $this->userId($request);
            $query->where(function ($q) use ($userId): void {
                $q->where('owner_id', $userId)->orWhereExists(function ($sub) use ($userId): void {
                    $sub->select(DB::raw(1))->from('project_members')
                        ->whereColumn('project_members.project_id', 'projects.id')
                        ->where('project_members.user_id', $userId);
                });
            });
        }
        $projects = $query
            ->when(! empty($f['project_ids']), fn ($q) => $q->whereIn('id', $f['project_ids']))
            ->when(! empty($f['statuses']), fn ($q) => $q->whereIn('status', $f['statuses']))
            ->when(! empty($f['priorities']), fn ($q) => $q->whereIn('priority', $f['priorities']))
            ->when(! empty($f['department_id']), fn ($q) => $q->where('department_id', $f['department_id']))
            ->when(! empty($f['owner_id']), fn ($q) => $q->where('owner_id', $f['owner_id']))
            ->orderBy('code')->get();
        $ids = $projects->pluck('id')->all();

        $people = DB::table('profiles')->pluck('full_name', 'user_id');
        $departments = DB::table('departments')->pluck('name', 'id');
        $name = fn (?string $id): string => $id ? (string) ($people[$id] ?? '') : '';

        $allTasks = DB::table('project_tasks')->whereIn('project_id', $ids)->get();
        $allExpenses = DB::table('project_expenses')->whereIn('project_id', $ids)->get();
        $lines = DB::table('project_budget_lines')->whereIn('project_id', $ids)->orderBy('sort_order')->get();
        $hours = $inPeriod(DB::table('task_time_entries')->whereIn('project_id', $ids), 'entry_date')
            ->groupBy('project_id')->selectRaw('project_id, SUM(hours) as total')->pluck('total', 'project_id');

        $expenses = $inPeriod(DB::table('project_expenses')->whereIn('project_id', $ids), 'expense_date')
            ->when(! empty($f['expense_statuses']), fn ($q) => $q->whereIn('status', $f['expense_statuses']))
            ->orderBy('expense_date')->get();
        $tasks = $inPeriod(DB::table('project_tasks')->whereIn('project_id', $ids), 'due_date')
            ->orderBy('due_date')->get();
        $milestones = $inPeriod(DB::table('project_milestones')->whereIn('project_id', $ids), 'due_date')
            ->orderBy('due_date')->get();

        $today = now()->toDateString();
        $byId = $projects->keyBy('id');
        $lineById = $lines->keyBy('id');
        $label = fn (string $projectId): array => [
            'project_code' => $byId[$projectId]->code ?? '',
            'project_name' => $byId[$projectId]->name ?? '',
        ];

        $projectRows = $projects->map(function (object $p) use ($allTasks, $allExpenses, $lines, $expenses, $hours, $name, $departments, $today): array {
            $own = $allTasks->where('project_id', $p->id);
            $done = $own->where('status', 'done')->count();
            $spentTotal = (float) $allExpenses->where('project_id', $p->id)->whereIn('status', self::SPENT_STATUSES)->sum('amount');
            $budget = $p->budget !== null ? (float) $p->budget : null;

            return [
                'id' => $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'status' => $p->status,
                'priority' => $p->priority,
                'lead' => $name($p->owner_id),
                'department' => $p->department_id ? (string) ($departments[$p->department_id] ?? '') : '',
                'start_date' => $p->start_date,
                'target_date' => $p->target_date,
                'completed_at' => $p->completed_at,
                'task_count' => $own->count(),
                'done_count' => $done,
                'overdue_tasks' => $own->filter(fn (object $t): bool => $t->status !== 'done' && $t->due_date && $t->due_date < $today)->count(),
                'progress' => $own->count() ? (int) round(($done / $own->count()) * 100) : 0,
                'estimate_hours' => (float) $own->sum('estimate_hours'),
                'logged_hours' => (float) ($hours[$p->id] ?? 0),
                'currency' => $p->currency ?? 'NGN',
                'budget' => $budget,
                'allocated' => (float) $lines->where('project_id', $p->id)->sum('planned_amount'),
                'spent_total' => $spentTotal,
                'spent_period' => (float) $expenses->where('project_id', $p->id)->whereIn('status', self::SPENT_STATUSES)->sum('amount'),
                'pending' => (float) $allExpenses->where('project_id', $p->id)->where('status', 'pending')->sum('amount'),
                'remaining' => $budget !== null ? $budget - $spentTotal : null,
                'utilization' => $budget ? (int) round(($spentTotal / $budget) * 100) : null,
            ];
        })->values();

        $lineRows = $lines->map(function (object $l) use ($allExpenses, $label, $byId): array {
            $spent = (float) $allExpenses->where('budget_line_id', $l->id)->whereIn('status', self::SPENT_STATUSES)->sum('amount');

            return [...$label($l->project_id),
                'currency' => $byId[$l->project_id]->currency ?? 'NGN',
                'category' => $l->category,
                'description' => $l->description,
                'planned' => (float) $l->planned_amount,
                'spent' => $spent,
                'remaining' => (float) $l->planned_amount - $spent,
            ];
        })->values();

        $expenseRows = $expenses->map(fn (object $e): array => [...$label($e->project_id),
            'currency' => $byId[$e->project_id]->currency ?? 'NGN',
            'expense_date' => $e->expense_date,
            'budget_line' => $e->budget_line_id ? ($lineById[$e->budget_line_id]->category ?? '') : '',
            'description' => $e->description,
            'vendor' => $e->vendor ?? '',
            'reference' => $e->reference ?? '',
            'status' => $e->status,
            'amount' => (float) $e->amount,
            'recorded_by' => $name($e->recorded_by),
        ])->values();

        $taskRows = $tasks->map(fn (object $t): array => [...$label($t->project_id),
            'title' => $t->title,
            'status' => $t->status,
            'priority' => $t->priority,
            'assignee' => $name($t->assignee_id),
            'due_date' => $t->due_date,
            'estimate_hours' => (float) $t->estimate_hours,
            'completed_at' => $t->completed_at,
            'overdue' => $t->status !== 'done' && $t->due_date && $t->due_date < $today,
        ])->values();

        $milestoneRows = $milestones->map(fn (object $m): array => [...$label($m->project_id),
            'title' => $m->title,
            'due_date' => $m->due_date,
            'completed_at' => $m->completed_at,
        ])->values();

        return response()->json(['success' => true, 'data' => [
            'generated_at' => now()->toIso8601String(),
            'filters' => [
                'date_from' => $from,
                'date_to' => $to,
                'department' => ! empty($f['department_id']) ? ($departments[$f['department_id']] ?? null) : null,
                'lead' => ! empty($f['owner_id']) ? $name($f['owner_id']) : null,
            ],
            'projects' => $projectRows,
            'budgetLines' => $lineRows,
            'expenses' => $expenseRows,
            'tasks' => $taskRows,
            'milestones' => $milestoneRows,
        ]]);
    }
}
