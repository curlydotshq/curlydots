<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::withoutForeignKeyConstraints(function (): void {
            foreach (['cli_tokens', 'cli_pairing_sessions'] as $tableName) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropForeign(['team_id']);

                    $table->foreign('team_id')
                        ->references('id')
                        ->on('teams')
                        ->cascadeOnDelete();
                });
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::withoutForeignKeyConstraints(function (): void {
            foreach (['cli_pairing_sessions', 'cli_tokens'] as $tableName) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropForeign(['team_id']);

                    $table->foreign('team_id')
                        ->references('id')
                        ->on('teams');
                });
            }
        });
    }
};
