<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('github_webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 36)->unique();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('translation_sync_run_id')->nullable()->constrained()->nullOnDelete();
            $table->string('delivery_id', 191)->nullable();
            $table->string('event', 64);
            $table->string('repository', 191);
            $table->string('ref', 255)->nullable();
            $table->string('branch', 191)->nullable();
            $table->string('commit_sha', 64)->nullable();
            $table->string('receipt_status', 32);
            $table->string('cli_sync_status', 32)->nullable();
            $table->string('reason_code', 64)->nullable();
            $table->text('message')->nullable();
            $table->unsignedSmallInteger('http_status');
            $table->timestamp('received_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'received_at']);
            $table->index(['project_id', 'receipt_status']);
            $table->index(['project_id', 'delivery_id']);
            $table->index('received_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('github_webhook_deliveries');
    }
};
