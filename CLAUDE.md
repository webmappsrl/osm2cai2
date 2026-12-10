# CLAUDE.md

Questo file fornisce istruzioni a Claude Code (claude.ai/code) quando lavora con il codice in questo repository.

## Lingua

Rispondi sempre in italiano, indipendentemente dalla lingua usata dall'utente.

## Panoramica del Progetto

Osm2cai2 è un'applicazione Laravel 11 / PHP 8.4 per la gestione dei sentieri CAI italiani con dati geospaziali. Utilizza:
- **Laravel Nova 5** come UI di amministrazione principale
- **PostGIS** per i dati spaziali (geometrie memorizzate come 3DZ)
- **Laravel Horizon** per la gestione delle code
- **OSMFeatures** per la sincronizzazione dei dati OpenStreetMap
- **Docker + Geobox** per lo sviluppo locale

## Comandi

### Esecuzione dei Test
```bash
# Tutti i test (dentro il container Docker)
php artisan test

# Suite specifica
php artisan test --testsuite=Feature
php artisan test --testsuite=Api
php artisan test --testsuite=Unit

# Singola classe o metodo di test
php artisan test --filter=HikingRouteControllerV2Test
php artisan test tests/Feature/HikingRouteControllerV2Test.php

# Test E2E
npm run test:e2e
npm run cypress:open
```

### Linting / Formattazione
```bash
# Formatta il codice PHP con Pint
composer format
# oppure
./vendor/bin/pint --ansi
```

### Asset Frontend
```bash
npm run dev    # watch in sviluppo
npm run build  # build di produzione
```

### Docker / Ambiente di Sviluppo
```bash
# Avvia l'ambiente locale (da fuori Docker)
geobox_serve osm2cai2

# Esegui artisan dentro il container
docker exec -it php81-osm2cai2 php artisan <comando>

# Accedi alla shell del container
docker exec -it php81-osm2cai2 bash

# Avvia i servizi di sviluppo (MinIO, MailPit)
docker-compose -f develop.compose.yml up -d
```

### Comandi Artisan Utili
```bash
php artisan horizon          # Avvia il queue worker
php artisan horizon:terminate  # Riavvia Horizon
php artisan config:clear && php artisan config:cache
```

## Architettura

### Dipendenze Locali (Path)
Il progetto si basa su tre pacchetti locali (path repositories in `composer.json`):
- **`wm-package/`** (`wm/wm-package`) — modelli base (`EcTrack`, `UgcPoi`, `UgcTrack`, `User`), controller base e trait condivisi. I modelli dell'app estendono questi.
- **`wm-osmfeatures/`** (`webmapp/wm-osmfeatures`) — trait di sync OSM `OsmfeaturesSyncableTrait` usato per recuperare geometria e tag da osmfeatures.webmapp.it
- **`wm-internal/`** (`wm/wm-internal`) — strumenti interni e campi Nova

### Componenti Nova (custom)
Situati in `nova-components/`:
- `osm2cai-map-multi-linestring` — campo mappa per percorsi linestring
- `SignageMap` — campo mappa per progetti di segnaletica
- `SignageArrows` — visualizzazione frecce per la segnaletica

### Modelli Principali ed Ereditarietà
I modelli dell'app spesso estendono i modelli base di WmPackage:
- `HikingRoute` estende `Wm\WmPackage\Models\EcTrack`
- `User` estende `Wm\WmPackage\Models\User`

Il modello `HikingRoute` usa `OsmfeaturesSyncableTrait` + un `OsmfeaturesGeometryUpdateTrait` locale che blocca gli aggiornamenti geometrici per i percorsi con `osm2cai_status > 3`.

### Sistema di Stato OSM2CAI
`HikingRoute.osm2cai_status` va da 0 a 4 (SDA — Stato di Accatastamento):
- 0: non rilevato
- 1–3: livelli di validazione parziale
- 4: completamente validato — gli aggiornamenti geometrici da OSM sono bloccati

### Controllo Accessi Basato sui Ruoli
Definito in `App\Enums\UserRole`. Ruoli principali:
- `Administrator`, `NationalReferent`, `RegionalReferent`, `LocalReferent`
- `ClubManager`, `ItineraryManager`, `SicaiManager`
- `Contributor`, `Editor`, `Author`, `Validator`, `Guest`

Lo scope geografico dell'utente è gestito tramite tabelle pivot: `sector_user`, `area_user`, `province_user`.

### Pannello Admin Nova
- Le risorse in `app/Nova/` rispecchiano `app/Models/`
- `App\Nova\Resource` è la base (estende `Laravel\Nova\Resource`)
- `AbstractValidationResource` estende `UgcPoi` per risorse di validazione specifiche per form (filtrate per `form_id`)
- Dashboard: `Main`, `ItalyDashboard`, `SectorsDashboard`, `AcquaSorgente`, `Percorribilità`, `SALMiturAbruzzo`, ecc.
- Le risorse Nova sono registrate in `App\Providers\NovaServiceProvider`

### Struttura API
Route REST in `routes/api.php`:
- `/api/v1/hiking-routes/...` — endpoint legacy v1
- `/api/v2/hiking-routes/...` — endpoint correnti v2
- `/api/geojson/{modelType}/{id}` — download GeoJSON generico
- `/api/csv/{modelType}/{id}`, `/api/kml/...`, `/api/shapefile/...` — export in vari formati
- `/api/v2/mitur-abruzzo/...` — integrazione Mitur Abruzzo

### Job in Coda
I job in `app/Jobs/` gestiscono operazioni asincrone:
- `CalculateIntersectionsJob` — intersezioni spaziali tra percorsi e unità amministrative
- `CheckNearby*Job` — controlli di prossimità (rifugi, sorgenti, sentieri, EC pois)
- `GeneratePdfJob` — generazione PDF del rilevamento sentiero
- `SyncClubHikingRouteRelationJob` — sincronizzazione club-percorso

### Observer
- `HikingRouteObserver` — attiva i controlli di intersezione/prossimità al salvataggio
- `EcPoiObserver`, `TrailSurveyObserver`

### Note Geospaziali
- Le geometrie sono memorizzate come PostGIS 3DZ (dimensione Z impostata a 0 per dati 2D)
- `SpatialDataTrait` fornisce helper condivisi per query spaziali
- `GeoBufferTrait` per operazioni di buffer di prossimità
- Utilità di conversione geometria in `app/Services/GeometryService.php`

## Decisioni architetturali

### Fix sync WMFE/PBF per figli SiHikingRoute aggiornati via saveQuietly (oc:8197)
- `HikingRouteObserver::syncOsm2caiStatusToChildSiHikingRoutes()` propaga `osm2cai_status`/`validator_id`/`validation_date` ai figli con `saveQuietly()`, che bypassa gli Observer e salta il dispatch di `UpdateEcTrackAwsJob` (WMFE) e la rigenerazione PBF — causa di desincronizzazione DB↔WMFE↔PBF su SiHikingRoute figlie.
- Fix: dispatch esplicito di `UpdateEcTrackAwsJob` dopo ogni `saveQuietly()` di un figlio effettivamente cambiato, e rigenerazione PBF solo se il figlio ha anche `wasChanged('geometry')` (oggi sempre `false` in questo metodo, guardia per estensibilità futura).
- Non risolti in questo ciclo (deliberatamente fuori scope): altri path `saveQuietly()`/`updateQuietly()` esistenti (sync osmfeatures bulk, `ForceUpdateOsmFeaturesFromTo`, SignageMap, cleanup SI) possono generare lo stesso sintomo; il servizio centralizzato `EcTrackSyncService` proposto come soluzione a medio termine; i dati storici già desincronizzati (tracciati in oc:8200).
- Verificato: `UpdateEcTrackAwsJob` ricarica sempre il modello come `config('wm-package.ec_track_model')` (= `HikingRoute`), mai come `SiHikingRoute` — ma non impatta il JSON reale su WMFE perché `EcTrackResource` usa `getGeojson()`/relazione `ecPois` diretta, non `getFeatureCollectionMap()` (l'override specifico di `SiHikingRoute`).
- Duplicazione nota (non risolta): la logica di dispatch WMFE/PBF è ripetuta manualmente sia in `saved()` (per il parent) sia in `syncOsm2caiStatusToChildSiHikingRoutes()` (per i figli) — refactor futuro possibile: estrarre in un metodo condiviso.

### Fix valori campi DEM export Excel (oc:7982)
- `EcTrackExcelExporter` legge i valori top-level (`properties.ascent` ecc.) non le sub-sorgenti (`dem_data`, `osm_data`). Nova invece usa `classifyField` (trait `HasDemClassification`). I due sistemi divergono se i valori top-level non sono aggiornati — il command `osm2cai:cleanup-si-hiking-routes-manual-data` li allinea.
- La condizione `osmid !== null` va verificata prima di leggere `osm_data` per replicare esattamente `classifyField` — senza questo check i record senza osmid userebbero erroneamente i valori OSM.
- `safeArray()` duplicato nel command per evitare dipendenze dal trait Nova (`HasDemClassification`) in un Artisan command.
- Root cause strutturale (exporter che legge top-level invece di `classifyField`) tracciata in oc:7984.

### Cleanup manual_data SiHikingRoute (oc:7954)
- Nei command che modificano record durante l'iterazione usare sempre `chunkById()` invece di `chunk()`: `chunk()` usa LIMIT/OFFSET e salta record quando la result set cambia sotto di lui.
- L'operatore `?` di PostgreSQL (esistenza chiave JSONB) va scritto `??` dentro `whereRaw()` per evitare che PDO lo interpreti come placeholder di bind.
- `--verbose` è riservato da Symfony Console: usare `$this->output->isVerbose()` attivato dal flag nativo `-v` invece di dichiarare un'opzione custom.

## Feature disponibili

| Feature | Ticket | Moduli toccati | Note |
|---|---|---|---|
| Verso dei sentieri e dati DEM | oc:8931 | `app/Console/Commands/FixHikingRouteDirectionCommand.php` | Il DEM (repo `dem`) orienta le parti secondo l'ordine dei membri OSM prima di `ST_LineMerge`; il command una tantum `osm2cai:fix-hiking-route-direction` gira le geometrie salvate al contrario e, sui percorsi girati, riscrive i campi DEM di primo livello e svuota `manual_data` (sugli SDA 4 la sync non li aggiorna). Vedi [docs/knowledge/8931-hiking-route-con-dati-calcolati-non-corretti.md](docs/knowledge/8931-hiking-route-con-dati-calcolati-non-corretti.md). |
| Sync osmfeatures su route e non su tappe SI | oc:8929 | `app/Models/Builders/HikingRouteBuilder.php`, `app/Models/HikingRoute.php`, `app/Observers/HikingRouteObserver.php`, `app/Console/Commands/UpdateHikingRoutesCommand.php` | `first()` di `HikingRoute` per uguaglianza su `osmfeatures_id` (anche nel package `wm-osmfeatures` e in `updateOrCreate`) restituisce la route senza padre, non la tappa SI con lo stesso id; lo status scritto dalla sync arriva alle tappe figlie. Vedi [docs/knowledge/8929-osm2cai-sincronizzazione-non-effettuata.md](docs/knowledge/8929-osm2cai-sincronizzazione-non-effettuata.md). |
| Filtro tappe SI nelle API v2 | oc:8894 | `app/Http/Controllers/{HikingRouteController,EcPoiController,ExportController}.php`, `app/Models/HikingRoute.php` | Le API v2 restituiscono solo i sentieri (`app_id = HikingRoute::OSM2CAI_APP_ID`): ricerca per osm_id, POI per osm_id, collection per bbox ed elenco dell'export non restituiscono più le tappe Sentiero Italia con lo stesso osm_id. v1 e gruppi montuosi Mitur Abruzzo invariati. Vedi [docs/knowledge/8894-tappe-sicai-duplicate-due-osm2cai-id-per-lo-stesso-osm-id.md](docs/knowledge/8894-tappe-sicai-duplicate-due-osm2cai-id-per-lo-stesso-osm-id.md). |
| Dati personali SICAI nelle API pubbliche | oc:8893 | `app/Models/HikingRoute.php`, `app/Http/Controllers/HikingRouteController.php`, `app/Http/Resources/ExportResource.php` | Le API dei percorsi e il GeoJSON WMFE non pubblicano più nome ed email dei referenti del blocco `properties.sicai`. Ogni nuovo canale pubblico che espone `properties` di un percorso deve passare da `HikingRoute::getPublicProperties()`. Canali ancora esposti in [docs/knowledge/dati-personali-sicai-nelle-api-pubbliche.md](docs/knowledge/dati-personali-sicai-nelle-api-pubbliche.md). |
| Duplicazioni rilevamenti UGC | oc:8867 | `app/Http/Controllers/Api/Ugc*Controller.php`, `app/Services/Ugc*Service.php`, `app/Console/Commands/{FixDuplicatedUgc,RecoverPreviousDuplicateFix,BackfillUgcMediaHash}Command.php` | Lo store UGC non duplica più i reinvii dell'app (uuid letto dai dati validati; bind dei controller in `AppServiceProvider`). `osm2cai:fix-duplicated-ugc` unisce i duplicati per uuid (dry-run di default, `--execute` per applicare, `--by-timestamp` per quelli senza uuid); `osm2cai:recover-previous-duplicate-fix` sana la vecchia bonifica e elimina l'utente di servizio 7736; `osm2cai:backfill-ugc-media-hash` popola gli sha256 dei soli media dei rilevamenti duplicati (gli unici confrontati: evita di leggere 24 GB di fotografie). **In produzione il 28/10/2026** (esiti in notes.md): 823 UgcPoi e 74 UgcTrack in eccesso rimossi, 592 fotografie doppione cancellate, 25 minuti di fermo. Ordine vincolante: backup del DB (`php artisan wm:backup-run --only-db`, lo schedulato delle 20:00), backfill, recover, fix (la sanatoria va prima della bonifica, che si ferma con errore finché esistono righe con `properties->duplicated`; `--by-timestamp` solo dopo). Codice dello strato 1 da cancellare all'aggiornamento di `wm-package`: vedi [docs/knowledge/custom-in-attesa-dell-aggiornamento-di-wm-package.md](docs/knowledge/custom-in-attesa-dell-aggiornamento-di-wm-package.md); esiti del collaudo in [docs/features/8867-acquasorgente-duplicazioni-rilevamenti/notes.md](docs/features/8867-acquasorgente-duplicazioni-rilevamenti/notes.md). |
| Messa in sicurezza PHP2Shell | oc:8840 | `docker/configs/phpfpm/`, `compose.yml`, `config/filesystems.php` | Pin `php:8.4.27-fpm`, pool FPM 32M/128M + `upload_progress` off, heap ES default 2g, fallback disco `wmdumps`. Vedi [docs/knowledge/messa-in-sicurezza-php2shell-shard-osm2cai2.md](docs/knowledge/messa-in-sicurezza-php2shell-shard-osm2cai2.md); procedura server in [docs/howto/aggiornare-immagini-php-sui-server.md](docs/howto/aggiornare-immagini-php-sui-server.md). |
| Identità polimorfica delle tracce | oc:8620 | `app/Models/HikingRoute.php` | `getMorphClass()` fissa `App\Models\HikingRoute` per tutta la gerarchia: senza, le sottoclassi SI leggono relazioni vuote e la traccia sparisce dal layer su Elasticsearch. Vedi [docs/knowledge/identita-polimorfica-delle-tracce.md](docs/knowledge/identita-polimorfica-delle-tracce.md). |
| Fix sync WMFE/PBF per figli SiHikingRoute | oc:8197 | `app/Observers/HikingRouteObserver.php` | Dispatch esplicito di `UpdateEcTrackAwsJob`/PBF dopo `saveQuietly()` sui figli, per evitare desincronizzazione DB↔WMFE↔PBF. Vedi anche oc:8200 (rigenerazione forzata dati storici). |
| Fix valori campi DEM export Excel | oc:7982 | `app/Console/Commands/CleanupSiHikingRoutesManualDataCommand.php` | Estende il command a tutti i record app_id=2: rimuove `manual_data` se presente e ripristina i valori top-level DEM con priorità OSM→DEM→null. Idempotente. |
| Cleanup manual_data SiHikingRoute | oc:7954 | `app/Console/Commands/CleanupSiHikingRoutesManualDataCommand.php` | Rimuove `properties->manual_data` dalle SiHikingRoute (app_id=2, layer_id=6) per ripristinare DEM come current value. Idempotente, supporta `--dry-run` e `-v`. |

### Configurazione dei Test
I test usano un DB PostgreSQL/PostGIS reale (non SQLite in-memory). La connessione DB in `phpunit.xml` è lasciata non commentata per PostGIS.
Suite di test: `Unit`, `Api`, `Feature` (sotto `tests/`).
