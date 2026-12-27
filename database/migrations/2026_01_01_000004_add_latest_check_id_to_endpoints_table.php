<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('endpoints', function (Blueprint $table) {
            $table->foreign('latest_check_id')->references('id')->on('check_results')->nullOnDelete();
        });

        // A check result must belong to the same endpoint as its run.
        DB::statement('CREATE INDEX check_results_endpoint_run_index ON check_results (endpoint_id, check_run_id)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS check_results_endpoint_run_index');

        Schema::table('endpoints', function (Blueprint $table) {
            $table->dropForeign(['latest_check_id']);
        });
    }
};
