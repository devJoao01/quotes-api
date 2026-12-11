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
        Schema::create('quotes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->index()->constrained()->restrictOnDelete();
            $table->string('number')->unique();
            $table->foreignId('approved_version_id')->nullable();
            $table->string('work_status')->default('open');
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();

            $table->index(['approved_version_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('quotes');
    }
};
