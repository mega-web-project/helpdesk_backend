<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Budget tracking per project. projects.budget stays the approved total;
     * budget lines split it into planned allocations, and expenses record what
     * was actually spent, optionally against one of those lines.
     */
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->string('currency', 3)->default('NGN')->after('budget');
        });

        Schema::create('project_budget_lines', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('project_id')->index();
            $table->string('category', 60);
            $table->string('description', 300)->default('');
            $table->decimal('planned_amount', 14, 2)->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->uuid('created_by')->nullable();
            $table->timestamps();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('project_expenses', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('project_id')->index();
            $table->uuid('budget_line_id')->nullable()->index();
            $table->string('description', 300);
            $table->string('vendor', 160)->nullable();
            $table->string('reference', 120)->nullable();
            $table->decimal('amount', 14, 2);
            $table->date('expense_date');
            $table->string('status', 20)->default('paid');
            $table->text('note')->default('');
            $table->uuid('recorded_by')->nullable();
            $table->timestamps();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
            $table->foreign('budget_line_id')->references('id')->on('project_budget_lines')->nullOnDelete();
            $table->foreign('recorded_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_expenses');
        Schema::dropIfExists('project_budget_lines');
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn('currency');
        });
    }
};
