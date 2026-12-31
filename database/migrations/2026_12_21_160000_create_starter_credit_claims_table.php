<?php

use App\Modules\Billing\Services\StarterCreditClaims;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('starter_credit_claims', function (Blueprint $table) {
            $table->char('fingerprint', 64)->primary();
        });

        app(StarterCreditClaims::class)->importExisting();
    }

    public function down(): void
    {
        Schema::dropIfExists('starter_credit_claims');
    }
};
