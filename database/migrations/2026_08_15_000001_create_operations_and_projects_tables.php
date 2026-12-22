<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teams', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name')->unique();
            $table->text('description')->nullable();
            $table->string('focus')->nullable();
            $table->uuid('lead_id')->nullable();
            $table->timestamps();
            $table->foreign('lead_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('team_members', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('team_id');
            $table->uuid('user_id');
            $table->timestamps();
            $table->unique(['team_id', 'user_id']);
            $table->foreign('team_id')->references('id')->on('teams')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('assets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('asset_tag')->unique();
            $table->string('name');
            $table->string('asset_type')->default('Laptop');
            $table->string('manufacturer')->nullable();
            $table->string('model')->nullable();
            $table->string('serial_number')->nullable();
            $table->string('status')->default('in_stock')->index();
            $table->string('condition')->default('good');
            $table->uuid('assigned_to')->nullable()->index();
            $table->uuid('department_id')->nullable();
            $table->string('location')->nullable();
            $table->string('supplier')->nullable();
            $table->date('purchase_date')->nullable();
            $table->date('warranty_expiry')->nullable();
            $table->decimal('cost', 12, 2)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->foreign('assigned_to')->references('id')->on('users')->nullOnDelete();
            $table->foreign('department_id')->references('id')->on('departments')->nullOnDelete();
        });

        Schema::create('device_assignments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('asset_id')->nullable();
            $table->uuid('inventory_item_id')->nullable();
            $table->string('serial_number')->nullable();
            $table->uuid('employee_id')->index();
            $table->uuid('issued_by')->nullable();
            $table->date('issue_date');
            $table->date('expected_return_date')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->uuid('returned_by')->nullable();
            $table->string('return_password')->nullable();
            $table->text('return_notes')->nullable();
            $table->string('condition')->default('good');
            $table->text('condition_notes')->nullable();
            $table->json('accessories')->nullable();
            $table->string('location')->nullable();
            $table->string('status')->default('issued');
            $table->string('policy_version')->default('v1.0');
            $table->string('signature_path')->nullable();
            $table->string('signed_name')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->timestamps();
            $table->foreign('asset_id')->references('id')->on('assets')->cascadeOnDelete();
            $table->foreign('employee_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('issued_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('returned_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('vault_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('category')->default('credential')->index();
            $table->string('platform')->nullable();
            $table->string('environment')->default('production');
            $table->string('url')->nullable();
            $table->string('docs_url')->nullable();
            $table->string('username')->nullable();
            $table->text('secret_value')->nullable();
            $table->text('notes')->nullable();
            $table->json('tags')->nullable();
            $table->uuid('owner_id')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->date('last_rotated_at')->nullable();
            $table->date('expires_at')->nullable();
            $table->longText('doc_content')->default('');
            $table->timestamps();
            $table->foreign('owner_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('inventory_categories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name')->unique();
            $table->text('description')->default('');
            $table->timestamps();
        });

        Schema::create('inventory_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('sku')->default('');
            $table->uuid('category_id')->nullable();
            $table->integer('quantity')->default(0);
            $table->string('unit')->default('pcs');
            $table->integer('reorder_level')->default(0);
            $table->string('location')->default('');
            $table->decimal('unit_cost', 12, 2)->nullable();
            $table->string('supplier')->default('');
            $table->text('notes')->default('');
            $table->timestamps();
            $table->foreign('category_id')->references('id')->on('inventory_categories')->nullOnDelete();
        });

        Schema::create('subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('vendor')->default('');
            $table->string('category')->default('software');
            $table->string('plan')->default('');
            $table->decimal('cost', 12, 2)->nullable();
            $table->string('currency')->default('NGN');
            $table->string('billing_cycle')->default('yearly');
            $table->integer('seats')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable()->index();
            $table->boolean('auto_renew')->default(false);
            $table->string('status')->default('active');
            $table->uuid('owner_id')->nullable();
            $table->string('account_url')->nullable();
            $table->text('notes')->default('');
            $table->string('invoice_path')->nullable();
            $table->string('invoice_name')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();
            $table->foreign('owner_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('projects', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('code');
            $table->text('description')->default('');
            $table->string('status')->default('planning');
            $table->string('priority')->default('medium');
            $table->date('start_date')->nullable();
            $table->date('target_date')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->uuid('owner_id')->nullable();
            $table->uuid('department_id')->nullable();
            $table->decimal('budget', 14, 2)->nullable();
            $table->string('color')->default('orange');
            $table->uuid('created_by')->nullable();
            $table->timestamps();
            $table->foreign('owner_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('department_id')->references('id')->on('departments')->nullOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('project_members', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('project_id');
            $table->uuid('user_id');
            $table->string('project_role')->default('member');
            $table->timestamps();
            $table->unique(['project_id', 'user_id']);
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('project_milestones', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('project_id');
            $table->string('title');
            $table->text('description')->default('');
            $table->date('due_date')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
        });

        Schema::create('project_tasks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('project_id');
            $table->uuid('parent_task_id')->nullable();
            $table->uuid('milestone_id')->nullable();
            $table->string('title');
            $table->text('description')->default('');
            $table->string('status')->default('todo');
            $table->string('priority')->default('medium');
            $table->uuid('assignee_id')->nullable();
            $table->date('due_date')->nullable();
            $table->decimal('estimate_hours', 10, 2)->default(0);
            $table->integer('position')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
            $table->foreign('milestone_id')->references('id')->on('project_milestones')->nullOnDelete();
            $table->foreign('assignee_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('project_tasks', function (Blueprint $table): void {
            $table->foreign('parent_task_id')->references('id')->on('project_tasks')->cascadeOnDelete();
        });

        Schema::create('task_checklist_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('task_id');
            $table->string('label');
            $table->boolean('done')->default(false);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->foreign('task_id')->references('id')->on('project_tasks')->cascadeOnDelete();
        });

        Schema::create('project_comments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('project_id');
            $table->uuid('task_id')->nullable();
            $table->uuid('author_id');
            $table->text('body')->default('');
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->timestamps();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
            $table->foreign('task_id')->references('id')->on('project_tasks')->cascadeOnDelete();
            $table->foreign('author_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('project_comment_reads', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('comment_id');
            $table->uuid('project_id');
            $table->uuid('user_id');
            $table->timestamp('read_at')->useCurrent();
            $table->unique(['comment_id', 'user_id']);
            $table->foreign('comment_id')->references('id')->on('project_comments')->cascadeOnDelete();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('task_time_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('project_id');
            $table->uuid('task_id')->nullable();
            $table->uuid('user_id');
            $table->decimal('hours', 10, 2);
            $table->date('entry_date');
            $table->text('note')->default('');
            $table->timestamps();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
            $table->foreign('task_id')->references('id')->on('project_tasks')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
        Schema::create('project_files', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('project_id');
            $table->uuid('task_id')->nullable();
            $table->uuid('uploader_id');
            $table->string('file_name');
            $table->string('file_path');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->timestamps();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
            $table->foreign('task_id')->references('id')->on('project_tasks')->cascadeOnDelete();
            $table->foreign('uploader_id')->references('id')->on('users')->cascadeOnDelete();
        });
        Schema::create('project_snapshots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('project_id');
            $table->date('snapshot_date');
            $table->integer('remaining_tasks')->default(0);
            $table->integer('total_tasks')->default(0);
            $table->decimal('remaining_hours', 10, 2)->default(0);
            $table->timestamps();
            $table->unique(['project_id', 'snapshot_date']);
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['project_snapshots', 'project_files', 'task_time_entries', 'project_comment_reads', 'project_comments', 'task_checklist_items', 'project_tasks', 'project_milestones', 'project_members', 'projects', 'subscriptions', 'inventory_items', 'inventory_categories', 'vault_items', 'device_assignments', 'assets', 'team_members', 'teams'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

