<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('endpoints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('label', 100)->nullable();
            $table->string('hostname', 253);
            $table->unsignedInteger('port');
            $table->unsignedInteger('check_interval_minutes')->default(60);
            $table->boolean('enabled')->default(true);
            $table->timestampTz('next_check_at');
            $table->timestampTz('last_checked_at')->nullable();
            $table->unsignedBigInteger('latest_check_id')->nullable();
            $table->timestampsTz();

            $table->unique(['user_id', 'hostname', 'port']);
            $table->index(['enabled', 'next_check_at', 'id'], 'endpoints_due_index');
            $table->index(['user_id', 'created_at']);
        });

        DB::statement('ALTER TABLE endpoints ADD CONSTRAINT endpoints_port_check CHECK (port BETWEEN 1 AND 65535)');
        DB::statement('ALTER TABLE endpoints ADD CONSTRAINT endpoints_interval_check CHECK (check_interval_minutes > 0)');
        DB::statement('ALTER TABLE endpoints ADD CONSTRAINT endpoints_hostname_lowercase_check CHECK (hostname = lower(hostname))');
    }

    public function down(): void
    {
        Schema::dropIfExists('endpoints');
    }
};
