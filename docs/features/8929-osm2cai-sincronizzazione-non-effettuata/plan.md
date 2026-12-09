> Ticket: oc:8929
> Stato: seguito, con 1 divergenza annotata in notes.md

# Sync osmfeatures sulla route e non sulla tappa SI — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** fare in modo che ogni ricerca di una sola `HikingRoute` per `osmfeatures_id` restituisca la route senza padre, e che lo status scritto dalla sync arrivi anche alle tappe SI figlie.

**Architecture:** `HikingRoute` riceve un Eloquent Builder proprio, che ridefinisce soltanto `first()`. Quando la query contiene un'uguaglianza su `osmfeatures_id` e il chiamante non ha scelto un ordinamento, aggiunge «prima le righe senza `parent_hiking_route_id`, poi per `id`». Così si correggono anche il job e `updateOrCreate` del package, che non può essere modificato. La propagazione dello status alle tappe, oggi privata in `HikingRouteObserver`, diventa pubblica e viene chiamata dai due percorsi della sync che scrivono lo status con `updateQuietly`.

**Tech Stack:** Laravel 12 (`laravel/framework` v12.57.0 in `composer.lock`), PHP 8.4, PostgreSQL/PostGIS, PHPUnit.

**Spec:** [overview.md](overview.md)

## Global Constraints

- Nessun file sotto `wm-osmfeatures/` viene modificato ([R4](overview.md#r4)).
- Il Builder sta in `app/Models/Builders/`, non direttamente in `app/Models/`, e il suo file non nomina mai `OsmfeaturesSyncableTrait`. Il comando `wm-osmfeatures:sync` cerca quella stringa nei file di primo livello di `app/Models/` per decidere quali modelli sincronizzare.
- Test: `use DatabaseTransactions;`, `config(['scout.driver' => null])`, `Bus::fake()` e `Queue::fake()` in `setUp()`, come in `tests/Unit/Commands/UpdateHikingRoutesCommandTest.php`. Nessuna chiamata HTTP reale: `Http::fake()`. Nessuna scrittura reale su Redis: `Redis::shouldReceive(...)`.
- Esecuzione dei test: `docker exec php-osm2cai2 php artisan test --filter=<Classe>`.
- Identificatori in inglese, commenti e docblock in italiano.
- **Nessun commit durante l'esecuzione.** I blocchi «Commit» dei task sono solo il messaggio da usare: il primo commit lo fa il dev.

## Review Focus

1. **`updateOrCreate` del package.** La condizione arriva come where `Nested`, dentro una sottoquery. Se il riconoscimento guarda solo i where `Basic`, il job legge la riga giusta e scrive su quella sbagliata. Test: `test_update_or_create_by_osmfeatures_id_writes_route_without_parent` (Task 1).
2. **Il chiamante ha già un ordinamento.** Vince il suo, il Builder non aggiunge nulla. Test: `test_explicit_order_is_kept` (Task 1).
3. **Colonna qualificata** `hiking_routes.osmfeatures_id`: deve essere riconosciuta come quella non qualificata. Test: `test_qualified_column_is_recognized` (Task 1).
4. **Ricerche che non sono per uguaglianza, o che restituiscono più righe** (`ilike` della Resource Nova, `!= ''` del controllo orfani, `get()`): restano identiche ([R3](overview.md#r3)). Test: `test_non_equality_lookup_is_not_reordered` e `test_get_returns_all_rows` (Task 1).
5. **Status invariato.** Se la sync non cambia lo status, nessun `UpdateEcTrackAwsJob` deve partire per le tappe. Test: `test_no_child_dispatch_when_status_unchanged` (Task 2).

**Come riprodurre l'ordine fisico nei test** (vale per entrambi i task): si crea la route padre, poi la tappa, poi si fa un `UPDATE` sulla route con `DB::table('hiking_routes')->where('id', $parent->id)->update(['name' => …])`. La nuova versione della riga finisce dopo la tappa, e un `SELECT` senza `ORDER BY` restituisce prima la tappa. Ogni test lo verifica con un'asserzione iniziale (`DB::selectOne("select id from hiking_routes where osmfeatures_id = ? limit 1", [...])->id === $child->id`). Senza questa asserzione il test potrebbe passare anche senza la correzione.

---

### Task 1: Builder di `HikingRoute` per le ricerche per `osmfeatures_id`

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-1-builder-di-hikingroute-per-le-ricerche-per-osmfeatures_id)

Realizza [R1](overview.md#r1) e [R3](overview.md#r3).

**Files:**
- Create: `app/Models/Builders/HikingRouteBuilder.php`
- Modify: `app/Models/HikingRoute.php` (aggiunta di `newEloquentBuilder`)
- Test: `tests/Unit/Models/HikingRouteOsmfeaturesLookupTest.php`

**Interfaces:**
- Produces: `App\Models\Builders\HikingRouteBuilder extends Illuminate\Database\Eloquent\Builder`, con `public function first($columns = ['*'])`; `HikingRoute::newEloquentBuilder($query): HikingRouteBuilder`.

- [ ] **Step 1: Scrivere i test**

  Fixture: `osmfeatures_id` `R8929001`; route padre (`app_id` 1, senza padre) e tappa (`app_id` 2, `parent_hiking_route_id` = padre), entrambe create con `HikingRoute::factory()->createQuietly([...])` e una geometria `MULTILINESTRINGZ` diversa; poi l'`UPDATE` che porta la tappa in testa (vedi sopra).

  - `test_first_by_osmfeatures_id_returns_route_without_parent`: dopo l'asserzione sull'ordine fisico, `HikingRoute::where('osmfeatures_id', 'R8929001')->first()->id === $parent->id`.
  - `test_update_or_create_by_osmfeatures_id_writes_route_without_parent`: `HikingRoute::updateOrCreate(['osmfeatures_id' => 'R8929001'], ['name' => 'updated'])` → la route padre ha `name = 'updated'`, la tappa ha il nome originale, e le righe con quell'id restano 2.
  - `test_first_prefers_lowest_id_among_rows_without_parent`: due righe senza padre con lo stesso id, aggiornata per ultima quella con l'`id` più basso → `first()` restituisce l'`id` più basso.
  - `test_single_row_is_returned_unchanged`: una sola riga con `app_id` 2 e senza padre → `first()` la restituisce.
  - `test_qualified_column_is_recognized`: `where('hiking_routes.osmfeatures_id', 'R8929001')->first()` → la route padre.
  - `test_explicit_order_is_kept`: `where('osmfeatures_id', 'R8929001')->orderByDesc('parent_hiking_route_id')->first()` → la tappa.
  - `test_non_equality_lookup_is_not_reordered`: con `DB::enableQueryLog()`, `where('osmfeatures_id', 'ilike', 'R8929%')->first()` → l'SQL eseguito non contiene `parent_hiking_route_id`.
  - `test_get_returns_all_rows`: `where('osmfeatures_id', 'R8929001')->get()` → 2 righe, e l'SQL non contiene `parent_hiking_route_id`.

- [ ] **Step 2: Eseguire i test e verificare che falliscano**

  Run: `docker exec php-osm2cai2 php artisan test --filter=HikingRouteOsmfeaturesLookupTest`
  Expected: FAIL su `returns_route_without_parent`, `update_or_create`, `qualified_column` e `prefers_lowest_id`; gli altri passano già.

- [ ] **Step 3: Implementare `HikingRouteBuilder::first()` e `HikingRoute::newEloquentBuilder()`**

  `first()` aggiunge l'ordinamento solo se `$this->query->orders` è vuoto e i where contengono un'uguaglianza su `osmfeatures_id`, poi chiama `parent::first($columns)`. Il riconoscimento è un metodo privato ricorsivo su `$this->query->wheres`:
  - type `Basic` con operatore `=` e colonna `osmfeatures_id` o `hiking_routes.osmfeatures_id`;
  - type `Nested`: si scende in `$where['query']->wheres`. È la forma che produce `updateOrCreate`.

  L'ordinamento è `orderByRaw('hiking_routes.parent_hiking_route_id is not null')->orderBy('hiking_routes.id')`. Il docblock spiega il perché, cioè la tappa SI con lo stesso `osmfeatures_id`, con un rimando a oc:8929.

- [ ] **Step 4: Eseguire i test e verificare che passino**

  Run: `docker exec php-osm2cai2 php artisan test --filter=HikingRouteOsmfeaturesLookupTest`
  Expected: PASS, 8 test.

- [ ] **Step 5: Verificare che le suite esistenti non cambino**

  Run: `docker exec php-osm2cai2 php artisan test --testsuite=Unit` e `--testsuite=Api`
  Expected: gli stessi esiti che si hanno senza la modifica (`git stash` per il confronto, se qualcosa fallisce).

- [ ] **Step 6: Commit**

  `fix(oc:8929): la ricerca per osmfeatures_id preferisce la route senza padre`

### Task 2: lo status scritto dalla sync arriva alle tappe SI figlie

Realizza [R2](overview.md#r2). Verifica [R1](overview.md#r1) end-to-end sul job vero del package.

**Files:**
- Modify: `app/Observers/HikingRouteObserver.php` — `syncOsm2caiStatusToChildSiHikingRoutes` da `private` a `public`, con parametro tipizzato `HikingRoute $hikingRoute`. Il corpo non cambia.
- Modify: `app/Models/HikingRoute.php` — in `osmfeaturesUpdateLocalAfterSync()`, dopo `updateQuietly()` e `refresh()`, se `$statusChanged`.
- Modify: `app/Console/Commands/UpdateHikingRoutesCommand.php` — dopo `updateQuietly()` e `refresh()`, se `isset($updateData['osm2cai_status'])`.
- Test: `tests/Unit/Models/HikingRouteOsmfeaturesSyncTest.php`
- Test: `tests/Unit/Commands/UpdateHikingRoutesCommandTest.php` (un test in più)

**Interfaces:**
- Consumes: il Builder del Task 1, attraverso `HikingRoute::where(...)` e `updateOrCreate`.
- Produces: `HikingRouteObserver::syncOsm2caiStatusToChildSiHikingRoutes(HikingRoute $hikingRoute): void`, pubblico. I due punti di chiamata usano `app(HikingRouteObserver::class)->syncOsm2caiStatusToChildSiHikingRoutes($model)`.

- [ ] **Step 1: Scrivere i test**

  `HikingRouteOsmfeaturesSyncTest` esegue il job vero: `(new \Wm\WmOsmfeatures\Jobs\OsmfeaturesSyncJob('R8929001', HikingRoute::class))->handle()`.
  - Fixture: route padre e tappa con SDA 2 e la tappa in testa nell'ordine fisico.
  - `Http::fake` su `https://osmfeatures.maphub.it/api/v1/features/hiking-routes/R8929001` con una risposta GeoJSON: `MultiLineString` diversa da entrambe le geometrie, `properties.osm2cai_status = 3`, `properties.updated_at = null`, `properties.osm_id = 8929001`.
  - `Redis::shouldReceive('sadd')` e `Redis::shouldReceive('expire')`.

  Test:
  - `test_sync_job_updates_route_without_parent`: la route padre ha la nuova geometria (confronto con `ST_Equals` su `ST_Force2D`), il nuovo `osmfeatures_data` e status 3.
  - `test_sync_job_leaves_child_geometry_and_data_untouched`: la tappa ha geometria, `osmfeatures_data` e `properties` identici a prima.
  - `test_sync_job_propagates_status_to_child`: la tappa ha status 3, e `Bus::assertDispatched(UpdateEcTrackAwsJob::class, fn ($job) => $job->getEcTrack()->id === $child->id)`.
  - `test_no_child_dispatch_when_status_unchanged`: con `properties.osm2cai_status = 2` nella risposta, nessun `UpdateEcTrackAwsJob` per la tappa.

  In `UpdateHikingRoutesCommandTest`:
  - `test_updates_route_without_parent_and_propagates_status_to_child`: route padre e tappa in testa con SDA 2, lista e dettaglio simulati con `osm2cai_status` 3, poi `artisan('osm2cai:update-hiking-routes')`. La route padre ha la nuova geometria e status 3; la tappa ha la geometria di prima e status 3.

- [ ] **Step 2: Eseguire i test e verificare che falliscano**

  Run: `docker exec php-osm2cai2 php artisan test --filter='HikingRouteOsmfeaturesSyncTest|UpdateHikingRoutesCommandTest'`
  Expected: FAIL sui test di propagazione (la tappa resta a SDA 2). I test sulla riga giusta passano già grazie al Task 1.

- [ ] **Step 3: Rendere pubblica la propagazione e chiamarla nei due percorsi**

  Come descritto nella lista Files. Nessuna nuova logica: il metodo dell'observer confronta già ogni tappa prima di salvarla, e avvia `UpdateEcTrackAwsJob` solo per quelle cambiate.

- [ ] **Step 4: Eseguire i test e verificare che passino**

  Run: `docker exec php-osm2cai2 php artisan test --filter='HikingRouteOsmfeaturesSyncTest|UpdateHikingRoutesCommandTest|HikingRouteObserverTest'`
  Expected: PASS.

- [ ] **Step 5: Commit**

  `fix(oc:8929): lo status scritto dalla sync osmfeatures arriva alle tappe SI`

### Task 3: riallineamento della route 16041 (a mano, dopo il deploy)

Realizza [R5](overview.md#r5). Non si scrive codice: lo esegue il dev in produzione, dopo che la correzione è in `develop` e deployata.

- [ ] **Step 1:** su OSM, la relazione `R9230884`: capire perché osmfeatures la restituisce in 11 segmenti (buchi, vie non collegate) e, se serve, correggerla su OSM e aspettare che osmfeatures si aggiorni.
- [ ] **Step 2:** sulla `detail view` della Resource `HikingRoute` 16041, l'action «Manage Validation» fa il revert (SDA 3). Lo status passa anche alla tappa 30158.
- [ ] **Step 3:** riaprire la `detail view` della 16041 e verificare che la geometria sia quella di osmfeatures.
- [ ] **Step 4:** «Manage Validation» per validare di nuovo (SDA 4).
- [ ] **Step 5:** annotare in `notes.md` chi l'ha fatto, quando, e il numero di segmenti della geometria finale.
