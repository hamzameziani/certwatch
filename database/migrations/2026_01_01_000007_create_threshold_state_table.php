<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('threshold_state', function (Blueprint $table) {
            $table->id();
            $table->foreignId('endpoint_id')->constrained()->cascadeOnDelete();
            $table->string('fingerprint_sha256', 64);
            $table->unsignedInteger('threshold_days');
            $table->string('state', 16);
            $table->timestampsTz();

            $table->unique(['endpoint_id', 'fingerprint_sha256', 'threshold_days'], 'threshold_state_unique');
            $table->index(['endpoint_id', 'fingerprint_sha256']);
        });

        DB::statement("ALTER TABLE threshold_state ADD CONSTRAINT threshold_state_state_check CHECK (state IN ('sent', 'superseded'))");
        DB::statement('ALTER TABLE threshold_state ADD CONSTRAINT threshold_state_days_check CHECK (threshold_days > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('threshold_state');
    }
};
