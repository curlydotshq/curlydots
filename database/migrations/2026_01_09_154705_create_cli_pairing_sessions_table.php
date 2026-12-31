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
        // Used for browser based authentication
        Schema::create('cli_pairing_sessions', function (Blueprint $table) {
            $table->id();
            // The external identifier so we don't share an incrementing ID with the CLI
            $table->uuid('public_id')->unique();
            // Hash of the code so we can validate it without storing it in plain text
            $table->string('pairing_code_hash', 96);
            // We only want a unique constraint of pending pairings.
            $table->string('pending_pairing_code_hash', 96)
                ->virtualAs("case when status = 'pending' then pairing_code_hash else null end");
            $table->string('device_label', 60);
            $table->string('fingerprint_hash', 128)->index();
            $table->string('cli_version', 20);
            $table->string('status', 20)->default('pending')->index();
            // The token the user can use to poll for status updates on the browser based authentication status.
            $table->string('poll_token_hash', 255)->index();
            $table->json('scopes')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->foreignId('project_id')->nullable()->constrained('projects');
            $table->timestamp('expires_at')->index();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('denied_at')->nullable();
            $table->string('denied_reason', 255)->nullable();
            $table->timestamps();

            $table->unique('pending_pairing_code_hash', 'cli_pairing_pending_code_unique');
            $table->index('pairing_code_hash', 'cli_pairing_sessions_pairing_code_hash_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cli_pairing_sessions');
    }
};
