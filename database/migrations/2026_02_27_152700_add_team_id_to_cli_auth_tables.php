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
        Schema::table('cli_tokens', function (Blueprint $table): void {
            $table->foreignId('team_id')->nullable()->after('user_id')->constrained('teams');
            $table->index(['team_id', 'deactivated_at'], 'cli_tokens_team_active_index');
        });

        Schema::table('cli_pairing_sessions', function (Blueprint $table): void {
            $table->foreignId('team_id')->nullable()->after('user_id')->constrained('teams');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('cli_tokens', function (Blueprint $table): void {
            $table->dropIndex('cli_tokens_team_active_index');
            $table->dropConstrainedForeignId('team_id');
        });

        Schema::table('cli_pairing_sessions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('team_id');
        });
    }
};
