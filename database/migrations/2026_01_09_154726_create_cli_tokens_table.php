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
        Schema::create('cli_tokens', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('type', 20);
            $table->string('name', 120);
            $table->json('scopes');
            $table->string('token_hash', 255);
            $table->string('secret_suffix', 6);
            $table->string('refresh_token_hash', 255)->nullable();
            $table->string('refresh_secret_suffix', 6)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->foreignId('project_id')->nullable()->constrained('projects');
            $table->foreignId('issued_via_pairing_id')->nullable()->constrained('cli_pairing_sessions');
            $table->json('automation_meta')->nullable();
            $table->timestamp('last_used_at')->nullable()->index();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('deactivated_at')->nullable()->index();
            $table->timestamps();

            $table->unique('token_hash', 'cli_tokens_token_hash_unique');
            $table->index(['user_id', 'deactivated_at'], 'cli_tokens_user_active_index');
            $table->index(['project_id', 'deactivated_at'], 'cli_tokens_project_active_index');
            $table->index(['issued_via_pairing_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cli_tokens');
    }
};
