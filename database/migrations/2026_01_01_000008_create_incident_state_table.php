<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incident_state', function (Blueprint $table) {
            $table->id();
            $table->foreignId('endpoint_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('currently_open')->default(false);
            $table->unsignedInteger('generation')->default(0);
            $table->timestampTz('opened_at')->nullable();
            $table->string('last_problem_category', 32)->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incident_state');
    }
};
