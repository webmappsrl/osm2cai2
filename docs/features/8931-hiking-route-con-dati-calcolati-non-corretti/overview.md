> Ticket: oc:8931
> Stato: chiusa il 2026-12-10 · approvata il 2026-12-09

# [OSM2CAI] hiking route con dati calcolati non corretti

## Cosa cambia

Un command riporta nel verso giusto le geometrie dei percorsi salvate al contrario rispetto
all'ordine dei membri della relazione OSM, e ne ricalcola i dati DEM. Sui soli percorsi girati riscrive i campi DEM di primo livello dal nuovo `dem_data` e svuota `manual_data`. Dopo il command, e dopo la correzione del DEM nel repo `dem` (stesso ticket),
salita, discesa e quote dei percorsi coinvolti vanno nel verso `from` → `to`.

## Perché

Il cliente segnala che la HikingRoute 6023 (relazione OSM 7670035, da Rifugio Rivetti a Rifugio
Sant'Antonio in Valvogna) ha salita e discesa invertite: l'API v2 restituisce `ascent 1416`,
`descent 606`, `ele_from 1383`, `ele_to 2193`, valori di un percorso che sale da Valvogna al
Rivetti.

La causa è nel servizio DEM, che unisce i segmenti della relazione con `ST_LineMerge` senza
rispettarne l'ordine e, se i segmenti sono disegnati in versi diversi, può restituire la linea
al contrario. La correzione è nel repo `dem`. I dati già salvati però restano invertiti:

- `UpdateEcTrack3DDemJob` di wm-package ha sostituito la geometria del percorso con la linea
  invertita restituita dal DEM. Il DEM conserva il verso di una linea unica, quindi ricalcolare
  non basta: la linea va prima girata.
- Il 6023 è validato (SDA 4): il sync osmfeatures non ne aggiorna più la geometria.
- Il sync scrive `dem_enrichment` di osmfeatures nelle properties di primo livello, e
  `updateManualData` di wm-package le copia in `manual_data` perché diverse da `dem_data`.
  `manual_data` ha la precedenza nel GeoJSON WMFE e non si aggiorna finché la geometria non
  cambia.

La distanza di 3 km citata nel ticket non è riproducibile: API, Nova e osmfeatures riportano 15
km. Resta fuori da questo lavoro.

## Punto di partenza

- `app/Traits/OsmfeaturesGeometryUpdateTrait.php`: salva la geometria di osmfeatures (una parte
  per way, nell'ordine dei membri) e blocca gli aggiornamenti quando `osm2cai_status > 3`.
- `wm-package/src/Jobs/Track/UpdateEcTrack3DDemJob.php`: sostituisce la geometria con quella
  restituita dal DEM, con `saveQuietly()`.
- `app/Models/HikingRoute.php`, `extractDemProperties`: porta `dem_enrichment` nei campi di primo
  livello durante il sync.
- `wm-package/src/Services/Models/EcTrackService.php`, `updateManualData`: copia in `manual_data`
  i campi di primo livello diversi da `dem_data` e da `osm_data`.
- Esiste un precedente di pulizia di `manual_data`, limitato alle tappe SI:
  `app/Console/Commands/CleanupSiHikingRoutesManualDataCommand.php` (oc:7954, oc:7982).
- Nel dump locale di maggio: 378 percorsi con verso discordante fra `dem_data` e
  `dem_enrichment`; 52 con `manual_data` identico in tutti i campi a `dem_enrichment`.

## Requisiti

- <a id="r1"></a>**R1** — Il command lavora solo sui sentieri (`app_id = HikingRoute::OSM2CAI_APP_ID`), mai sulle tappe del Sentiero Italia. Individua i percorsi la cui geometria salvata va al contrario rispetto all'ordine dei membri della relazione (preso dalla geometria di osmfeatures salvata in `osmfeatures_data`), ne gira la geometria e ne ricalcola i dati DEM.
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_reversed_geometry_is_flipped_and_data_chain_is_started`
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_si_stages_are_never_touched`
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_line_running_from_first_to_last_member_is_not_flipped`
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_ends_within_tolerance_are_recognised`
- <a id="r2"></a>**R2** — Il command tratta anche i percorsi validati (SDA 4): il tracciato resta lo stesso (cambia l'ordine dei punti; la catena di wm-package ne ricalcola le quote), e `osm2cai_status`, `validator_id` e `validation_date` non cambiano.
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_reversed_geometry_is_flipped_and_data_chain_is_started`
  - Verifica: a mano — dev, 2026-12-10: 6023 locale in stato SDA 4, dopo il command `osm2cai_status` e `validation_date` invariati
- <a id="r3"></a>**R3** — Il command non modifica `manual_data` dei percorsi di cui non gira la geometria. Sui percorsi di cui gira la geometria, a catena di wm-package finita, riscrive i campi DEM di primo livello con i valori del nuovo `dem_data` e svuota `manual_data`, nello stesso lancio; se `dem_data` non risulta ricalcolato non tocca quei campi e segnala il percorso.
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_flip_rewrites_top_level_dem_fields_from_new_dem_data_and_clears_manual_data`
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_flip_without_recomputed_dem_data_leaves_fields_and_reports_it`
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_chain_error_is_reported_and_fields_are_still_rewritten`
- <a id="r4"></a>**R4** — Con `--dry-run` il command non scrive nulla ed elenca i percorsi che modificherebbe, con id, SDA e cosa cambierebbe (geometria girata, `dem_data` ricalcolato). L'esecuzione senza `--dry-run` è idempotente: rieseguito, non trova più nulla da fare.
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_dry_run_writes_nothing_and_lists_the_route`
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_second_run_finds_nothing_to_do`
- <a id="r5"></a>**R5** — Un percorso la cui geometria non permette di stabilire il verso (geometria di osmfeatures assente o di una parte sola, oppure capi non riconoscibili) non viene modificato e viene segnalato nell'output.
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_undecidable_route_is_reported_and_not_modified`
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_missing_osmfeatures_geometry_is_not_decidable`
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_single_part_osmfeatures_geometry_is_not_decidable`
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_saved_ends_far_from_reference_are_not_decidable`
- <a id="r6"></a>**R6** — Dopo il deploy del DEM, il ricalcolo in osmfeatures, il sync e l'esecuzione del command, la HikingRoute 6023 restituisce nell'API v2 e nel GeoJSON WMFE salita, discesa e quote nel verso Rifugio Rivetti → Valvogna.
  - Verifica: a mano — dev, 2026-12-10: 6023 locale portata nello stato di produzione, DEM corretto in locale; dopo un lancio API v2 e GeoJSON WMFE nel verso Rivetti → Valvogna. In produzione va ripetuta dopo l'esecuzione (piano, «Esecuzione in produzione», passo 6)
- <a id="r7"></a>**R7** — Con un'opzione dedicata il command ricalcola solo `dem_data` dei sentieri che lo hanno già e la cui geometria salvata è composta da più parti disegnate in versi non coerenti, senza modificarne la geometria. Ai percorsi senza `dem_data` non lo aggiunge. I ricalcoli partono a lotti, e si possono limitare a un id o a un numero massimo di percorsi.
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_recompute_dem_queues_dem_job_only_for_incoherent_routes_with_dem_data`
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_limit_and_id_restrict_the_routes`
- <a id="r8"></a>**R8** — Prima di ogni scrittura il command salva in un file JSON, uno per esecuzione, id, geometria e `properties` di ogni percorso che modifica. Un'opzione di ripristino legge quel file e rimette i valori com'erano, anche per un solo percorso.
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_backup_file_contains_previous_geometry_and_properties`
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_restore_puts_back_previous_values`
  - Verifica: [FixHikingRouteDirectionCommandTest.php](../../../tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php) › `test_restore_with_id_touches_only_that_route`

## Rischi

- **`manual_data` resta com'è sui percorsi non girati.** Per scelta del dev il command non lo
  tocca: nel dump di produzione del 09/12 i sentieri con `manual_data` sono 722, di cui 392
  identici in tutti i campi a `dem_enrichment`. Dove contiene valori invertiti, il GeoJSON WMFE
  continua a mostrarli finché la geometria non cambia o finché qualcuno non lo corregge a mano
  (Resource Nova `EcTrack`, Tab `DEM`, visibile all'Administrator).
- **Ordine delle operazioni.** Deploy del DEM, poi il ricalcolo in osmfeatures
  (`php artisan osmfeatures:dem-enrichment HikingRoute`) e il sync, infine il command: il giro
  ricalcola `dem_data` chiamando il DEM, che deve essere già quello corretto.
- **Ripristino.** Prima dell'esecuzione va fatto il backup del DB (`php artisan wm:backup-run
  --only-db`), come per oc:8867. Il file di [R8](#r8) serve a rimettere a posto singoli percorsi
  senza ripristinare tutto il DB.
- **Percorsi validati.** Si scrive sulla geometria di percorsi SDA 4. Mitigato da [R2](#r2) e
  [R4](#r4): il `--dry-run` elenca i percorsi validati coinvolti prima di eseguire.
- **Carico sul DEM condiviso.** Nel dump di produzione del 09/12 i percorsi a più parti con
  versi non coerenti sono 19.209; per 8.186 l'unione attuale esce al contrario, e di questi solo
  476 hanno `dem_data`. [R7](#r7) riguarda circa 1.100 percorsi (quelli con `dem_data`). Il DEM è
  usato da tutte le applicazioni: mitigato con i lotti e con il limite su id o numero di
  percorsi, da usare per una prova prima dell'esecuzione completa.
- **Relazioni OSM con membri in disordine.** Il verso non si può ricostruire: il percorso non
  viene modificato ([R5](#r5)).

## Out of scope

- La distanza di 3 km segnalata dal cliente, non riproducibile.
- Le tappe del Sentiero Italia (`SiHikingRoute`). Nel dump di produzione del 09/12, 28 delle 32
  geometrie salvate al contrario sono tappe SI con `properties.osmid`: a ogni salvataggio
  `UpdateEcTrackFromOsmJob` di wm-package riscarica la geometria da OSM e la riunisce con
  `ST_LineMerge` nel Postgres di osm2cai, quindi un giro verrebbe annullato. La correzione
  possibile (override di `GeometryComputationService` in osm2cai2) è rimandata.
- Il meccanismo che copia `dem_enrichment` nei campi di primo livello e poi in `manual_data`.
- La pulizia o l'aggiornamento di `manual_data`: se un valore non va bene, lo correggono a mano i
  referenti.
- Modifiche a wm-package.
- La segnaletica (`properties.dem.points_order`, frecce in `properties.signage`): il command non
  la ricalcola e non la elenca. Nel dump di produzione del 09/12 i percorsi con segnaletica la
  cui unione esce oggi al contrario sono 67; si riallineano al primo ricalcolo manuale della
  segnaletica, con l'ordine dei pali che si gira.
- La riga «CALCULATED VALUE» del Tab `Tecnici` in Nova e l'export `RoutesSheet`, che leggono
  `dem_enrichment` di osmfeatures: si correggono da sé quando osmfeatures ricalcola.

## Moduli toccati

- `app/Console/Commands/FixHikingRouteDirectionCommand.php`
- `tests/Unit/Commands/FixHikingRouteDirectionCommandTest.php`
