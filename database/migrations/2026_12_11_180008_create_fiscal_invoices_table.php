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
        Schema::create('fiscal_invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('quote_version_id')->index()->constrained()->restrictOnDelete();
            $table->string('provider')->default('nfe_io');
            $table->string('environment')->default('development');
            $table->string('external_id')->nullable();
            $table->string('request_key')->unique();
            $table->string('status')->default('requested');
            $table->bigInteger('amount_cents');
            $table->jsonb('request_snapshot');
            $table->text('pdf_url')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampTz('requested_at');
            $table->timestampTz('issued_at')->nullable();
            $table->timestampsTz();

            $table->unique(['provider', 'environment', 'external_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fiscal_invoices');
    }
};
