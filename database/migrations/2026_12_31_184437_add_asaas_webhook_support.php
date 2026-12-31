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
        Schema::table('asaas_accounts', function (Blueprint $table): void {
            $table->string('webhook_token')->nullable();
        });

        Schema::create('asaas_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('asaas_account_id')->constrained()->restrictOnDelete();
            $table->string('external_id');
            $table->string('event', 80);
            $table->string('payment_external_id')->nullable();
            $table->string('payment_reference')->nullable();
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error', 80)->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->timestampsTz();
            $table->unique(['asaas_account_id', 'external_id'], 'asaas_webhook_events_account_external_unique');
            $table->index(['status', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('asaas_webhook_events');
        Schema::table('asaas_accounts', function (Blueprint $table): void {
            $table->dropColumn('webhook_token');
        });
    }
};
