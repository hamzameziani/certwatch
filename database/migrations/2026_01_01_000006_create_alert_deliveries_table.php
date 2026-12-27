<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alert_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('endpoint_id')->constrained()->cascadeOnDelete();
            $table->foreignId('check_result_id')->nullable()->constrained()->nullOnDelete();
            $table->string('notification_type', 24);
            $table->unsignedInteger('incident_generation')->nullable();
            $table->string('fingerprint', 64)->nullable();
            $table->unsignedInteger('threshold_days')->nullable();
            $table->string('deduplication_key', 191)->unique();
            $table->string('state', 16)->default('pending');
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->string('last_error_safe', 500)->nullable();
            $table->timestampTz('reserved_at')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolution_note', 500)->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'created_at']);
            $table->index(['state', 'reserved_at']);
            $table->index(['endpoint_id', 'created_at']);
        });

        DB::statement("ALTER TABLE alert_deliveries ADD CONSTRAINT alert_deliveries_state_check CHECK (state IN ('pending', 'sending', 'sent', 'failed', 'unknown'))");
        DB::statement("ALTER TABLE alert_deliveries ADD CONSTRAINT alert_deliveries_type_check CHECK (notification_type IN ('threshold', 'incident', 'recovery'))");
        DB::statement('ALTER TABLE alert_deliveries ADD CONSTRAINT alert_deliveries_threshold_check CHECK (threshold_days IS NULL OR threshold_days > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_deliveries');
    }
};
