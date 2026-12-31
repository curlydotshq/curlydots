<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::withoutForeignKeyConstraints(function (): void {
            Schema::table('cli_tokens', function (Blueprint $table): void {
                $table->dropForeign(['issued_via_pairing_id']);
                $table->foreign('issued_via_pairing_id')->references('id')->on('cli_pairing_sessions')->nullOnDelete();
                $table->dropForeign(['user_id']);
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });

            Schema::table('cli_pairing_sessions', function (Blueprint $table): void {
                $table->dropForeign(['user_id']);
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        });
    }

    public function down(): void
    {
        Schema::withoutForeignKeyConstraints(function (): void {
            Schema::table('cli_pairing_sessions', function (Blueprint $table): void {
                $table->dropForeign(['user_id']);
                $table->foreign('user_id')->references('id')->on('users');
            });

            Schema::table('cli_tokens', function (Blueprint $table): void {
                $table->dropForeign(['user_id']);
                $table->foreign('user_id')->references('id')->on('users');
                $table->dropForeign(['issued_via_pairing_id']);
                $table->foreign('issued_via_pairing_id')->references('id')->on('cli_pairing_sessions');
            });
        });
    }
};
