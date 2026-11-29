<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        Schema::table('incidents', function (Blueprint $table) {
            $table->bigInteger('area_estudo_id')->nullable()->after('neighborhood_id');
        });

        DB::statement('ALTER TABLE incidents ADD CONSTRAINT fk_incidents_area_estudo
            FOREIGN KEY (area_estudo_id) REFERENCES "Area de Estudo"(id) ON DELETE SET NULL');

        DB::statement('CREATE INDEX idx_incidents_area_estudo_id ON incidents (area_estudo_id)');

        DB::statement('
            UPDATE incidents i
            SET area_estudo_id = matched.area_estudo_id
            FROM (
                SELECT DISTINCT ON (source.id) source.id,
                       CASE WHEN ae.id = 14 THEN 1 ELSE ae.id END AS area_estudo_id
                FROM incidents source
                JOIN "Area de Estudo" ae
                  ON ae.geom IS NOT NULL
                 AND ST_IsValid(ae.geom)
                 AND ST_Covers(
                     ST_Transform(ae.geom, 4326),
                     COALESCE(
                         source.geometry,
                         ST_SetSRID(ST_MakePoint(source.longitude::double precision, source.latitude::double precision), 4326)
                     )
                 )
                WHERE source.latitude IS NOT NULL
                  AND source.longitude IS NOT NULL
                ORDER BY source.id,
                         CASE WHEN ae.id = 1 THEN 0 ELSE 1 END,
                         ae.id
            ) matched
            WHERE i.id = matched.id
        ');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        Schema::table('incidents', function (Blueprint $table) {
            $table->dropForeign('fk_incidents_area_estudo');
            $table->dropIndex('idx_incidents_area_estudo_id');
            $table->dropColumn('area_estudo_id');
        });
    }
};
