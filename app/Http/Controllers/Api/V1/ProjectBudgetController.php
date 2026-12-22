<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\AuthorizesDeskRoles;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Project budgets: the approved total (projects.budget), planned allocations
 * (project_budget_lines) and actual spend (project_expenses).
 *
 * Anyone with access to a project can read its budget; only IT staff change it.
 * Approved and paid expenses count as spent, pending ones are shown apart and
 * rejected ones count for nothing.
 */
class ProjectBudgetController extends Controller
{
    use AuthorizesDeskRoles;

    public const EXPENSE_STATUSES = ['pending', 'approved', 'paid', 'rejected'];

    private const SPENT_STATUSES = ['approved', 'paid'];

    public function index(Request $request): JsonResponse
    {
        $query = DB::table('projects')->select(['id', 'name', 'code', 'status', 'owner_id', 'budget', 'currency', 'target_date', 'created_at']);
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
        $projects = $query->orderByDesc('created_at')->get();
        $ids = $projects->pluck('id')->all();

        $planned = DB::table('project_budget_lines')->whereIn('project_id', $ids)
            ->groupBy('project_id')->selectRaw('project_id, SUM(planned_amount) as total')->pluck('total', 'project_id');
        $expenses = DB::table('project_expenses')->whereIn('project_id', $ids)
            ->groupBy('project_id', 'status')->selectRaw('project_id, status, SUM(amount) as total, COUNT(*) as n')->get();

        $projects->each(function (object $project) use ($planned, $expenses): void {
            $own = $expenses->where('project_id', $project->id);
            $project->budget = $project->budget !== null ? (float) $project->budget : null;
            $project->planned = (float) ($planned[$project->id] ?? 0);
            $project->spent = (float) $own->whereIn('status', self::SPENT_STATUSES)->sum('total');
            $project->pending = (float) $own->where('status', 'pending')->sum('total');
            $project->expenseCount = (int) $own->sum('n');
            $project->remaining = $project->budget !== null ? $project->budget - $project->spent : null;
            $project->utilization = $project->budget ? (int) round(($project->spent / $project->budget) * 100) : null;
        });

        // Different projects may use different currencies, so totals are per currency.
        $totals = $projects->groupBy('currency')->map(fn (Collection $rows, string $currency): array => [
            'currency' => $currency,
            'budget' => (float) $rows->sum('budget'),
            'spent' => (float) $rows->sum('spent'),
            'pending' => (float) $rows->sum('pending'),
            'projects' => $rows->count(),
            'overBudget' => $rows->filter(fn (object $p): bool => $p->budget !== null && $p->spent > $p->budget)->count(),
        ])->values();

        return response()->json(['success' => true, 'data' => ['projects' => $projects, 'totals' => $totals]]);
    }

    public function show(Request $request, string $project): JsonResponse
    {
        $this->requireProjectAccess($request, $project);
        $row = DB::table('projects')->where('id', $project)
            ->select(['id', 'name', 'code', 'status', 'owner_id', 'budget', 'currency', 'start_date', 'target_date'])->first();
        abort_unless($row, 404, 'Project not found');
        $row->budget = $row->budget !== null ? (float) $row->budget : null;

        $expenses = DB::table('project_expenses')->where('project_id', $project)
            ->orderByDesc('expense_date')->orderByDesc('created_at')->get()
            ->map(function (object $e): object {
                $e->amount = (float) $e->amount;

                return $e;
            });
        $lines = DB::table('project_budget_lines')->where('project_id', $project)
            ->orderBy('sort_order')->orderBy('created_at')->get()
            ->map(function (object $line) use ($expenses): object {
                $own = $expenses->where('budget_line_id', $line->id);
                $line->planned_amount = (float) $line->planned_amount;
                $line->spent = (float) $own->whereIn('status', self::SPENT_STATUSES)->sum('amount');
                $line->pending = (float) $own->where('status', 'pending')->sum('amount');

                return $line;
            });

        return response()->json(['success' => true, 'data' => [
            'project' => $row,
            'lines' => $lines,
            'expenses' => $expenses,
            'profiles' => DB::table('profiles')->select('user_id as id', 'full_name')->get(),
        ]]);
    }

    public function updateBudget(Request $request, string $project): JsonResponse
    {
        $this->requireIt($request);
        $this->requireProject($project);
        $data = $request->validate([
            'budget' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['required', 'string', 'size:3'],
        ]);
        DB::table('projects')->where('id', $project)->update([
            'budget' => $data['budget'] ?? null,
            'currency' => strtoupper($data['currency']),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function saveLine(Request $request, string $project, ?string $line = null): JsonResponse
    {
        $this->requireIt($request);
        $this->requireProject($project);
        $data = $request->validate([
            'category' => ['required', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:300'],
            'planned_amount' => ['required', 'numeric', 'min:0'],
        ]);
        $row = [
            'category' => $data['category'],
            'description' => $data['description'] ?? '',
            'planned_amount' => $data['planned_amount'],
            'updated_at' => now(),
        ];
        $id = $line ?: (string) Str::uuid();
        if ($line) {
            abort_unless(DB::table('project_budget_lines')->where('id', $line)->where('project_id', $project)->exists(), 404);
            DB::table('project_budget_lines')->where('id', $line)->update($row);
        } else {
            $next = (int) DB::table('project_budget_lines')->where('project_id', $project)->max('sort_order') + 1;
            DB::table('project_budget_lines')->insert([
                'id' => $id, 'project_id' => $project, ...$row, 'sort_order' => $next,
                'created_by' => $this->userId($request), 'created_at' => now(),
            ]);
        }

        return response()->json(['success' => true, 'data' => ['id' => $id]], $line ? 200 : 201);
    }

    public function deleteLine(Request $request, string $line): JsonResponse
    {
        $this->requireIt($request);
        abort_unless(DB::table('project_budget_lines')->where('id', $line)->exists(), 404);
        // Expenses recorded against the line stay, unallocated (FK nulls the reference).
        DB::table('project_budget_lines')->where('id', $line)->delete();

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function saveExpense(Request $request, string $project, ?string $expense = null): JsonResponse
    {
        $this->requireIt($request);
        $this->requireProject($project);
        $data = $request->validate([
            'budget_line_id' => ['nullable', 'uuid'],
            'description' => ['required', 'string', 'max:300'],
            'vendor' => ['nullable', 'string', 'max:160'],
            'reference' => ['nullable', 'string', 'max:120'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'expense_date' => ['required', 'date'],
            'status' => ['required', 'in:'.implode(',', self::EXPENSE_STATUSES)],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        if (! empty($data['budget_line_id'])) {
            abort_unless(
                DB::table('project_budget_lines')->where('id', $data['budget_line_id'])->where('project_id', $project)->exists(),
                422,
                'That budget line belongs to another project',
            );
        }
        $row = [
            'budget_line_id' => $data['budget_line_id'] ?? null,
            'description' => $data['description'],
            'vendor' => $data['vendor'] ?? null,
            'reference' => $data['reference'] ?? null,
            'amount' => $data['amount'],
            'expense_date' => $data['expense_date'],
            'status' => $data['status'],
            'note' => $data['note'] ?? '',
            'updated_at' => now(),
        ];
        $id = $expense ?: (string) Str::uuid();
        if ($expense) {
            abort_unless(DB::table('project_expenses')->where('id', $expense)->where('project_id', $project)->exists(), 404);
            DB::table('project_expenses')->where('id', $expense)->update($row);
        } else {
            DB::table('project_expenses')->insert([
                'id' => $id, 'project_id' => $project, ...$row,
                'recorded_by' => $this->userId($request), 'created_at' => now(),
            ]);
        }

        return response()->json(['success' => true, 'data' => ['id' => $id]], $expense ? 200 : 201);
    }

    public function deleteExpense(Request $request, string $expense): JsonResponse
    {
        $this->requireIt($request);
        abort_unless(DB::table('project_expenses')->where('id', $expense)->exists(), 404);
        DB::table('project_expenses')->where('id', $expense)->delete();

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    private function requireProject(string $project): void
    {
        abort_unless(DB::table('projects')->where('id', $project)->exists(), 404, 'Project not found');
    }

    private function requireProjectAccess(Request $request, string $projectId): void
    {
        if ($this->isIt($request)) {
            return;
        }
        $userId = $this->userId($request);
        $allowed = DB::table('projects')->where('id', $projectId)->where('owner_id', $userId)->exists()
            || DB::table('project_members')->where('project_id', $projectId)->where('user_id', $userId)->exists();
        abort_unless($allowed, 403, 'Forbidden');
    }
}
