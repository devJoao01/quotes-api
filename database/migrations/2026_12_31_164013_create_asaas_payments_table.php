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
        Schema::table('asaas_customers', function (Blueprint $table): void {
            $table->unique(['id', 'asaas_account_id'], 'asaas_customers_id_account_unique');
        });

        Schema::create('asaas_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('asaas_account_id')->constrained()->restrictOnUpdate()->restrictOnDelete();
            $table->foreignId('asaas_customer_id');
            $table->uuid('external_reference')->unique();
            $table->string('external_id')->nullable();
            $table->bigInteger('amount_cents');
            $table->date('due_date');
            $table->string('description', 500)->nullable();
            $table->enum('creation_status', ['pending', 'creating', 'uncertain', 'created'])->default('pending');
            $table->string('payment_status')->nullable();
            $table->timestampTz('creation_started_at')->nullable();
            $table->timestampsTz();

            $table->unique(['asaas_account_id', 'external_id']);
            $table->index(['asaas_customer_id', 'asaas_account_id'], 'asaas_payments_customer_account_index');
            $table->foreign(['asaas_customer_id', 'asaas_account_id'], 'asaas_payments_customer_account_foreign')
                ->references(['id', 'asaas_account_id'])
                ->on('asaas_customers')
                ->restrictOnUpdate()
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('asaas_payments');

        Schema::table('asaas_customers', function (Blueprint $table): void {
            $table->dropUnique('asaas_customers_id_account_unique');
        });
    }
};
