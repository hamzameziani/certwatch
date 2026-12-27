<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('check_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('check_run_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('endpoint_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('observed_at');
            $table->string('contacted_ip', 45)->nullable();
            $table->string('network_outcome', 24);
            $table->string('verification_outcome', 24);
            $table->string('observation_outcome', 24);
            $table->string('error_category', 48)->nullable();
            $table->string('safe_error_message', 500)->nullable();
            $table->string('leaf_fingerprint_sha256', 64)->nullable();
            $table->string('subject', 500)->nullable();
            $table->string('issuer', 500)->nullable();
            $table->string('serial', 128)->nullable();
            $table->jsonb('san_dns_names')->nullable();
            $table->timestampTz('valid_from')->nullable();
            $table->timestampTz('valid_until')->nullable();
            $table->string('tls_protocol', 32)->nullable();
            $table->jsonb('chain_details')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['endpoint_id', 'observed_at', 'id'], 'check_results_endpoint_observed_index');
        });

        DB::statement("ALTER TABLE check_results ADD CONSTRAINT check_results_network_outcome_check CHECK (network_outcome IN ('ok', 'dns_failed', 'connect_failed', 'timeout', 'tls_error', 'blocked', 'internal'))");
        DB::statement("ALTER TABLE check_results ADD CONSTRAINT check_results_verification_outcome_check CHECK (verification_outcome IN ('verified', 'failed', 'indeterminate', 'not_attempted'))");
        DB::statement("ALTER TABLE check_results ADD CONSTRAINT check_results_observation_outcome_check CHECK (observation_outcome IN ('captured', 'failed', 'inconsistent', 'not_attempted'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('check_results');
    }
};
