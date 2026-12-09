> Ticket: oc:8929
> Stato: chiusa il 2026-12-09 · approvata il 2026-12-09

# [OSM2CAI] sincronizzazione non effettuata

## Cosa cambia

La sincronizzazione delle hiking route da osmfeatures aggiorna sempre la route, anche quando lo stesso
`osmfeatures_id` è condiviso da una tappa Sentiero Italia figlia. Prima di questa correzione, in quel caso, la sync poteva
scegliere la tappa al posto della route: la route restava ferma a una geometria vecchia e la tappa riceveva
la geometria della relazione OSM intera.

## Perché

Il cliente segnala che la hiking route 16041, declassata il 28/10/2026, non si è riallineata a OSM, e che
altri utenti vedono route con SDA ≤ 3 non sincronizzate.

La verifica sul dump di produzione del 2026-12-07 conferma il problema:

- la 16041 è stata validata di nuovo il 2026-11-20 con una geometria che non è quella attuale di
  osmfeatures (1 linea e 1.564 punti contro 11 linee e 1.308 punti; in produzione ci sono 265 punti che
  su osmfeatures non esistono più). Il suo `osmfeatures_id` `R9230884` è condiviso con la tappa SI 30158,
  che nel dump viene prima;
- la tappa 29455 (`R12616033`, SDA 2) ha la geometria di osmfeatures, mentre la route padre 28237 no;
- 517 `osmfeatures_id` sono condivisi fra una route (`app_id` 1) e una tappa SI figlia (`app_id` 2); per
  416 di loro la prima riga nell'ordine fisico del dump è la tappa.

## Punto di partenza

- La sync notturna `wm-osmfeatures:sync` (07:00, `app/Console/Kernel.php`) avvia per ogni id
  l'`OsmfeaturesSyncJob` del package `wm-osmfeatures`, che cerca la riga con
  `where('osmfeatures_id', …)->first()` e la scrive con `updateOrCreate(['osmfeatures_id' => …])`
  (`wm-osmfeatures/src/Jobs/OsmfeaturesSyncJob.php`, `handle()` ed `extractProperties()`). Poi chiama
  `HikingRoute::osmfeaturesUpdateLocalAfterSync()` (`app/Models/HikingRoute.php`), che usa la stessa
  ricerca per aggiornare geometria e status.
- Il comando `osm2cai:update-hiking-routes` (05:00, `app/Console/Commands/UpdateHikingRoutesCommand.php`)
  cerca la route con la stessa ricerca.
- Nessuna di queste ricerche filtra o ordina: senza `ORDER BY`, Postgres restituisce la prima riga
  nell'ordine fisico della tabella, che cambia a ogni `UPDATE` (vedi
  [docs/knowledge/8894-tappe-sicai-duplicate-due-osm2cai-id-per-lo-stesso-osm-id.md](../../knowledge/8894-tappe-sicai-duplicate-due-osm2cai-id-per-lo-stesso-osm-id.md)).
- Il package `wm-osmfeatures` è usato anche da altri repo (ersaf) e in questo ciclo non può essere
  modificato.
- Lo status delle tappe SI figlie arriva dalla route padre tramite
  `HikingRouteObserver::syncOsm2caiStatusToChildSiHikingRoutes()`.
- La `detail view` della Resource `HikingRoute` riscarica `osmfeatures_data` a ogni apertura e aggiorna la
  geometria solo se SDA ≤ 3 (`app/Nova/HikingRoute.php`, `prepareModelForDetailView()`): lavora sul
  modello aperto, quindi non ha il problema della ricerca.

## Requisiti

- <a id="r1"></a>**R1** — Quando lo stesso `osmfeatures_id` è su più righe di `hiking_routes`, ogni
  ricerca di una sola `HikingRoute` per uguaglianza su `osmfeatures_id` restituisce la riga senza
  `parent_hiking_route_id`; a parità, quella con l'`id` più basso. Vale per la sync da osmfeatures (il job
  del package, compreso `updateOrCreate`, `osmfeaturesUpdateLocalAfterSync` e
  `osm2cai:update-hiking-routes`) e per ogni altro punto dello shard che cerca così, compresi i command
  di import dal DB legacy. Il risultato non dipende dall'ordine fisico della tabella.
  - Verifica: [HikingRouteOsmfeaturesLookupTest.php](../../../tests/Unit/Models/HikingRouteOsmfeaturesLookupTest.php) › `test_first_by_osmfeatures_id_returns_route_without_parent`, `test_update_or_create_by_osmfeatures_id_writes_route_without_parent`, `test_first_prefers_lowest_id_among_rows_without_parent`
  - Verifica: [HikingRouteOsmfeaturesSyncTest.php](../../../tests/Unit/Models/HikingRouteOsmfeaturesSyncTest.php) › `test_sync_job_updates_route_without_parent`
  - Verifica: a mano — Claude con il dev, 2026-12-09: `OsmfeaturesSyncJob` su `R9230884` nel DB locale, con la tappa 30158 letta per prima; la route 16041 ha preso la geometria di osmfeatures, la tappa è rimasta invariata
- <a id="r2"></a>**R2** — La sync non scrive mai geometria, `osmfeatures_data` o `properties` di una
  tappa SI con route padre. Lo status della route padre, invece, viene propagato alle tappe figlie da
  qualunque percorso arrivi, sync compresa, con la stessa logica dell'observer (oc:8197).
  - Verifica: [HikingRouteOsmfeaturesSyncTest.php](../../../tests/Unit/Models/HikingRouteOsmfeaturesSyncTest.php) › `test_sync_job_leaves_child_geometry_and_data_untouched`, `test_sync_job_propagates_status_to_child`, `test_no_child_dispatch_when_status_unchanged`
  - Verifica: [UpdateHikingRoutesCommandTest.php](../../../tests/Unit/Commands/UpdateHikingRoutesCommandTest.php) › `test_updates_route_without_parent_and_propagates_status_to_child`
- <a id="r3"></a>**R3** — Le altre letture di `HikingRoute` restano identiche: le ricerche che non sono per
  uguaglianza su `osmfeatures_id`, quelle che restituiscono più righe, e le route con un `osmfeatures_id`
  unico, comprese le route solo SI senza padre.
  - Verifica: [HikingRouteOsmfeaturesLookupTest.php](../../../tests/Unit/Models/HikingRouteOsmfeaturesLookupTest.php) › `test_non_equality_lookup_is_not_reordered`, `test_get_returns_all_rows`, `test_single_row_is_returned_unchanged`, `test_explicit_order_is_kept`
- <a id="r4"></a>**R4** — Il package `wm-osmfeatures` non viene modificato: la correzione sta tutta nello
  shard osm2cai2.
  - Verifica: a mano — Claude, 2026-12-09: `git diff develop -- wm-osmfeatures` vuoto, submodule senza modifiche
- <a id="r5"></a>**R5** — Dopo il deploy della correzione, la route 16041 è riallineata a osmfeatures con
  la procedura a mano già disponibile in Nova («Manage Validation» per il revert, riapertura della
  `detail view`, nuova validazione), dopo aver controllato su OSM perché osmfeatures la restituisce in 11
  segmenti.
  - Non fatto: [si fa dopo il deploy](notes.md#2026-12-09--il-riallineamento-della-16041-si-fa-dopo-il-deploy)

## Rischi

- **Comportamento che non si vede dove si chiama `first()`**: ancora aperto, è documentato nella pagina
  [docs/knowledge/8929-osm2cai-sincronizzazione-non-effettuata.md](../../knowledge/8929-osm2cai-sincronizzazione-non-effettuata.md),
  insieme alle forme di ricerca che il Builder non riconosce.
- **La correzione dipende da come il package e Laravel costruiscono la ricerca**: ancora aperto, coperto
  dai test che eseguono il job vero del package; è scritto nella stessa pagina di conoscenza.
- **La 16041 con 11 segmenti**: ancora aperto fino al Task 3, che si fa dopo il deploy ([R5](#r5)).

## Out of scope

- **Il campo `osmfeatures_updated_at`**: osmfeatures restituisce `updated_at = null`, il job scrive NULL
  (10.251 route su 11.511 con `app_id` 1 e SDA ≤ 3) e la `detail view` scrive `now()`; il filtro del
  comando delle 05:00 sul massimo di quella colonna non ha quindi un significato affidabile. Va in un
  ticket separato.
- **Sync dopo il revert della validazione**: oggi la route declassata aspetta la sync delle 07:00 o
  l'apertura della `detail view`. Va in un ticket separato.
- **Ripristino della geometria delle 16 tappe SI a SDA ≤ 3**: in produzione la loro geometria coincide
  con quella del proprio `osmfeatures_data`, quindi è stata scritta dalla sync. Se debba essere una
  geometria propria del flusso SI non è stato deciso.
- **Esclusione dalla sync di tutte le righe con `app_id` 2**: le 663 route solo SI senza padre non sono
  mai state sincronizzate (`osmfeatures_data` NULL), ma nessuna regola nel codice lo garantisce.
- **`OsmSyncHikingRouteAction`**: non è registrata in `HikingRoute::actions()`, quindi è codice morto.
- **Ricalcolo di `is_geometry_correct`**: il command `osm2cai:check-hiking-routes-geometry` non risulta
  schedulato.

## Moduli toccati

- `app/Models/HikingRoute.php`
- `app/Models/Builders/HikingRouteBuilder.php`
- `app/Observers/HikingRouteObserver.php`
- `app/Console/Commands/UpdateHikingRoutesCommand.php`
- `tests/Unit/Models/HikingRouteOsmfeaturesLookupTest.php`
- `tests/Unit/Models/HikingRouteOsmfeaturesSyncTest.php`
- `tests/Unit/Commands/UpdateHikingRoutesCommandTest.php`
- `docs/knowledge/8929-osm2cai-sincronizzazione-non-effettuata.md`
- `CLAUDE.md`
