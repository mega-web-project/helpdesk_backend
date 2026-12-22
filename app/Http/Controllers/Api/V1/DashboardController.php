<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\AuthorizesDeskRoles;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Notification;
use App\Models\Rating;
use App\Models\Ticket;
use App\Models\TicketEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DashboardController extends Controller
{
    use AuthorizesDeskRoles;

    public function index(Request $request): JsonResponse
    {
        $hasDueDate = Schema::hasColumn('tickets', 'due_at');
        $ticketQuery = Ticket::query();
        $isTechnician = $this->isIt($request) && ! $this->isManager($request);

        if ($isTechnician) {
            $ticketQuery->where('assignee_id', (string) $request->user()->getKey());
        } elseif (! $this->isIt($request)) {
            $userId = (string) $request->user()->getKey();
            $ticketQuery->where(function ($sub) use ($userId): void {
                $sub->where('requester_id', $userId)->orWhere('assignee_id', $userId);
            });
        }

        $summarySelect = <<<SQL
COUNT(*) as total,
SUM(CASE WHEN status IN ('open', 'assigned') THEN 1 ELSE 0 END) as open,
SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) as inProgress,
SUM(CASE WHEN status = 'pending_approval' THEN 1 ELSE 0 END) as pendingApproval,
SUM(CASE WHEN status IN ('waiting_user', 'waiting_vendor', 'waiting_parts') THEN 1 ELSE 0 END) as waiting,
SUM(CASE WHEN status = 'resolved' OR resolved_at IS NOT NULL THEN 1 ELSE 0 END) as resolvedCount,
SUM(CASE WHEN resolved_at IS NOT NULL AND DATE(resolved_at) = CURRENT_DATE THEN 1 ELSE 0 END) as resolvedToday
SQL;
        $summarySelect .= $hasDueDate
            ? ",\nSUM(CASE WHEN due_at IS NOT NULL AND resolved_at IS NULL AND status <> 'closed' AND due_at < CURRENT_TIMESTAMP THEN 1 ELSE 0 END) as overdue"
            : ",\n0 as overdue";

        $summary = (clone $ticketQuery)
            ->selectRaw($summarySelect)
            ->first();

        $resolvedSelect = ['created_at', 'resolved_at'];
        if ($hasDueDate) {
            $resolvedSelect[] = 'due_at';
        }

        $resolvedTickets = (clone $ticketQuery)
            ->whereNotNull('resolved_at')
            ->select($resolvedSelect)
            ->get();

        $resolvedCount = $resolvedTickets->count();
        $avgResolutionMinutes = 0.0;
        $slaCompliance = 100.0;
        if ($resolvedCount > 0) {
            $resolutionMinutes = $resolvedTickets->sum(function (object $ticket): float {
                return (strtotime((string) $ticket->resolved_at) - strtotime((string) $ticket->created_at)) / 60;
            });
            $avgResolutionMinutes = $resolutionMinutes / $resolvedCount;
            if ($hasDueDate) {
                $slaMet = $resolvedTickets->filter(function (object $ticket): bool {
                    return $ticket->due_at && strtotime((string) $ticket->resolved_at) <= strtotime((string) $ticket->due_at);
                })->count();
                $slaCompliance = ($slaMet / $resolvedCount) * 100;
            }
        }

        $countBy = function (string $field) use ($ticketQuery): array {
            return (clone $ticketQuery)
                ->select($field)
                ->selectRaw('COUNT(*) as value')
                ->groupBy($field)
                ->get()
                ->map(function (object $row) use ($field): array {
                    return [
                        'key' => $row->{$field} ?? 'unassigned',
                        'value' => (int) $row->value,
                    ];
                })
                ->values()
                ->all();
        };

        $monthExpression = match (DB::connection()->getDriverName()) {
            'sqlite' => "strftime('%Y-%m', created_at)",
            'mysql', 'mariadb' => "DATE_FORMAT(created_at, '%Y-%m')",
            default => "TO_CHAR(created_at, 'YYYY-MM')",
        };
        $monthly = (clone $ticketQuery)
            ->selectRaw("{$monthExpression} as month, COUNT(*) as count")
            ->groupByRaw($monthExpression)
            ->orderBy('month')
            ->get()
            ->map(fn (object $row): array => ['month' => $row->month, 'count' => (int) $row->count])
            ->values()
            ->all();

        $critical = (clone $ticketQuery)
            ->select([
                'id',
                'ticket_number',
                'subject',
                'status',
                'priority',
                'category_id',
                'department_id',
                'assignee_id',
                'created_at',
                'resolved_at',
                'closed_at',
            ])
            ->when($hasDueDate, function ($query): void {
                $query->addSelect('due_at');
            })
            ->where('priority', 'critical')
            ->where('status', '!=', 'closed')
            ->orderByDesc('created_at')
            ->limit(5)
            ->get();

        $ticketIds = (clone $ticketQuery)->select('id');
        $ratingsAverage = Rating::query()->whereIn('ticket_id', clone $ticketIds)->avg('stars') ?? 0;
        $events = TicketEvent::query()
            ->whereIn('ticket_id', clone $ticketIds)
            ->select('id', 'ticket_id', 'actor_id', 'event_type', 'detail', 'created_at')
            ->orderByDesc('created_at')
            ->limit(12)
            ->get();

        $notifications = Notification::query()
            ->where('user_id', (string) $request->user()->getKey())
            ->orderByDesc('created_at')
            ->limit(5)
            ->get();

        $closedThisMonth = (clone $ticketQuery)
            ->whereNotNull('closed_at')
            ->whereBetween('closed_at', [now()->startOfMonth(), now()->endOfMonth()])
            ->count();

        return response()->json([
            'success' => true,
            'data' => [
                'kpis' => [
                    'open' => (int) ($summary->open ?? 0),
                    'inProgress' => (int) ($summary->inProgress ?? 0),
                    'pendingApproval' => (int) ($summary->pendingApproval ?? 0),
                    'waiting' => (int) ($summary->waiting ?? 0),
                    'overdue' => (int) ($summary->overdue ?? 0),
                    'resolvedToday' => (int) ($summary->resolvedToday ?? 0),
                    'closedThisMonth' => $closedThisMonth,
                    'avgResolutionMinutes' => $avgResolutionMinutes,
                    'slaCompliance' => $slaCompliance,
                    'satisfaction' => (float) $ratingsAverage,
                    'total' => (int) ($summary->total ?? 0),
                ],
                'byCategory' => $countBy('category_id'),
                'byDepartment' => $countBy('department_id'),
                'byPriority' => $countBy('priority'),
                'byTechnician' => $countBy('assignee_id'),
                'monthly' => $monthly,
                'critical' => $critical->values()->all(),
                'events' => $events,
                'notifications' => $notifications,
                'notificationCount' => $notifications->whereNull('read_at')->count(),
                'announcementCount' => Announcement::query()->count(),
            ],
        ]);
    }
}
