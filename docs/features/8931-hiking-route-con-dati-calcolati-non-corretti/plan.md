> Ticket: oc:8931
> Stato: seguito, con 3 divergenze annotate in notes.md · approvato il 2026-12-09

# Verso delle geometrie dei sentieri e ricalcolo DEM — piano

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** un command `osm2cai:fix-hiking-route-direction` che gira le geometrie dei sentieri salvate al contrario rispetto all'ordine dei membri, ricalcola su richiesta `dem_data` dei sentieri a più parti incoerenti, e salva i valori precedenti in un file da cui ripristinarli.

**Architecture:** la decisione sul verso è una classe di servizio pura (array GeoJSON in ingresso, nessuna query). Il command seleziona i sentieri, chiede al servizio, e scrive: il giro della geometria passa da un salvataggio normale del modello, così l'observer avvia la catena di wm-package (DEM, `manual_data`, quote 3D, PBF, WMFE) senza codice nuovo; il ricalcolo di [R7](overview.md#r7) accoda solo `UpdateEcTrackDemJob`.

**Tech Stack:** Laravel 11, PostGIS, PHPUnit con DB PostgreSQL reale e `DatabaseTransactions`.

**Spec:** [overview.md](overview.md)

## Global Constraints

- Solo sentieri: `app_id = HikingRoute::OSM2CAI_APP_ID` ([R1](overview.md#r1)). Mai le tappe SI.
- Il command non scrive mai `manual_data` ([R3](overview.md#r3)) né `osm2cai_status`, `validator_id`, `validation_date` ([R2](overview.md#r2)).
- La segnaletica (`properties.dem.points_order`, `properties.signage`) non si ricalcola né si elenca (overview, Out of scope).
- Iterazione con `chunkById()`, mai `chunk()` (CLAUDE.md, oc:7954).
- `-v` per l'output dettagliato, nessuna opzione `--verbose` custom (CLAUDE.md, oc:7954).
- Nessuna modifica a wm-package.
- Commit (solo come istruzione, li fa il dev): `fix(oc:8931): ...`.

## Review Focus

- Sentiero ad anello (capi di partenza e arrivo di osmfeatures a meno di 50 m): non girato, segnalato ([R5](overview.md#r5)) — test in Task 1.
- `osmfeatures_data` senza geometria, o con una parte sola: non girato, segnalato ([R5](overview.md#r5)) — test in Task 1 e Task 2.
- Geometria salvata a più parti: mai girata dal giro di [R1](overview.md#r1), al massimo candidata a [R7](overview.md#r7) — test in Task 2.
- Esecuzione ripetuta: la seconda non gira più nulla ([R4](overview.md#r4)) — test in Task 2.
- Ripristino di un solo percorso dal file: gli altri restano come sono ([R8](overview.md#r8)) — test in Task 3.

---

### Task 1: decisione sul verso

Realizza la regola di [R1](overview.md#r1) e i casi non decidibili di [R5](overview.md#r5).

**Files:**
- Create: `app/Services/HikingRouteDirectionService.php`
- Test: `tests/Unit/Services/HikingRouteDirectionServiceTest.php`

**Interfaces:**
- Produces:
  - `referenceEnds(?array $osmfeaturesGeometry): ?array` — `[startPoint, endPoint]` del percorso secondo l'ordine dei membri, `null` se non decidibile.
  - `isReversed(array $savedGeometry, ?array $osmfeaturesGeometry): ?bool` — `true` se la geometria salvata (una parte) va al contrario, `false` se va nel verso giusto, `null` se non si può stabilire.
  - `hasIncoherentParts(array $savedGeometry): bool` — `true` se la geometria salvata ha almeno due parti e almeno una non comincia esattamente dove finisce la precedente.
  - costante `END_TOLERANCE_METERS = 50`.

- [x] **Step 1: scrivere i test che falliscono**

Geometrie sintetiche in gradi (0.001° ≈ 111 m): A=[10,45], B=[10.001,45], C=[10.002,45].

```php
public function test_saved_line_running_from_last_to_first_member_is_reversed(): void
// osmfeatures [[A,B],[C,B]], salvata LineString/MultiLineString di una parte [C,B,A] → true

public function test_saved_line_running_from_first_to_last_member_is_not_reversed(): void
// stessa osmfeatures, salvata [A,B,C] → false

public function test_ends_within_tolerance_are_recognised(): void
// salvata [C+0.0002°, B, A] (≈ 15 m da C) → true

public function test_loop_is_not_decidable(): void
// osmfeatures [[A,B],[B,C],[C,A]] → isReversed null

public function test_missing_or_single_part_osmfeatures_geometry_is_not_decidable(): void
// null, [] e MultiLineString di una parte → null

public function test_saved_ends_far_from_reference_are_not_decidable(): void
// salvata che parte a 1 km da entrambi i capi → null

public function test_multi_part_saved_geometry_is_not_decidable(): void
// salvata di due parti → null (il giro di R1 riguarda solo le linee uniche)

public function test_incoherent_parts_are_detected(): void
// [[B,A],[B,C]] → true; [[A,B],[B,C]] → false; una parte → false
```

- [x] **Step 2: eseguire i test e verificare che falliscano**

Run: `docker exec php-osm2cai2 php artisan test --filter=HikingRouteDirectionServiceTest`
Expected: FAIL, classe non trovata.

- [x] **Step 3: implementare il servizio**

- Capi di riferimento: la partenza è il capo della prima parte che **non** coincide esattamente (X e Y) con un capo della seconda; l'arrivo è il capo dell'ultima parte che non coincide con un capo della penultima. Se per la prima o l'ultima parte coincidono entrambi i capi o nessuno, `null`.
- Anello: se partenza e arrivo distano meno di `END_TOLERANCE_METERS`, `null`.
- Distanze in metri con l'approssimazione equirettangolare (`dx · cos(lat) · 111 000`, `dy · 111 000`): bastano per un confronto a 50 m.
- `isReversed`: la geometria salvata deve avere una parte sola; `true` se il suo primo punto è vicino all'arrivo **e** l'ultimo alla partenza, `false` se il contrario, `null` altrimenti.

- [x] **Step 4: eseguire i test e verificare che passino**

Run: `docker exec php-osm2cai2 php artisan test --filter=HikingRouteDirectionServiceTest`
Expected: PASS, 8 test.

- [ ] **Step 5: commit (istruzione per il dev)**

```bash
git add app/Services/HikingRouteDirectionService.php tests/Unit/Services/HikingRouteDirectionServiceTest.php
git commit -m "fix(oc:8931): detect hiking route geometries saved against member order"
```

### Task 2: il command — giro delle geometrie e ricalcolo DEM

Realizza [R1](overview.md#r1), [R2](overview.md#r2), [R3](overview.md#r3), [R4](overview.md#r4), [R5](overview.md#r5) e [R7](overview.md#r7).

**Files:**
- Create: `app/Console/Commands/FixHikingRouteDirectionCommand.php`
- Test: `tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php`

**Interfaces:**
- Consumes: `HikingRouteDirectionService::isReversed()`, `::hasIncoherentParts()` (Task 1); `HikingRouteDirectionBackup::record()` (Task 3; in questo task un metodo vuoto con la stessa firma, completato nel Task 3).
- Produces: firma
  ```
  osm2cai:fix-hiking-route-direction
      {--dry-run : Elenca senza scrivere}
      {--recompute-dem : Ricalcola dem_data dei sentieri a più parti incoerenti (R7)}
      {--id=* : Limita a questi id}
      {--limit= : Numero massimo di percorsi da modificare}
      {--restore= : Percorso del file di backup da ripristinare (Task 3)}
  ```

- [x] **Step 1: scrivere i test che falliscono**

Con `DatabaseTransactions`, `Bus::fake()` e `Queue::fake()` (nessuna chiamata al DEM). Sentieri creati con `HikingRoute::factory()->createQuietly([...])`, `osmfeatures_data.geometry` = MultiLineString di riferimento come nel Task 1.

```php
public function test_reversed_geometry_is_flipped_and_data_chain_is_started(): void
// salvata [C,B,A], SDA 4 → dopo il command la geometria va da A a C;
// osm2cai_status, validator_id, validation_date e properties.manual_data identici a prima;
// Bus::assertChained / assertDispatched contiene UpdateEcTrackDemJob

public function test_dry_run_writes_nothing_and_lists_the_route(): void
// output contiene id e SDA; geometria invariata; nessun job

public function test_second_run_finds_nothing_to_do(): void

public function test_si_stages_are_never_touched(): void
// stesso caso ma app_id = 2 → invariata

public function test_undecidable_route_is_reported_and_not_modified(): void
// anello → output «non decidibile», geometria invariata

public function test_recompute_dem_queues_dem_job_only_for_incoherent_routes_with_dem_data(): void
// tre sentieri: multi incoerente con dem_data (→ UpdateEcTrackDemJob sulla coda dem),
// multi incoerente senza dem_data (→ niente), multi coerente con dem_data (→ niente);
// la geometria di nessuno cambia

public function test_limit_and_id_restrict_the_routes(): void
```

- [x] **Step 2: eseguire i test e verificare che falliscano**

Run: `docker exec php-osm2cai2 php artisan test --filter=FixHikingRouteDirectionCommandTest`
Expected: FAIL, command non registrato.

- [x] **Step 3: implementare il command**

- Selezione: `HikingRoute::where('app_id', HikingRoute::OSM2CAI_APP_ID)`, filtrata da `--id`, letta con `chunkById(100)`; la geometria salvata si legge come GeoJSON (`ST_AsGeoJSON(geometry)`).
- Giro ([R1](overview.md#r1)): per i sentieri con `isReversed() === true`, prima `record()` del backup, poi `geometry = ST_Reverse(geometry)` e `save()` normale. È il salvataggio normale che fa partire `updateDataChain` (geometria cambiata) e `UpdateEcTrackAwsJob`: nessun job da accodare a mano.
- Non decidibili ([R5](overview.md#r5)): `isReversed() === null` con geometria salvata di una parte → contati e, con `-v`, elencati.
- Ricalcolo ([R7](overview.md#r7)), solo con `--recompute-dem`: sentieri con `hasIncoherentParts() === true` e `properties.dem_data` non vuoto → `record()`, poi `UpdateEcTrackDemJob::dispatch($route)`. Coda `dem` già impostata dal job. Nessun salvataggio del modello.
- `--limit`: si ferma dopo N percorsi modificati (giri più ricalcoli).
- `--dry-run` ([R4](overview.md#r4)): nessun `record()`, nessun salvataggio, nessun job; tabella con id, SDA e azione («geometria girata» / «dem_data ricalcolato»).
- Riepilogo finale: girati, ricalcolati, non decidibili.
- Idempotenza ([R4](overview.md#r4)): vale per il giro (una geometria girata non risulta più al contrario). `--recompute-dem` rieseguito riaccoda i ricalcoli: il risultato è lo stesso, e il dry-run lo mostra prima.

- [x] **Step 4: eseguire i test e verificare che passino**

Run: `docker exec php-osm2cai2 php artisan test --filter='FixHikingRouteDirectionCommandTest|HikingRouteDirectionServiceTest'`
Expected: PASS.

- [ ] **Step 5: commit (istruzione per il dev)**

```bash
git add app/Console/Commands/FixHikingRouteDirectionCommand.php tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php
git commit -m "fix(oc:8931): add command to flip reversed hiking route geometries"
```

### Task 3: backup e ripristino

Realizza [R8](overview.md#r8).

**Files:**
- Create: `app/Services/HikingRouteDirectionBackup.php`
- Modify: `app/Console/Commands/FixHikingRouteDirectionCommand.php` (opzione `--restore`)
- Test: `tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php` (test aggiunti)

**Interfaces:**
- Produces:
  - `HikingRouteDirectionBackup::__construct(string $path)` — un file per esecuzione, `storage/app/oc-8931/<Y-m-d_His>.json`.
  - `record(HikingRoute $route): void` — aggiunge `{id, geometry (ST_AsEWKT), properties}` e scrive subito il file (sopravvive a un'interruzione).
  - `restore(?array $ids = null): int` — rimette geometria e `properties` dei percorsi del file (o solo di `$ids`) con `saveQuietly()`, poi `UpdateEcTrackAwsJob::dispatch()`; restituisce quanti ne ha ripristinati.

- [x] **Step 1: scrivere i test che falliscono**

```php
public function test_backup_file_contains_previous_geometry_and_properties(): void
// dopo un giro, il file elencato nell'output contiene id, EWKT originale e properties originali

public function test_restore_puts_back_previous_values(): void
// giro, poi --restore=<file> → geometria e properties uguali a prima del giro

public function test_restore_with_id_touches_only_that_route(): void
// due sentieri girati, --restore=<file> --id=<uno> → solo quello torna com'era

public function test_dry_run_creates_no_backup_file(): void
```

- [x] **Step 2: eseguire i test e verificare che falliscano**

Run: `docker exec php-osm2cai2 php artisan test --filter=FixHikingRouteDirectionCommandTest`
Expected: FAIL sui quattro test nuovi.

- [x] **Step 3: implementare `HikingRouteDirectionBackup` e `--restore`**

Con `--restore` il command non seleziona né modifica altro: ripristina e termina. Il ripristino usa `saveQuietly()` per non riavviare la catena DEM sulla geometria vecchia, e `UpdateEcTrackAwsJob` per riallineare il WMFE (stesso schema di oc:8197).

- [x] **Step 4: eseguire tutti i test del ticket**

Run: `docker exec php-osm2cai2 php artisan test --filter='FixHikingRouteDirectionCommandTest|HikingRouteDirectionServiceTest'`
Expected: PASS.

- [x] **Step 5: verifica manuale in locale**

Su un DB locale aggiornato: `php artisan osm2cai:fix-hiking-route-direction --dry-run --id=6023` → il 6023 elencato come «geometria girata», SDA 4. L'esito va in `notes.md`.

- [ ] **Step 6: commit (istruzione per il dev)**

```bash
git add app/Services/HikingRouteDirectionBackup.php app/Console/Commands/FixHikingRouteDirectionCommand.php tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php
git commit -m "fix(oc:8931): back up and restore values changed by the direction fix"
```

## Esecuzione in produzione (dopo il merge, non parte del codice)

1. Backup del DB: `php artisan wm:backup-run --only-db`.
2. Deploy del DEM corretto.
3. In osmfeatures: `php artisan osmfeatures:dem-enrichment HikingRoute`, poi il sync in osm2cai.
4. `php artisan osm2cai:fix-hiking-route-direction --dry-run`, controllo dell'elenco.
5. Prova su un id (`--id=6023`), poi l'esecuzione completa; `--recompute-dem` con `--limit` per una prima prova.
   ⚠️ Dal 2026-12-10 il giro riscrive anche i campi DEM di primo livello e svuota `manual_data`
   nello stesso lancio (vedi `notes.md`); controllare nell'output «Campi DEM riallineati» e le
   eventuali righe «dem_data non ricalcolato».
6. Verifica di [R6](overview.md#r6), a job finiti: l'API v2 e il GeoJSON WMFE del 6023 danno salita ≈ 458,
   discesa ≈ 1271, `ele_from` ≈ 2192, `ele_to` ≈ 1379. L'esito va in `notes.md`.
