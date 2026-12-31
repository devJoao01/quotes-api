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
        Schema::create('asaas_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('environment', 16);
            $table->string('agency', 64);
            $table->string('account', 64);
            $table->string('account_digit', 64);
            $table->text('api_key')->nullable();
            $table->uuid('connection_version');
            $table->timestampTz('verified_at');
            $table->timestampTz('disconnected_at')->nullable();
            $table->timestampsTz();
            $table->unique(['user_id', 'environment']);
            $table->unique(['environment', 'agency', 'account', 'account_digit'], 'asaas_accounts_identity_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('asaas_accounts');
    }
};
