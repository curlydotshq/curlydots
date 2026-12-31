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
            Schema::table('cli_tokens', function (Blueprint $table): void {
                $table->dropForeign(['project_id']);

                $table->foreign('project_id')
                    ->references('id')
                    ->on('projects')
                    ->cascadeOnDelete();
            });

            Schema::table('cli_pairing_sessions', function (Blueprint $table): void {
                $table->dropForeign(['project_id']);

                $table->foreign('project_id')
                    ->references('id')
                    ->on('projects')
                    ->cascadeOnDelete();
            });
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::withoutForeignKeyConstraints(function (): void {
            Schema::table('cli_pairing_sessions', function (Blueprint $table): void {
                $table->dropForeign(['project_id']);

                $table->foreign('project_id')
                    ->references('id')
                    ->on('projects');
            });

            Schema::table('cli_tokens', function (Blueprint $table): void {
                $table->dropForeign(['project_id']);

                $table->foreign('project_id')
                    ->references('id')
                    ->on('projects');
            });
        });
    }
};
