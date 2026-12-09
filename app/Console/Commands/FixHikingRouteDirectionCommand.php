<?php

namespace App\Console\Commands;

use App\Models\HikingRoute;
use App\Services\HikingRouteDirectionBackup;
use App\Services\HikingRouteDirectionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Wm\WmPackage\Jobs\Track\UpdateEcTrackAwsJob;
use Wm\WmPackage\Jobs\Track\UpdateEcTrackDemJob;

/**
 * Riporta nel verso dei membri della relazione OSM le geometrie dei sentieri salvate al
 * contrario, e su richiesta ricalcola dem_data dei sentieri a più parti incoerenti (oc:8931).
 *
 * Il giro passa da un salvataggio normale del modello: l'observer avvia la catena di wm-package
 * (DEM, manual_data, quote 3D, PBF, WMFE). Non tocca le tappe SI, manual_data, lo stato di
 * validazione né la segnaletica.
 */
class FixHikingRouteDirectionCommand extends Command
{
    protected $signature = 'osm2cai:fix-hiking-route-direction
                            {--dry-run : Elenca i percorsi senza scrivere nulla}
                            {--recompute-dem : Ricalcola dem_data dei sentieri a più parti incoerenti}
                            {--id=* : Limita il command a questi id}
                            {--limit= : Numero massimo di percorsi da modificare}
                            {--restore= : File di backup da cui ripristinare i valori precedenti}';

    protected $description = 'Flips hiking route geometries saved against OSM member order and optionally recomputes dem_data (oc:8931)';

    public function handle(HikingRouteDirectionService $direction): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $recomputeDem = (bool) $this->option('recompute-dem');
        $ids = array_map('intval', (array) $this->option('id'));
        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;

        if ($this->option('restore') !== null) {
            return $this->restore((string) $this->option('restore'), $ids);
        }

        if ($isDryRun) {
            $this->warn('DRY RUN: nessuna scrittura.');
        }

        $backup = $isDryRun ? null : new HikingRouteDirectionBackup(
            storage_path('app/oc-8931/'.now()->format('Y-m-d_His').'.json')
        );

        $flipped = 0;
        $recomputed = 0;
        $undecidable = [];
        $rows = [];

        $query = HikingRoute::query()
            ->where('app_id', HikingRoute::OSM2CAI_APP_ID)
            ->whereNotNull('geometry')
            ->select('hiking_routes.*')
            ->selectRaw('ST_AsGeoJSON(geometry) AS geometry_geojson');
        if ($ids !== []) {
            $query->whereIn('id', $ids);
        }

        $query->chunkById(100, function ($routes) use (
            $direction, $isDryRun, $recomputeDem, $limit, $backup,
            &$flipped, &$recomputed, &$undecidable, &$rows
        ) {
            foreach ($routes as $route) {
                if ($limit !== null && $flipped + $recomputed >= $limit) {
                    return false;
                }

                $saved = json_decode($route->geometry_geojson, true) ?? [];
                $reference = $route->osmfeatures_data['geometry'] ?? null;
                $reversed = $direction->isReversed($saved, $reference);

                if ($reversed === true) {
                    $rows[] = [$route->id, $route->osm2cai_status, 'geometria girata'];
                    if (! $isDryRun) {
                        $this->flip($route, $backup);
                    }
                    $flipped++;

                    continue;
                }

                if ($reversed === null && count($saved['coordinates'] ?? []) === 1) {
                    $undecidable[] = $route->id;

                    continue;
                }

                if ($recomputeDem && $direction->hasIncoherentParts($saved) && ! empty($route->properties['dem_data'])) {
                    $rows[] = [$route->id, $route->osm2cai_status, 'dem_data ricalcolato'];
                    if (! $isDryRun) {
                        $backup->record($route);
                        // updateDemData salva in modo quieto: senza UpdateEcTrackAwsJob il WMFE resterebbe vecchio.
                        $model = $this->withoutHelperColumns($route);
                        Bus::chain([new UpdateEcTrackDemJob($model), new UpdateEcTrackAwsJob($model)])->dispatch();
                    }
                    $recomputed++;
                }
            }
        });

        if ($rows !== []) {
            $this->table(['id', 'SDA', 'azione'], $rows);
        }
        if ($undecidable !== [] && $this->output->isVerbose()) {
            $this->line('Non decidibili (id): '.implode(', ', $undecidable));
        }

        $this->info("Geometrie girate: {$flipped}");
        $this->info("dem_data ricalcolati: {$recomputed}");
        $this->info('Non decidibili: '.count($undecidable));
        if ($backup !== null && ($flipped + $recomputed) > 0) {
            $this->info('Backup dei valori precedenti: '.$backup->path());
        }

        return self::SUCCESS;
    }

    /** Ripristina dal file di backup e termina, senza selezionare né modificare altro. */
    private function restore(string $path, array $ids): int
    {
        if (! is_file($path)) {
            $this->error("File di backup non trovato: {$path}");

            return self::FAILURE;
        }

        $restored = (new HikingRouteDirectionBackup($path))->restore($ids !== [] ? $ids : null);
        $this->info("Percorsi ripristinati: {$restored}");

        return self::SUCCESS;
    }

    /** Gira la geometria e la salva normalmente, così parte la catena di wm-package. */
    private function flip(HikingRoute $route, HikingRouteDirectionBackup $backup): void
    {
        $backup->record($route);

        $reversed = DB::selectOne(
            'SELECT ST_Reverse(geometry::geometry)::geography AS geometry FROM hiking_routes WHERE id = ?',
            [$route->id]
        )->geometry;

        $model = $this->withoutHelperColumns($route);
        $model->geometry = $reversed;
        $model->save();
    }

    /** Il modello senza la colonna di comodo geometry_geojson, che non esiste nella tabella. */
    private function withoutHelperColumns(HikingRoute $route): HikingRoute
    {
        return HikingRoute::query()->findOrFail($route->id);
    }
}
