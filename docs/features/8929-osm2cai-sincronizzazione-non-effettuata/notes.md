> Ticket: oc:8929
> Overview approvata il 2026-12-09 · impronta `f28e6550cdfc348d77ad7648ee28493c4942c87b`

# Notes — [OSM2CAI] sincronizzazione non effettuata

## Modifiche ai requisiti

### 2026-12-09 — Il riallineamento della 16041 si fa dopo il deploy
- **Requisito:** [R5](overview.md#r5)
- **Effetto:** non fatto
- **Decide:** dev, con l'approvazione del piano (Task 3, a mano dopo il deploy)
- **Perché:** il riallineamento della 16041 va fatto in produzione, con la correzione già attiva:
  prima del deploy la sync delle 07:00 scriverebbe sulla tappa 30158 fra il revert e la nuova
  validazione. L'esito va annotato qui con una voce «fatto».

## Divergenze dal piano, task per task

### Task 1: Builder di `HikingRoute` per le ricerche per `osmfeatures_id`
`test_explicit_order_is_kept` usa `orderBy('parent_hiking_route_id')` (crescente) invece di
`orderByDesc('parent_hiking_route_id')`. In Postgres l'ordinamento decrescente mette i NULL per
primi, quindi avrebbe restituito la route e non la tappa: il test avrebbe atteso il valore
sbagliato. Con l'ordinamento crescente la tappa viene prima e il test dimostra la stessa cosa, cioè
che un ordinamento scelto dal chiamante vince su quello del Builder.

## Bug trovati

### 2026-12-09 — Test preesistenti che falliscono su `develop`
Le suite Unit e Api hanno 5 test che falliscono anche con il Builder disattivato, quindi non
dipendono da questa modifica: `SignageMapControllerRoundTravelTimeTest` (3 casi: null, zero,
negativi), `HikingRouteSignageExporterTest` (descrizione presa dalle proprietà del palo),
`MiturAbruzzoApiTest` (struttura del GeoJSON rispetto all'API legacy). Non corretti qui.

## Decisioni

### 2026-12-09 — Verifica sul dump di produzione, senza ripristinarlo
- Il dump `last_dump.sql.gz` del 2026-12-07 non è stato caricato nel DB locale: la tabella `hiking_routes`
  è stata estratta dal file compresso e analizzata in sola lettura.
- **Scartato:** ripristinare il dump nel container `postgres-osm2cai2`, perché avrebbe sostituito il DB
  locale.

### 2026-12-09 — Nessuna ricerca sulle call
- Su indicazione del dev non sono state usate le trascrizioni delle call: il connettore Drive non ha
  accesso alla cartella `Google Meet`.

### 2026-12-09 — Nessun tag Orchestrator aggiunto
- Il dev ha scelto di non cercare né associare tag (proposti: `osm2cai2`, `backend`, `osmfeatures`,
  `sentiero-italia`).

### 2026-12-09 — Correzione solo nello shard, con un Builder
- Il package `wm-osmfeatures` non può essere aggiornato (è usato anche da ersaf).
- **Scartato:** un command e un job di sync propri per le `HikingRoute`, con `HikingRoute` tolta dalla
  sync del package: avrebbe duplicato la logica del package (inizializzazione della tabella, batch con i
  PBF, controllo degli orfani).
- **Scartato:** escludere dalla ricerca tutte le righe con `app_id` 2: una route solo SI che compare in
  osmfeatures farebbe creare a `updateOrCreate` una nuova route.

### 2026-12-09 — La `detail view` di una tappa SI resta com'è
- Durante il test in locale la `detail view` della tappa 30158, scesa a SDA 3 per la propagazione
  dello status dal revert della 16041, le ha riscritto geometria e `osmfeatures_data` con quelli
  della relazione OSM intera. La Resource `SiHikingRoute` eredita `prepareModelForDetailView()` dalla
  Resource `HikingRoute` (`app/Nova/HikingRoute.php:896-914`, `:1040`).
- Il dev ha deciso di lasciarla così: è il comportamento di prima, e [R2](overview.md#r2) riguarda solo la sync.
- **Scartato:** saltare `updateOsmfeaturesData()` e `checkAndUpdateFromOsmfeatures()` per le righe con
  `parent_hiking_route_id`.

## Follow-up

- La `detail view` di una tappa SI con padre a SDA ≤ 3 riscrive la geometria della tappa con quella
  della relazione OSM intera (vedi Decisioni). Da riconsiderare insieme alla domanda su cosa debba
  essere la geometria di una tappa SI.
- Se osmfeatures restituisce status 0, `osmfeaturesUpdateLocalAfterSync` cancella la route padre;
  la chiave esterna porta la tappa a `parent_hiking_route_id = NULL`, e da quel momento la tappa è
  l'unica riga con quell'`osmfeatures_id`: una sync successiva la scriverebbe. Probabilità bassa
  (la lista della sync chiede `status=1`), e non è una regressione: prima veniva cancellata la riga
  letta per prima, spesso la tappa.
- Nel comando delle 05:00 le tappe ricevono `UpdateEcTrackAwsJob` quando cambia lo status, la route
  padre no: lacuna già presente prima di questo ticket.
- Il Builder riconosce solo l'uguaglianza su `osmfeatures_id` (anche annidata). Non ordina
  `whereIn` con un solo valore, `first()` chiamato su una relazione `BelongsToMany`, e una query con
  `distinct`/`groupBy` riceverebbe un ORDER BY che Postgres potrebbe rifiutare. Oggi nessun
  chiamante usa queste forme.
- `osmfeatures_updated_at` scritto NULL dal job (osmfeatures restituisce `updated_at = null`) e `now()`
  dalla `detail view`: il filtro del comando delle 05:00 sul suo massimo non è affidabile.
- Sync della route subito dopo il revert della validazione.
- Le 16 tappe SI a SDA ≤ 3 hanno la geometria del proprio `osmfeatures_data`: decidere se va ripristinata
  una geometria propria del flusso SI.
- `OsmSyncHikingRouteAction` non registrata in `HikingRoute::actions()`: codice morto.
- `osm2cai:check-hiking-routes-geometry` non schedulato: `is_geometry_correct` non si ricalcola da solo.
- Il `CLAUDE.md` riporta ancora il container `php81-osm2cai2`; quello attivo è `php-osm2cai2`.
