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
        Schema::table('team_ai_provider_keys', function (Blueprint $table): void {
            $table->text('encrypted_key')->nullable()->change();
        });
        Schema::create('team_vault_operations', function (Blueprint $table): void {
            $table->foreignId('team_id')->primary()->constrained()->cascadeOnDelete();
            $table->ulid('operation_id')->unique();
            $table->string('status', 16);
            $table->text('encrypted_request')->nullable();
            $table->timestamp('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('team_ai_provider_keys', function (Blueprint $table): void {
            $table->text('encrypted_key')->nullable(false)->change();
        });
        Schema::dropIfExists('team_vault_operations');
    }
};
