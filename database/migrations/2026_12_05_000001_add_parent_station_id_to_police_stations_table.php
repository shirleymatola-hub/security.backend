<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('police_stations') || Schema::hasColumn('police_stations', 'parent_station_id')) {
            return;
        }

        Schema::table('police_stations', function (Blueprint $table) {
            $table->unsignedBigInteger('parent_station_id')->nullable()->after('district_id');
            $table->index('parent_station_id');
        });

        // FK e restrição de auto-referência apenas quando suportado (PostgreSQL).
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE police_stations ADD CONSTRAINT police_stations_parent_station_id_foreign FOREIGN KEY (parent_station_id) REFERENCES police_stations(id) ON DELETE SET NULL');
            DB::statement('ALTER TABLE police_stations ADD CONSTRAINT police_stations_parent_not_self CHECK (parent_station_id IS NULL OR parent_station_id <> id)');
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('police_stations') || !Schema::hasColumn('police_stations', 'parent_station_id')) {
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE police_stations DROP CONSTRAINT IF EXISTS police_stations_parent_not_self');
            DB::statement('ALTER TABLE police_stations DROP CONSTRAINT IF EXISTS police_stations_parent_station_id_foreign');
        }

        Schema::table('police_stations', function (Blueprint $table) {
            $table->dropIndex(['parent_station_id']);
            $table->dropColumn('parent_station_id');
        });
    }
};
