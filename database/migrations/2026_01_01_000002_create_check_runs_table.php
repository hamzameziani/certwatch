<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('check_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('endpoint_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('trigger', 16);
            $table->string('state', 16)->default('queued');
            $table->timestampTz('scheduled_for')->nullable();
            $table->string('dispatch_key', 120)->unique();
            $table->timestampTz('queued_at')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->string('error_category', 64)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->timestampsTz();

            $table->index(['endpoint_id', 'state']);
            $table->index(['state', 'queued_at']);
            $table->index(['state', 'started_at']);
        });

        DB::statement("ALTER TABLE check_runs ADD CONSTRAINT check_runs_trigger_check CHECK (trigger IN ('scheduled', 'manual'))");
        DB::statement("ALTER TABLE check_runs ADD CONSTRAINT check_runs_state_check CHECK (state IN ('queued', 'running', 'completed', 'failed'))");

        // At most one active (queued or running) check per endpoint, enforced by the database.
        DB::statement("CREATE UNIQUE INDEX check_runs_one_active_per_endpoint ON check_runs (endpoint_id) WHERE state IN ('queued', 'running')");
    }

    public function down(): void
    {
        Schema::dropIfExists('check_runs');
    }
};
