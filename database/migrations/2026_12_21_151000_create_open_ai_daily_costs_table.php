<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('open_ai_daily_costs', function (Blueprint $table): void {
            $table->date('day');
            $table->string('project_id');
            $table->bigInteger('cost_usd_micros');
            $table->timestamps();
            $table->unique(['day', 'project_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('open_ai_daily_costs');
    }
};
