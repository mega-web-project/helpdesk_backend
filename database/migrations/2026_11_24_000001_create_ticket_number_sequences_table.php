<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_number_sequences', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->timestamps();
        });

        // Seed the sequence past tickets created before this migration. Inserting the
        // explicit ID advances both MySQL and SQLite auto-increment counters.
        $highestNumber = 0;

        foreach (DB::table('tickets')->pluck('ticket_number') as $ticketNumber) {
            if (preg_match('/^TKT-(\d+)$/', $ticketNumber, $matches)) {
                $highestNumber = max($highestNumber, (int) $matches[1]);
            }
        }

        if ($highestNumber > 0) {
            $now = now();

            DB::table('ticket_number_sequences')->insert([
                'id' => $highestNumber,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_number_sequences');
    }
};
