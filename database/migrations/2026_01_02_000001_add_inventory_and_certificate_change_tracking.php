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
            $table->jsonb('tags')->default('[]');
            $table->text('notes')->nullable();
        });

        Schema::table('alert_preferences', function (Blueprint $table) {
            $table->boolean('certificate_change_alerts_enabled')->default(true);
        });

        Schema::table('check_results', function (Blueprint $table) {
            $table->string('previous_leaf_fingerprint_sha256', 64)->nullable();
            $table->boolean('certificate_changed')->default(false);

            $table->index(['endpoint_id', 'certificate_changed', 'observed_at'], 'check_results_certificate_changed_index');
        });

        DB::statement('ALTER TABLE alert_deliveries DROP CONSTRAINT alert_deliveries_type_check');
        DB::statement("ALTER TABLE alert_deliveries ADD CONSTRAINT alert_deliveries_type_check CHECK (notification_type IN ('threshold', 'incident', 'recovery', 'certificate_change'))");

        // Backfill change metadata for historical results so existing installations
        // immediately get a useful renewal history once the migration is applied.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                UPDATE check_results cr
                SET previous_leaf_fingerprint_sha256 = (
                        SELECT prev.leaf_fingerprint_sha256
                        FROM check_results prev
                        WHERE prev.endpoint_id = cr.endpoint_id
                          AND prev.leaf_fingerprint_sha256 IS NOT NULL
                          AND (
                              prev.observed_at < cr.observed_at
                              OR (prev.observed_at = cr.observed_at AND prev.id < cr.id)
                          )
                        ORDER BY prev.observed_at DESC, prev.id DESC
                        LIMIT 1
                    ),
                    certificate_changed = true
                WHERE cr.leaf_fingerprint_sha256 IS NOT NULL
                  AND EXISTS (
                      SELECT 1
                      FROM check_results prev
                      WHERE prev.endpoint_id = cr.endpoint_id
                        AND prev.leaf_fingerprint_sha256 IS NOT NULL
                        AND prev.leaf_fingerprint_sha256 <> cr.leaf_fingerprint_sha256
                        AND (
                            prev.observed_at < cr.observed_at
                            OR (prev.observed_at = cr.observed_at AND prev.id < cr.id)
                        )
                  )
            SQL);
        }
    }

    public function down(): void
    {
        DB::table('alert_deliveries')->where('notification_type', 'certificate_change')->delete();

        DB::statement('ALTER TABLE alert_deliveries DROP CONSTRAINT alert_deliveries_type_check');
        DB::statement("ALTER TABLE alert_deliveries ADD CONSTRAINT alert_deliveries_type_check CHECK (notification_type IN ('threshold', 'incident', 'recovery'))");

        Schema::table('check_results', function (Blueprint $table) {
            $table->dropIndex('check_results_certificate_changed_index');
            $table->dropColumn(['previous_leaf_fingerprint_sha256', 'certificate_changed']);
        });

        Schema::table('alert_preferences', function (Blueprint $table) {
            $table->dropColumn('certificate_change_alerts_enabled');
        });

        Schema::table('endpoints', function (Blueprint $table) {
            $table->dropColumn(['tags', 'notes']);
        });
    }
};
