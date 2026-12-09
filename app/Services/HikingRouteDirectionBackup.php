<?php

namespace App\Services;

use App\Models\HikingRoute;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Wm\WmPackage\Jobs\Track\UpdateEcTrackAwsJob;

/**
 * Valori precedenti dei percorsi modificati da osm2cai:fix-hiking-route-direction (oc:8931).
 *
 * Un file JSON per esecuzione: per ogni percorso id, geometria (EWKT) e properties come erano
 * prima della modifica. Il file si riscrive a ogni record, così resta valido anche se il command
 * si interrompe.
 */
class HikingRouteDirectionBackup
{
    /** @var array<int, array{id: int, geometry: string, properties: mixed}> */
    private array $entries = [];

    public function __construct(private readonly string $path) {}

    public function path(): string
    {
        return $this->path;
    }

    public function record(HikingRoute $route): void
    {
        $row = DB::selectOne(
            'SELECT ST_AsEWKT(geometry) AS geometry, properties FROM hiking_routes WHERE id = ?',
            [$route->id]
        );

        $this->entries[] = [
            'id' => $route->id,
            'geometry' => $row->geometry,
            'properties' => json_decode($row->properties ?? 'null', true),
        ];

        $directory = dirname($this->path);
        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        if (file_put_contents($this->path, json_encode($this->entries, JSON_PRETTY_PRINT)) === false) {
            throw new RuntimeException("Impossibile scrivere il backup in {$this->path}");
        }
    }

    /**
     * Rimette geometria e properties dei percorsi del file (o solo di $ids). Usa saveQuietly()
     * per non riavviare la catena DEM sulla geometria vecchia, poi riallinea il WMFE.
     *
     * @return int quanti percorsi ha ripristinato
     */
    public function restore(?array $ids = null): int
    {
        $entries = json_decode((string) file_get_contents($this->path), true);
        if (! is_array($entries)) {
            throw new RuntimeException("File di backup non leggibile: {$this->path}");
        }

        $restored = 0;
        foreach ($entries as $entry) {
            if ($ids !== null && ! in_array((int) $entry['id'], $ids, true)) {
                continue;
            }

            $route = HikingRoute::query()->find($entry['id']);
            if ($route === null) {
                continue;
            }

            $route->geometry = DB::selectOne(
                'SELECT ST_GeomFromEWKT(?)::geography AS geometry',
                [$entry['geometry']]
            )->geometry;
            $route->properties = $entry['properties'];
            $route->saveQuietly();
            UpdateEcTrackAwsJob::dispatch($route);
            $restored++;
        }

        return $restored;
    }
}
