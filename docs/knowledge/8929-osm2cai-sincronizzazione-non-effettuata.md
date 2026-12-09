# Sync osmfeatures di route e tappe SI con lo stesso `osmfeatures_id`

## Come funziona oggi

Una tappa Sentiero Italia con osm_id (`app_id = 2`, `parent_hiking_route_id` valorizzato) condivide
l'`osmfeatures_id` della route padre (`app_id = 1`): lo scrivono i command
`osm2cai:populate-osmfeatures-id-from-sicai-db` e `-from-api` (oc:7186). Le due righe stanno nella
stessa tabella `hiking_routes` (vedi [identita-polimorfica-delle-tracce.md](identita-polimorfica-delle-tracce.md));
per le API pubbliche vedi [8894-tappe-sicai-duplicate-due-osm2cai-id-per-lo-stesso-osm-id.md](8894-tappe-sicai-duplicate-due-osm2cai-id-per-lo-stesso-osm-id.md).

**Quale riga trova una ricerca per `osmfeatures_id`.** `HikingRoute` (e le sottoclassi `SiHikingRoute`,
`SiMTBRoute`) usa `App\Models\Builders\HikingRouteBuilder`, che ridefinisce solo `first()`: se la query
contiene un'uguaglianza su `osmfeatures_id` (anche `hiking_routes.osmfeatures_id`, anche dentro un where
annidato come quello di `updateOrCreate`) e il chiamante non ha scelto un ordinamento, aggiunge
«prima le righe senza `parent_hiking_route_id`, poi l'`id` più basso». Così il job del package
`wm-osmfeatures` (`where(...)->first()` e `updateOrCreate`), `HikingRoute::osmfeaturesUpdateLocalAfterSync()`
e `osm2cai:update-hiking-routes` trovano sempre la route e mai la tappa. Il comportamento non si vede
dove si chiama `first()`.

Il Builder **non** riconosce, e quindi non ordina:
- `whereIn('osmfeatures_id', [...])` anche con un solo valore;
- `first()` chiamato su una relazione `BelongsToMany`.

Ordina invece anche una query con `distinct` o `groupBy`, che con l'`ORDER BY` aggiunto può essere
rifiutata da Postgres. Nessun chiamante usa oggi queste forme. La correzione dipende da come Laravel e il package costruiscono
la ricerca: se cambiano forma, falliscono i test in `tests/Unit/Models/HikingRouteOsmfeaturesSyncTest.php`,
che eseguono il job vero del package partendo da una tabella in cui la tappa è letta per prima.

**Cosa la sync scrive sulle tappe.** Geometria, `osmfeatures_data` e `properties` di una tappa con padre
non vengono mai scritti dalla sync. Lo status sì: la sync scrive con `updateQuietly()`, che salta
l'observer, quindi `osmfeaturesUpdateLocalAfterSync()` e `osm2cai:update-hiking-routes` chiamano
esplicitamente `HikingRouteObserver::syncOsm2caiStatusToChildSiHikingRoutes()`, la stessa propagazione
che l'observer fa ai salvataggi da Nova (oc:8197).

**La `detail view` invece scrive sulla tappa.** La Resource Nova `SiHikingRoute` eredita
`prepareModelForDetailView()` dalla Resource `HikingRoute`: aprendo la `detail view` di una tappa a
SDA ≤ 3, la sua geometria e il suo `osmfeatures_data` vengono sostituiti con quelli della relazione OSM
intera. Una tappa scende a SDA ≤ 3 quando viene declassata la route padre.

**Casi ancora aperti:**
- se osmfeatures restituisce status 0, `osmfeaturesUpdateLocalAfterSync()` cancella la route padre; la
  chiave esterna (`nullOnDelete`) toglie il padre alla tappa, che da quel momento è l'unica riga con
  quell'`osmfeatures_id` e verrebbe scritta dalla sync successiva;
- il revert della validazione non fa partire una sync: la route declassata aspetta la sync delle 07:00
  o l'apertura della `detail view`;
- `osmfeatures_updated_at` è NULL per la maggior parte delle route (osmfeatures restituisce
  `updated_at = null`), quindi il filtro di `osm2cai:update-hiking-routes` sul suo massimo non è
  affidabile.

## Perché così

- **Un Builder che ordina, invece di un filtro** (oc:8929): il package `wm-osmfeatures` non può essere
  modificato (lo usa anche ersaf) e cerca con `first()`; ordinare corregge anche le sue ricerche senza
  toccarle. Escludere le righe con `app_id = 2` avrebbe fatto creare a `updateOrCreate` una route nuova
  per ogni route solo SI che compare in osmfeatures.
- **Il Builder in `app/Models/Builders/`** (oc:8929): il comando `wm-osmfeatures:sync` cerca i modelli
  da sincronizzare leggendo i file di primo livello di `app/Models/`.
- **Lo status segue la route padre anche dalla sync** (oc:8929): con oc:8197 si è deciso che lo SDA delle
  tappe segue quello della route padre; senza la propagazione dalla sync una coppia si sarebbe
  disallineata al primo cambio su OSM.
- **La `detail view` delle tappe resta com'è** (oc:8929): è il comportamento di prima, e la correzione
  riguarda solo la sync.

## Come ci siamo arrivati

- **Sync con job e command propri per le route** (oc:8929, scartata): avrebbe copiato nello shard la
  logica del package (inizializzazione della tabella, batch con i PBF, controllo degli orfani), da
  riallineare a mano a ogni aggiornamento del package.
