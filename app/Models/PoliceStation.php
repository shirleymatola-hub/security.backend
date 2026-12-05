<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PoliceStation extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'code',
        'address',
        'phone',
        'email',
        'latitude',
        'longitude',
        'district_id',
        'parent_station_id',
        'commander_id',
        'is_active',
    ];

        protected $casts = [
        'is_active' => 'boolean',
        'latitude' => 'double',
        'longitude' => 'double',
        'parent_station_id' => 'integer',
    ];

    public static function hierarchyColumnExists(): bool
    {
        static $exists = null;
        if ($exists === null) {
            $exists = \Illuminate\Support\Facades\Schema::hasColumn('police_stations', 'parent_station_id');
        }
        return $exists;
    }

    protected static function booted(): void
    {
        static::saving(function (self $station): void {
            if (!self::hierarchyColumnExists()) {
                return;
            }
            if ($station->parent_station_id === null) {
                return;
            }

            $parentId = (int) $station->parent_station_id;
            if ($station->exists && $parentId === (int) $station->getKey()) {
                throw new \InvalidArgumentException('Uma subunidade não pode ser subordinada a si própria.');
            }

            $seen = $station->exists ? [(int) $station->getKey()] : [];
            $cursor = $parentId;
            while ($cursor !== null) {
                if (in_array($cursor, $seen, true)) {
                    throw new \InvalidArgumentException('Relacionamento circular detectado na hierarquia policial.');
                }
                $seen[] = $cursor;
                $cursor = self::query()->whereKey($cursor)->value('parent_station_id');
                $cursor = $cursor !== null ? (int) $cursor : null;
            }
        });
    }

    /**
     * Get the district that owns the police station.
     */
    public function parentStation(): BelongsTo
    {
        return $this->belongsTo(PoliceStation::class, 'parent_station_id');
    }

    public function childStations(): HasMany
    {
        return $this->hasMany(PoliceStation::class, 'parent_station_id');
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    /**
     * Get the commander of the police station.
     */
    public function commander(): BelongsTo
    {
        return $this->belongsTo(User::class, 'commander_id');
    }

    /**
     * Get the officers in this police station.
     */
    public function officers(): HasMany
    {
        return $this->hasMany(User::class, 'police_station_id');
    }

    /**
     * Get the incidents for this police station.
     */
    public function incidents(): HasMany
    {
        return $this->hasMany(Incident::class);
    }

    /**
     * Get the jurisdictions for this police station.
     */
    public function jurisdictions(): HasMany
    {
        return $this->hasMany(Jurisdiction::class);
    }

    /**
     * Unidades policiais (esquadras/postos) vinculadas a este posto policial formal.
     */
    public function unidadesPoliciais(): HasMany
    {
        return $this->hasMany(UnidadePolicia::class);
    }

    /**
     * Filtrar postos dentro da área de estudo (Município da Matola)
     */
    public function scopeWithinStudyArea($query)
    {
        return \App\Services\AreaDeEstudoSpatialFilter::apply($query, 'geometry', 'latitude', 'longitude');
    }

    /** Alias explícito para contextos operacionais/cartográficos. */
    public function scopeWithinAreaDeEstudo($query)
    {
        return $this->scopeWithinStudyArea($query);
    }

}
