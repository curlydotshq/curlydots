<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('cli_token_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cli_token_id')->nullable()->constrained('cli_tokens')->nullOnDelete();
            $table->string('event', 30);
            $table->json('context');
            $table->timestamp('occurred_at')->index();
            $table->timestamps();

            $table->index(['cli_token_id', 'occurred_at'], 'cli_token_activity_token_time_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cli_token_activities');
    }
};
