<?php

namespace App\Console\Commands;

use App\Models\HikingRoute;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;
use Wm\WmPackage\Jobs\Track\UpdateEcTrackAwsJob;
use Wm\WmPackage\Jobs\Track\UpdateEcTrackDemJob;
use Wm\WmPackage\Services\Models\EcTrackService;

/**
 * Riporta nel verso dei membri della relazione OSM le geometrie dei sentieri salvate al
 * contrario, e su richiesta ricalcola dem_data dei sentieri a più parti incoerenti (oc:8931).
 *
 * Il giro passa da un salvataggio normale del modello: l'observer avvia la catena di wm-package
 * (DEM, manual_data, quote 3D, PBF, WMFE). Non tocca le tappe SI, lo stato di validazione né la
 * segnaletica.
 *
 * Sui percorsi validati (SDA 4) la sync da osmfeatures non aggiorna i campi DEM di primo livello:
 * dopo il giro restano invertiti e la catena li ricopierebbe in manual_data. Per questo la catena
 * dei percorsi girati gira in modo sincrono dentro il command, e subito dopo il command riscrive
 * quei campi dal nuovo dem_data e svuota manual_data.
 *
 * Il verso di riferimento è la geometria di osmfeatures (`osmfeatures_data.geometry`): una parte
 * per way, nell'ordine dei membri. La partenza è il capo della prima parte che non tocca la
 * seconda, l'arrivo il capo dell'ultima che non tocca la penultima.
 *
 * Prima di ogni modifica id, azione, geometria e properties del percorso vanno in un file JSON in
 * storage/app/oc-8931/, da cui --restore li rimette.
 *
 * Command una tantum: si può rimuovere dopo l'esecuzione in produzione.
 */
class FixHikingRouteDirectionCommand extends Command
{
    /** Distanza massima, in metri, tra un capo della geometria salvata e un capo di riferimento. */
    private const END_TOLERANCE_METERS = 50;

    /** Metri per grado di latitudine, per la distanza approssimata fra due punti. */
    private const METERS_PER_DEGREE = 111000;

    private const BACKUP_FLIP = 'flip';

    private const BACKUP_RECOMPUTE_DEM = 'recompute-dem';

    private ?string $backupPath = null;

    /** @var array<int, array{id: int, action: string, geometry: string, properties: mixed}> */
    private array $backupEntries = [];

    protected $signature = 'osm2cai:fix-hiking-route-direction
                            {--dry-run : Elenca i percorsi senza scrivere nulla}
                            {--recompute-dem : Ricalcola dem_data dei sentieri a più parti incoerenti}
                            {--id=* : Limita il command a questi id}
                            {--limit= : Numero massimo di percorsi da modificare}
                            {--restore= : File di backup da cui ripristinare i valori precedenti}';

    protected $description = 'Flips hiking route geometries saved against OSM member order and optionally recomputes dem_data (oc:8931)';

    public function handle(): int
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

        $this->backupPath = $isDryRun ? null : storage_path('app/oc-8931/'.now()->format('Y-m-d_His').'.json');
        $this->backupEntries = [];

        $flipped = 0;
        $recomputed = 0;
        $synced = 0;
        $notRecomputed = [];
        $chainErrors = [];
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
            $isDryRun, $recomputeDem, $limit,
            &$flipped, &$recomputed, &$synced, &$notRecomputed, &$chainErrors, &$undecidable, &$rows
        ) {
            foreach ($routes as $route) {
                if ($limit !== null && $flipped + $recomputed >= $limit) {
                    return false;
                }

                $saved = json_decode($route->geometry_geojson, true) ?? [];
                $reference = $route->osmfeatures_data['geometry'] ?? null;
                $reversed = $this->isReversed($saved, $reference);

                if ($reversed === true) {
                    $rows[] = [$route->id, $route->osm2cai_status, 'geometria girata'];
                    if (! $isDryRun) {
                        [$fieldsSynced, $chainError] = $this->flip($route);
                        $fieldsSynced ? $synced++ : $notRecomputed[] = $route->id;
                        if ($chainError !== null) {
                            $chainErrors[] = "{$route->id}: {$chainError}";
                        }
                    }
                    $flipped++;

                    continue;
                }

                if ($reversed === null && count($saved['coordinates'] ?? []) === 1) {
                    $undecidable[] = $route->id;

                    continue;
                }

                if ($recomputeDem && $this->hasIncoherentParts($saved) && ! empty($route->properties['dem_data'])) {
                    $rows[] = [$route->id, $route->osm2cai_status, 'dem_data ricalcolato'];
                    if (! $isDryRun) {
                        $this->recordBackup($route, self::BACKUP_RECOMPUTE_DEM);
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

        if ($notRecomputed !== []) {
            $this->warn('dem_data non ricalcolato (id): '.implode(', ', $notRecomputed));
        }
        foreach ($chainErrors as $chainError) {
            $this->warn("Errore nella catena di wm-package, {$chainError}");
        }

        $this->info("Geometrie girate: {$flipped}");
        if (! $isDryRun) {
            $this->info("Campi DEM riallineati: {$synced}");
        }
        $this->info("dem_data ricalcolati: {$recomputed}");
        $this->info('Non decidibili: '.count($undecidable));
        if ($this->backupPath !== null && ($flipped + $recomputed) > 0) {
            $this->info('Backup dei valori precedenti: '.$this->backupPath);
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

        $restored = 0;
        foreach ($this->readBackup($path) as $entry) {
            if ($ids !== [] && ! in_array((int) $entry['id'], $ids, true)) {
                continue;
            }

            $route = HikingRoute::query()->find($entry['id']);
            if ($route === null) {
                continue;
            }

            // saveQuietly() per non riavviare la catena DEM sulla geometria vecchia; poi il WMFE.
            $route->geometry = DB::selectOne(
                'SELECT ST_GeomFromEWKT(?)::geography AS geometry',
                [$entry['geometry']]
            )->geometry;
            $route->properties = $entry['properties'];
            $route->saveQuietly();
            UpdateEcTrackAwsJob::dispatch($route);
            $restored++;
        }
        $this->info("Percorsi ripristinati: {$restored}");

        return self::SUCCESS;
    }

    /**
     * Gira la geometria e la salva normalmente, con la coda sincrona: la catena di wm-package
     * (DEM, manual_data, quote 3D, PBF, WMFE) finisce prima che il salvataggio ritorni. Poi
     * riscrive i campi DEM di primo livello dal nuovo dem_data.
     *
     * @return array{0: bool, 1: ?string} se i campi sono stati riscritti, e l'errore della catena
     */
    private function flip(HikingRoute $route): array
    {
        $this->recordBackup($route, self::BACKUP_FLIP);
        $oldDemData = $route->properties['dem_data'] ?? null;

        $reversed = DB::selectOne(
            'SELECT ST_Reverse(geometry::geometry)::geography AS geometry FROM hiking_routes WHERE id = ?',
            [$route->id]
        )->geometry;

        $model = $this->withoutHelperColumns($route);
        $model->geometry = $reversed;

        $chainError = null;
        $queue = config('queue.default');
        config(['queue.default' => 'sync']);
        try {
            $model->save();
        } catch (Throwable $e) {
            // Un job dopo il DEM (per esempio il grafico altimetrico) non deve fermare il command:
            // la geometria è già salvata e dem_data, se ricalcolato, si usa comunque.
            $chainError = strtok($e->getMessage(), "\n");
        } finally {
            config(['queue.default' => $queue]);
        }

        return [$this->syncTopLevelDemFields($route->id, $oldDemData), $chainError];
    }

    /**
     * Riscrive i campi DEM di primo livello dal nuovo dem_data e svuota manual_data, che la catena
     * ha riempito con i valori vecchi. Non fa nulla se dem_data è ancora quello di prima del giro.
     */
    private function syncTopLevelDemFields(int $id, ?array $oldDemData): bool
    {
        $route = HikingRoute::query()->findOrFail($id);
        $properties = $route->properties ?? [];
        $demData = $properties['dem_data'] ?? null;
        if (! is_array($demData) || $demData == $oldDemData) {
            return false;
        }

        foreach (app(EcTrackService::class)->getDemDataFields() as $field) {
            if (array_key_exists($field, $demData)) {
                $properties[$field] = $demData[$field];
            }
        }
        $properties['manual_data'] = null;
        $route->properties = $properties;
        $route->saveQuietly();
        UpdateEcTrackAwsJob::dispatch($route);

        return true;
    }

    /** Il modello senza la colonna di comodo geometry_geojson, che non esiste nella tabella. */
    private function withoutHelperColumns(HikingRoute $route): HikingRoute
    {
        return HikingRoute::query()->findOrFail($route->id);
    }

    /** Aggiunge il percorso al file di backup, riscritto a ogni voce perché resti valido se il command si interrompe. */
    private function recordBackup(HikingRoute $route, string $action): void
    {
        $row = DB::selectOne(
            'SELECT ST_AsEWKT(geometry) AS geometry, properties FROM hiking_routes WHERE id = ?',
            [$route->id]
        );

        $this->backupEntries[] = [
            'id' => $route->id,
            'action' => $action,
            'geometry' => $row->geometry,
            'properties' => json_decode($row->properties ?? 'null', true),
        ];

        $directory = dirname($this->backupPath);
        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        if (file_put_contents($this->backupPath, json_encode($this->backupEntries, JSON_PRETTY_PRINT)) === false) {
            throw new RuntimeException("Impossibile scrivere il backup in {$this->backupPath}");
        }
    }

    /** @return array<int, array{id: int, action?: string, geometry: string, properties: mixed}> */
    private function readBackup(string $path): array
    {
        $entries = json_decode((string) file_get_contents($path), true);
        if (! is_array($entries)) {
            throw new RuntimeException("File di backup non leggibile: {$path}");
        }

        return $entries;
    }

    /**
     * @return bool|null true se la geometria salvata (una parte sola) va dall'arrivo alla
     *                   partenza, false se va dalla partenza all'arrivo, null se non si può dire
     */
    private function isReversed(array $savedGeometry, ?array $osmfeaturesGeometry): ?bool
    {
        $saved = $this->parts($savedGeometry);
        if ($saved === null || count($saved) !== 1) {
            return null;
        }

        $ends = $this->referenceEnds($osmfeaturesGeometry);
        if ($ends === null) {
            return null;
        }

        [$start, $end] = $ends;
        $first = reset($saved[0]);
        $last = end($saved[0]);

        $reversedFits = $this->near($first, $end) && $this->near($last, $start);
        $straightFits = $this->near($first, $start) && $this->near($last, $end);
        if (! $reversedFits && ! $straightFits) {
            return null;
        }

        // Se i capi di riferimento sono vicini, una linea può stare nella tolleranza in entrambi i
        // versi: vince quello con i capi più vicini.
        if ($reversedFits && $straightFits) {
            $reversedGap = $this->distanceMeters($first, $end) + $this->distanceMeters($last, $start);
            $straightGap = $this->distanceMeters($first, $start) + $this->distanceMeters($last, $end);

            return $reversedGap < $straightGap;
        }

        return $reversedFits;
    }

    /**
     * Partenza e arrivo del percorso secondo l'ordine dei membri.
     *
     * @return array|null [startPoint, endPoint], oppure null se non si possono stabilire
     *                    (geometria assente o di una parte sola, capi ambigui, anello)
     */
    private function referenceEnds(?array $osmfeaturesGeometry): ?array
    {
        $parts = $this->parts($osmfeaturesGeometry);
        if ($parts === null || count($parts) < 2) {
            return null;
        }

        $start = $this->freeEnd($parts[0], $parts[1]);
        $end = $this->freeEnd($parts[count($parts) - 1], $parts[count($parts) - 2]);
        if ($start === null || $end === null || $this->distanceMeters($start, $end) < self::END_TOLERANCE_METERS) {
            return null;
        }

        return [$start, $end];
    }

    /** true se ci sono almeno due parti e una non comincia esattamente dove finisce la precedente. */
    private function hasIncoherentParts(array $savedGeometry): bool
    {
        $parts = $this->parts($savedGeometry);
        if ($parts === null || count($parts) < 2) {
            return false;
        }

        for ($i = 1, $n = count($parts); $i < $n; $i++) {
            if (! $this->samePoint(end($parts[$i - 1]), reset($parts[$i]))) {
                return true;
            }
        }

        return false;
    }

    /** Le parti di una LineString o MultiLineString; null se il tipo è diverso o ci sono parti vuote. */
    private function parts(?array $geometry): ?array
    {
        $coordinates = $geometry['coordinates'] ?? null;
        if (! is_array($coordinates)) {
            return null;
        }

        $parts = match ($geometry['type'] ?? null) {
            'LineString' => [$coordinates],
            'MultiLineString' => $coordinates,
            default => null,
        };
        if ($parts === null || $parts === []) {
            return null;
        }

        foreach ($parts as $part) {
            if (! is_array($part) || $part === [] || ! is_array(reset($part)) || ! is_array(end($part))) {
                return null;
            }
        }

        return array_values($parts);
    }

    /** Il capo di $part che non tocca $neighbour; null se lo toccano entrambi o nessuno. */
    private function freeEnd(array $part, array $neighbour): ?array
    {
        $first = reset($part);
        $last = end($part);
        $firstTouches = $this->touchesEnds($first, $neighbour);
        $lastTouches = $this->touchesEnds($last, $neighbour);

        if ($firstTouches === $lastTouches) {
            return null;
        }

        return $firstTouches ? $last : $first;
    }

    private function touchesEnds(array $point, array $part): bool
    {
        return $this->samePoint($point, reset($part)) || $this->samePoint($point, end($part));
    }

    private function samePoint(array $a, array $b): bool
    {
        return $a[0] == $b[0] && $a[1] == $b[1];
    }

    private function near(array $a, array $b): bool
    {
        return $this->distanceMeters($a, $b) <= self::END_TOLERANCE_METERS;
    }

    /** Distanza approssimata in metri (equirettangolare), sufficiente per confronti a 50 m. */
    private function distanceMeters(array $a, array $b): float
    {
        $dx = ($a[0] - $b[0]) * cos(deg2rad(($a[1] + $b[1]) / 2));
        $dy = $a[1] - $b[1];

        return sqrt($dx * $dx + $dy * $dy) * self::METERS_PER_DEGREE;
    }
}
