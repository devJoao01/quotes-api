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
        Schema::create('quote_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('quote_id')->constrained()->restrictOnDelete();
            $table->integer('version_number');
            $table->string('status')->default('draft');
            $table->jsonb('client_snapshot');
            $table->text('service_address');
            $table->text('description');
            $table->bigInteger('total_cents');
            $table->text('payment_terms')->nullable();
            $table->text('change_reason')->nullable();
            $table->string('approval_token_hash')->nullable()->unique();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->text('client_feedback')->nullable();
            $table->timestampsTz();

            $table->unique(['quote_id', 'version_number']);
            $table->unique(['id', 'quote_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('quote_versions');
    }
};
