<?php

namespace App\Observers;

use App\Jobs\ComputeTdhJob;
use App\Jobs\SyncClubHikingRouteRelationJob;
use App\Models\HikingRoute;
use App\Models\Layer;
use Illuminate\Support\Facades\Log;
use Wm\WmPackage\Jobs\Pbf\GenerateLayerPBFJob;
use Wm\WmPackage\Jobs\Pbf\GeneratePBFJob;
use Wm\WmPackage\Jobs\Track\UpdateEcTrackAwsJob;
use Wm\WmPackage\Observers\EcTrackObserver;
use Wm\WmPackage\Services\GeometryComputationService;
use Wm\WmPackage\Services\PBFGeneratorService;

class HikingRouteObserver extends EcTrackObserver
{
    /**
     * Handle events after all transactions are committed.
     *
     * Impostato a false per permettere a Scout di indicizzare correttamente
     *
     * @var bool
     */
    public $afterCommit = false;

    /**
     * Handle the HikingRoute "created" event.
     */
    public function created($hikingRoute): void
    {
        parent::created($hikingRoute);
        SyncClubHikingRouteRelationJob::dispatch('HikingRoute', $hikingRoute->id);
    }

    public function updatePbfsForHikingRoute($hikingRoute): void
    {
        $pbfService = app(PBFGeneratorService::class);
        $geometryService = app(GeometryComputationService::class);

        // Genera i tile impattati dalla modifica della traccia
        $impactedTiles = $geometryService->generateImpactedTilesForTrack(
            $hikingRoute,
            13, // startZoom
            5   // minZoom
        );

        if (! empty($impactedTiles)) {
            // Crea i job per ogni tile impattato
            $jobs = [];
            foreach ($impactedTiles as $tile) {
                [$x, $y, $zoom] = $tile;

                // Scegli il tipo di job in base al livello di zoom
                if ($zoom <= $pbfService->getZoomTreshold()) {
                    $jobs[] = new GenerateLayerPBFJob($zoom, $x, $y, $hikingRoute->app_id);
                } else {
                    $jobs[] = new GeneratePBFJob($zoom, $x, $y, $hikingRoute->app_id);
                }
            }

            // Dispatch del batch se ci sono job da eseguire
            if (! empty($jobs)) {
                $batch = \Illuminate\Support\Facades\Bus::batch($jobs)
                    ->name("PBF Regeneration for Track {$hikingRoute->id}: {$hikingRoute->app_id}")
                    ->onConnection('redis')
                    ->onQueue('pbf')
                    ->dispatch();

                Log::info("Batch di rigenerazione PBF avviato per traccia {$hikingRoute->id}: " . count($jobs) . ' job');
            }
        }
    }

    /**
     * Handle the HikingRoute "updated" event.
     */
    public function updated($hikingRoute): void
    {
        parent::updated($hikingRoute);
        Log::info('HikingRouteObserver updated event');
    }

    /**
     * Handle the HikingRoute "saving" event.
     */
    public function saving($hikingRoute)
    {
        Log::info('HikingRouteObserver saving event');
        parent::saving($hikingRoute);
        if ($hikingRoute->isDirty('osmfeatures_data.properties.ref') && $hikingRoute->isDirty('osmfeatures_data.properties.from') && $hikingRoute->isDirty('osmfeatures_data.properties.to')) {
            $hikingRoute->name = $hikingRoute->osmfeatures_data['properties']['ref'] . ' - ' . $hikingRoute->osmfeatures_data['properties']['from'] . ' - ' . $hikingRoute->osmfeatures_data['properties']['to'];
            // Non usare saveQuietly() qui per evitare il loop di eventi
        }

        // todo: insert all properties
        if ($hikingRoute->isDirty('geometry')) {
            // Only process geometry changes if not validated (osm2cai_status != 4)
            if ($hikingRoute->osm2cai_status <= 3) {
                // This logic was previously in the 'saved' event.
                // Moved to 'saving' to ensure it runs before the 'updated' event logic.
                if ($hikingRoute->exists) { // To mimic 'updated' event behavior
                    if (app()->environment('production')) {
                        ComputeTdhJob::dispatch($hikingRoute->id);
                    }
                }
            } else {
                Log::info('HikingRoute ' . $hikingRoute->id . ' is validated (status 4), skipping geometric computations');
            }
        }
    }

    public function saved($hikingRoute): void
    {
        cache()->forget("hiking_route_geometry_sync_{$hikingRoute->id}");

        UpdateEcTrackAwsJob::dispatch($hikingRoute);

        if ($hikingRoute->wasChanged('osm2cai_status')) {
            $this->updateLayerAssociations($hikingRoute);
            $this->updatePbfsForHikingRoute($hikingRoute);
        }
        if ($hikingRoute->wasChanged('osm2cai_status') || $hikingRoute->wasChanged('validator_id') || $hikingRoute->wasChanged('validation_date')) {
            $this->syncOsm2caiStatusToChildSiHikingRoutes($hikingRoute);
        }
    }

    /**
     * Quando un HikingRoute parent cambia osm2cai_status (e/o validatore/data validazione),
     * propaga i valori a tutte le SiHikingRoute (route figlie) che lo hanno come parent.
     */
    public function syncOsm2caiStatusToChildSiHikingRoutes(HikingRoute $hikingRoute): void
    {
        $newStatus = $hikingRoute->osm2cai_status;
        $newValidatorId = $hikingRoute->validator_id;
        $newValidationDate = $hikingRoute->validation_date;
        $children = $hikingRoute->childHikingRoutes()->get();

        foreach ($children as $child) {
            $changed = $child->osm2cai_status !== $newStatus
                || $child->validator_id !== $newValidatorId
                || $child->validation_date?->format('Y-m-d') !== $newValidationDate?->format('Y-m-d');
            if (! $changed) {
                continue;
            }
            $child->osm2cai_status = $newStatus;
            $child->validator_id = $newValidatorId;
            $child->validation_date = $newValidationDate;

            $child->saveQuietly();

            // saveQuietly() bypassa gli Observer: la sync verso WMFE (e, se serve, PBF)
            // deve essere dispatchata esplicitamente qui. Vedi oc:8197.
            UpdateEcTrackAwsJob::dispatch($child);

            if ($child->wasChanged('geometry')) {
                $this->updatePbfsForHikingRoute($child);
            }
        }
    }

    /**
     * Aggiorna le associazioni della hiking route ai layer in base al cambio di osm2cai_status
     */
    private function updateLayerAssociations($hikingRoute): void
    {
        // Trova il layer corrispondente al nuovo stato
        $osm2caiStatusLayer = Layer::where('app_id', $hikingRoute->app_id)
            ->where('properties->osm2cai_status', $hikingRoute->osm2cai_status)
            ->first();

        // Ottieni il valore precedente dello stato per trovare il layer precedente
        $oldStatus = $hikingRoute->getOriginal('osm2cai_status');
        $previousStatusLayer = null;

        if ($oldStatus !== null) {
            $previousStatusLayer = Layer::where('app_id', $hikingRoute->app_id)
                ->where('properties->osm2cai_status', $oldStatus)
                ->first();
        }

        // Sincronizza le relazioni con i layer usando sync()
        $layerIds = $hikingRoute->layers()->pluck('layers.id')->toArray();

        // Rimuovi il layer del vecchio status se esiste
        if ($previousStatusLayer) {
            $layerIds = array_diff($layerIds, [$previousStatusLayer->id]);
        }

        // Aggiungi il layer del nuovo status se esiste
        if ($osm2caiStatusLayer) {
            $layerIds[] = $osm2caiStatusLayer->id;
        }
        Log::info('layerIds', $layerIds);
        $hikingRoute->layers()->sync($layerIds);
    }

    /**
     * Handle the HikingRoute "deleting" event.
     */
    public function deleting($hikingRoute): void
    {
        $hikingRoute->cleanRelations();
        $hikingRoute->clearMediaCollection('feature_image');
    }
}
