<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tickets', 'due_at')) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->timestamp('due_at')->nullable();
            });
        }

        $defaults = [
            'critical' => 240,
            'high' => 480,
            'medium' => 1440,
            'low' => 4320,
        ];
        $targets = DB::table('sla_targets')->pluck('resolution_minutes', 'priority')->all();

        DB::table('tickets')
            ->whereNull('due_at')
            ->orderBy('id')
            ->chunkById(500, function ($tickets) use ($defaults, $targets): void {
                foreach ($tickets as $ticket) {
                    $minutes = (int) ($targets[$ticket->priority] ?? $defaults[$ticket->priority] ?? $defaults['medium']);
                    $dueAt = Carbon::parse($ticket->created_at)->addMinutes($minutes);

                    DB::table('tickets')
                        ->where('id', $ticket->id)
                        ->update(['due_at' => $dueAt]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('tickets', 'due_at')) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->dropColumn('due_at');
            });
        }
    }
};
