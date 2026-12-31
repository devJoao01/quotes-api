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
        Schema::create('asaas_customers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('asaas_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->string('document', 14);
            $table->uuid('external_reference')->unique();
            $table->string('external_id')->nullable();
            $table->enum('status', ['pending', 'creating', 'uncertain', 'linked'])->default('pending');
            $table->timestampTz('creation_started_at')->nullable();
            $table->timestampTz('linked_at')->nullable();
            $table->timestampsTz();
            $table->unique(['asaas_account_id', 'client_id']);
            $table->unique(['asaas_account_id', 'document']);
            $table->unique(['asaas_account_id', 'external_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('asaas_customers');
    }
};
