<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\AuthorizesDeskRoles;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\SlaTarget;
use App\Models\Ticket;
use App\Models\TicketEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdministrationController extends Controller
{
    use AuthorizesDeskRoles;

    public function teams(Request $request): JsonResponse
    {
        $this->requireIt($request);

        return response()->json(['success' => true, 'data' => [
            'teams' => DB::table('teams')->select('id', 'name', 'description', 'focus', 'lead_id', 'created_at')->orderBy('name')->get(),
            'members' => DB::table('team_members')->select('team_id', 'user_id')->get(),
        ]]);
    }

    public function saveTeam(Request $request, ?string $team = null): JsonResponse
    {
        $this->requireManager($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'description' => ['nullable', 'string', 'max:240'],
            'focus' => ['nullable', 'string', 'max:60'],
            'leadId' => ['nullable', 'uuid', 'exists:users,id'],
            'memberIds' => ['array', 'max:60'],
            'memberIds.*' => ['uuid', 'exists:users,id'],
        ]);
        $teamId = $team ?: (string) Str::uuid();
        $row = [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'focus' => $data['focus'] ?? null,
            'lead_id' => $data['leadId'] ?? null,
            'updated_at' => now(),
        ];

        DB::transaction(function () use ($team, $teamId, $row, $data): void {
            if ($team) {
                DB::table('teams')->where('id', $teamId)->update($row);
            } else {
                DB::table('teams')->insert(['id' => $teamId, ...$row, 'created_at' => now()]);
            }
            DB::table('team_members')->where('team_id', $teamId)->delete();
            $members = collect($data['memberIds'] ?? [])->unique()->map(fn (string $id): array => [
                'id' => (string) Str::uuid(), 'team_id' => $teamId, 'user_id' => $id,
                'created_at' => now(), 'updated_at' => now(),
            ])->all();
            if ($members) {
                DB::table('team_members')->insert($members);
            }
        });

        return response()->json(['success' => true, 'data' => ['ok' => true, 'teamId' => $teamId]]);
    }

    public function deleteTeam(Request $request, string $team): JsonResponse
    {
        $this->requireManager($request);
        DB::table('teams')->where('id', $team)->delete();

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function saveDepartment(Request $request, ?Department $department = null): JsonResponse
    {
        $this->requireManager($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'code' => ['required', 'string', 'min:2', 'max:10', Rule::unique('departments', 'code')->ignore($department?->getKey())],
        ]);

        if ($department) {
            $department->update(['name' => $data['name'], 'code' => strtoupper($data['code'])]);
        } else {
            $department = Department::query()->create(['name' => $data['name'], 'code' => strtoupper($data['code'])]);
        }

        return response()->json(['success' => true, 'data' => ['ok' => true, 'id' => $department->getKey()]], $department->wasRecentlyCreated ? 201 : 200);
    }

    public function deleteDepartment(Request $request, Department $department): JsonResponse
    {
        $this->requireManager($request);
        $department->delete();

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function saveSla(Request $request, string $priority): JsonResponse
    {
        $this->requireManager($request);
        abort_unless(in_array($priority, ['critical', 'high', 'medium', 'low'], true), 422);
        $data = $request->validate([
            'responseMinutes' => ['required', 'integer', 'min:5', 'max:20160'],
            'resolutionMinutes' => ['required', 'integer', 'min:15', 'max:43200'],
        ]);
        SlaTarget::query()->updateOrCreate(['priority' => $priority], [
            'response_minutes' => $data['responseMinutes'],
            'resolution_minutes' => $data['resolutionMinutes'],
        ]);

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function audit(Request $request): JsonResponse
    {
        $this->requireManager($request);
        $data = $request->validate([
            'search' => ['nullable', 'string'], 'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'actorId' => ['nullable', 'uuid'],
        ]);
        $query = TicketEvent::query()->orderByDesc('created_at')->limit($data['limit'] ?? 200);
        if (! empty($data['from'])) {
            $query->whereDate('created_at', '>=', $data['from']);
        }
        if (! empty($data['to'])) {
            $query->whereDate('created_at', '<=', $data['to']);
        }
        if (! empty($data['actorId'])) {
            $query->where('actor_id', $data['actorId']);
        }
        $events = $query->get();
        $tickets = Ticket::query()->whereIn('id', $events->pluck('ticket_id'))->get()->keyBy('id');
        $profiles = DB::table('profiles')->whereIn('user_id', $events->pluck('actor_id')->filter())->pluck('full_name', 'user_id');
        $rows = $events->map(function (TicketEvent $event) use ($tickets, $profiles): array {
            $ticket = $tickets->get($event->ticket_id);

            return [...$event->toArray(),
                'ticket_number' => $ticket?->ticket_number ?? '-', 'subject' => $ticket?->subject ?? '',
                'actor_name' => $event->actor_id ? ($profiles[$event->actor_id] ?? 'Unknown user') : 'System',
            ];
        });
        if (! empty($data['search'])) {
            $term = Str::lower(trim($data['search']));
            $rows = $rows->filter(fn (array $row): bool => Str::contains(Str::lower(implode(' ', array_filter([
                $row['ticket_number'], $row['subject'], $row['actor_name'], $row['event_type'], $row['detail'] ?? '',
            ]))), $term))->values();
        }

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function report(Request $request): JsonResponse
    {
        $this->requireIt($request);
        $data = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'technicianId' => ['nullable', 'string'],
            'departmentId' => ['nullable', 'uuid'], 'priority' => ['nullable', 'string'],
        ]);
        $query = Ticket::query()->orderByDesc('created_at');
        if (! empty($data['from'])) {
            $query->whereDate('created_at', '>=', $data['from']);
        }
        if (! empty($data['to'])) {
            $query->whereDate('created_at', '<=', $data['to']);
        }
        if (! empty($data['departmentId'])) {
            $query->where('department_id', $data['departmentId']);
        }
        if (! empty($data['priority'])) {
            $query->where('priority', $data['priority']);
        }
        if (($data['technicianId'] ?? null) === 'unassigned') {
            $query->whereNull('assignee_id');
        } elseif (! empty($data['technicianId'])) {
            $query->where('assignee_id', $data['technicianId']);
        }
        $rows = $query->get();
        $ratings = DB::table('ratings')->whereIn('ticket_id', $rows->pluck('id'))->get();
        $resolved = $rows->whereNotNull('resolved_at');
        $resolutionMinutes = $resolved->sum(fn (Ticket $ticket): float => $ticket->created_at->diffInMinutes($ticket->resolved_at));
        $countBy = fn (string $field): array => $rows->countBy(fn (Ticket $ticket): string => (string) ($ticket->{$field} ?? 'unassigned'))
            ->map(fn (int $value, string $key): array => compact('key', 'value'))->sortByDesc('value')->values()->all();
        $hasDue = Schema::hasColumn('tickets', 'due_at');
        $slaMet = $hasDue ? $resolved->filter(fn (Ticket $t): bool => $t->due_at && strtotime((string) $t->resolved_at) <= strtotime((string) $t->due_at))->count() : $resolved->count();
        $monthly = $rows->countBy(fn (Ticket $ticket): string => $ticket->created_at->format('Y-m'))->sortKeys()
            ->map(fn (int $count, string $month): array => compact('month', 'count'))->values()->all();

        return response()->json(['success' => true, 'data' => [
            'kpis' => [
                'total' => $rows->count(), 'open' => $rows->whereIn('status', ['open', 'assigned'])->count(),
                'inProgress' => $rows->where('status', 'in_progress')->count(),
                'overdue' => $hasDue ? $rows->filter(fn (Ticket $t): bool => $t->due_at && ! $t->resolved_at && $t->status !== 'closed' && strtotime((string) $t->due_at) < time())->count() : 0,
                'resolvedToday' => $resolved->filter(fn (Ticket $t): bool => $t->resolved_at?->isToday())->count(),
                'closedThisMonth' => $rows->filter(fn (Ticket $t): bool => $t->closed_at?->isCurrentMonth())->count(),
                'avgResolutionMinutes' => $resolved->count() ? $resolutionMinutes / $resolved->count() : 0,
                'slaCompliance' => $resolved->count() ? ($slaMet / $resolved->count()) * 100 : 100,
                'satisfaction' => $ratings->count() ? $ratings->avg('stars') : 0,
            ],
            'byCategory' => $countBy('category_id'), 'byDepartment' => $countBy('department_id'),
            'byPriority' => $countBy('priority'), 'byTechnician' => $countBy('assignee_id'), 'monthly' => $monthly,
        ]]);
    }
}
