<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->index('status', 'tickets_status_idx');
            $table->index('priority', 'tickets_priority_idx');
            $table->index('category_id', 'tickets_category_id_idx');
            $table->index('department_id', 'tickets_department_id_idx');
            $table->index('requester_id', 'tickets_requester_id_idx');
            $table->index('assignee_id', 'tickets_assignee_id_idx');
            $table->index('created_at', 'tickets_created_at_idx');
            $table->index('resolved_at', 'tickets_resolved_at_idx');
            $table->index('closed_at', 'tickets_closed_at_idx');
        });

        Schema::table('ticket_events', function (Blueprint $table): void {
            $table->index('created_at', 'ticket_events_created_at_idx');
            $table->index('ticket_id', 'ticket_events_ticket_id_idx');
        });

        Schema::table('ratings', function (Blueprint $table): void {
            $table->index('ticket_id', 'ratings_ticket_id_idx');
        });

        Schema::table('notifications', function (Blueprint $table): void {
            $table->index('user_id', 'notifications_user_id_idx');
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->index('owner_id', 'projects_owner_id_idx');
            $table->index('status', 'projects_status_idx');
            $table->index('priority', 'projects_priority_idx');
            $table->index('target_date', 'projects_target_date_idx');
        });

        Schema::table('project_members', function (Blueprint $table): void {
            $table->index('user_id', 'project_members_user_id_idx');
        });

        Schema::table('project_tasks', function (Blueprint $table): void {
            $table->index('project_id', 'project_tasks_project_id_idx');
            $table->index('status', 'project_tasks_status_idx');
            $table->index('due_date', 'project_tasks_due_date_idx');
            $table->index('assignee_id', 'project_tasks_assignee_id_idx');
        });

        Schema::table('project_milestones', function (Blueprint $table): void {
            $table->index('project_id', 'project_milestones_project_id_idx');
            $table->index('due_date', 'project_milestones_due_date_idx');
        });

        Schema::table('project_comments', function (Blueprint $table): void {
            $table->index('project_id', 'project_comments_project_id_idx');
        });

        Schema::table('project_files', function (Blueprint $table): void {
            $table->index('project_id', 'project_files_project_id_idx');
        });

        Schema::table('task_time_entries', function (Blueprint $table): void {
            $table->index('project_id', 'task_time_entries_project_id_idx');
        });

        Schema::table('project_snapshots', function (Blueprint $table): void {
            $table->index('project_id', 'project_snapshots_project_id_idx');
        });
    }

    public function down(): void
    {
        Schema::table('project_snapshots', function (Blueprint $table): void {
            $table->dropIndex('project_snapshots_project_id_idx');
        });

        Schema::table('task_time_entries', function (Blueprint $table): void {
            $table->dropIndex('task_time_entries_project_id_idx');
        });

        Schema::table('project_files', function (Blueprint $table): void {
            $table->dropIndex('project_files_project_id_idx');
        });

        Schema::table('project_comments', function (Blueprint $table): void {
            $table->dropIndex('project_comments_project_id_idx');
        });

        Schema::table('project_milestones', function (Blueprint $table): void {
            $table->dropIndex('project_milestones_due_date_idx');
            $table->dropIndex('project_milestones_project_id_idx');
        });

        Schema::table('project_tasks', function (Blueprint $table): void {
            $table->dropIndex('project_tasks_assignee_id_idx');
            $table->dropIndex('project_tasks_due_date_idx');
            $table->dropIndex('project_tasks_status_idx');
            $table->dropIndex('project_tasks_project_id_idx');
        });

        Schema::table('project_members', function (Blueprint $table): void {
            $table->dropIndex('project_members_user_id_idx');
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->dropIndex('projects_target_date_idx');
            $table->dropIndex('projects_priority_idx');
            $table->dropIndex('projects_status_idx');
            $table->dropIndex('projects_owner_id_idx');
        });

        Schema::table('notifications', function (Blueprint $table): void {
            $table->dropIndex('notifications_user_id_idx');
        });

        Schema::table('ratings', function (Blueprint $table): void {
            $table->dropIndex('ratings_ticket_id_idx');
        });

        Schema::table('ticket_events', function (Blueprint $table): void {
            $table->dropIndex('ticket_events_ticket_id_idx');
            $table->dropIndex('ticket_events_created_at_idx');
        });

        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropIndex('tickets_closed_at_idx');
            $table->dropIndex('tickets_resolved_at_idx');
            $table->dropIndex('tickets_created_at_idx');
            $table->dropIndex('tickets_assignee_id_idx');
            $table->dropIndex('tickets_requester_id_idx');
            $table->dropIndex('tickets_department_id_idx');
            $table->dropIndex('tickets_category_id_idx');
            $table->dropIndex('tickets_priority_idx');
            $table->dropIndex('tickets_status_idx');
        });
    }
};