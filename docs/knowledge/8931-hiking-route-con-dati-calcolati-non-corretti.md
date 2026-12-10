# Verso dei sentieri e dati DEM

## Come funziona oggi

**Da dove viene il verso.** Il verso di un sentiero è quello dell'ordine dei membri della relazione
`route=hiking` di OSM: osmfeatures salva la geometria come una parte per way, nell'ordine dei
membri, e osm2cai la riceve in `osmfeatures_data.geometry`. Il verso in cui è disegnata una singola
way non conta: la stessa way può appartenere a più relazioni, e per il wiki OSM («Relation:route»)
lega il verso del percorso solo con i ruoli `forward`/`backward`.

**Come il DEM unisce le parti.** `POST /api/v1/track` del servizio DEM (repo `webmappsrl/dem`)
riceve la MultiLineString e la unisce con `ST_LineMerge`, che con parti disegnate in versi diversi
sceglie da sé il verso della linea. Dalla correzione di oc:8931 il DEM orienta prima le parti:
- parti in sequenza: seguono l'ordine ricevuto, dal capo libero della prima parte a quello
  dell'ultima;
- parti collegate ma fuori sequenza: si parte dal capo libero della prima parte e si prosegue
  seguendo i contatti;
- se la prima parte non è un capo del percorso, se c'è un bivio, o se le parti non formano una
  linea unica, il risultato resta quello di `ST_LineMerge`.

Prima della correzione, per i percorsi a più parti con versi discordi l'unione usciva invertita
in circa metà dei casi: salita e discesa scambiate, `ele_from` ed `ele_to` scambiate.

**Perché una geometria invertita resta invertita.** `UpdateEcTrack3DDemJob` di wm-package
sostituisce la geometria del percorso con la linea restituita dal DEM, con `saveQuietly()`.
Se quella linea era invertita, il percorso ha da quel momento una linea unica al contrario: il DEM
ne conserva il verso, quindi ricalcolare non basta. Sui percorsi SDA 4 la sync da osmfeatures
non aggiorna più la geometria (`OsmfeaturesGeometryUpdateTrait`).

**Trappola: `manual_data` sui percorsi SDA 4.** Il WMFE dà la precedenza a `manual_data`, e
`updateManualData` di wm-package ricostruisce `manual_data` copiandovi i campi DEM di primo livello
di `properties` diversi sia da `dem_data` sia da `osm_data`. Sui percorsi SDA 4 la sync salta il percorso
(`wm-osmfeatures/src/Jobs/OsmfeaturesSyncJob.php`), quindi quei campi non si aggiornano: dopo un
ricalcolo di `dem_data` i valori vecchi finiscono in `manual_data` e restano visibili nell'API v2
(che legge i campi di primo livello) e nel WMFE. Per correggere i dati DEM di un percorso SDA 4
bisogna riscrivere anche i campi di primo livello, come fa il command di oc:8931.

**La correzione dei dati già salvati.** `osm2cai:fix-hiking-route-direction` (command una tantum,
da rimuovere dopo l'esecuzione in produzione) gira le geometrie di una linea salvate al contrario
rispetto all'ordine dei membri, fa girare la catena di wm-package in modo sincrono e riscrive i
campi DEM di primo livello dal nuovo `dem_data`, svuotando `manual_data`. Lavora solo sui
sentieri (`app_id = 1`). Ordine di esecuzione e opzioni in
[docs/features/8931-hiking-route-con-dati-calcolati-non-corretti/plan.md](../features/8931-hiking-route-con-dati-calcolati-non-corretti/plan.md).

**Casi ancora aperti:**
- le tappe SI con `properties.osmid` riprendono la geometria da OSM a ogni salvataggio
  (`UpdateEcTrackFromOsmJob`) e la uniscono con un altro `ST_LineMerge`
  (`wm-package/src/Services/GeometryComputationService.php`), non toccato dalla correzione: un giro
  verrebbe annullato, e una geometria invertita può ancora nascere da lì;
- il TDH non si ricalcola sui percorsi SDA 4 dopo il giro (`HikingRouteObserver::saving` salta
  `ComputeTdhJob` per lo stato 4);
- la segnaletica (`properties.dem.points_order`, frecce) non viene ricalcolata dal command.

## Perché così

- **Correzione nel DEM e non nei singoli client** (oc:8931): l'unione dei segmenti avviene nel
  DEM, usato anche da osmfeatures; correggerla lì sistema il calcolo per tutte le applicazioni.
  Le tracce a linea unica e le catene già ordinate danno lo stesso risultato di prima.
- **Concatenazione per contatto con i segmenti fuori sequenza** (oc:8931): seguire solo l'elenco
  dava un verso sbagliato anche quando il primo e l'ultimo membro erano i capi del percorso.
- **Riscrittura dei campi di primo livello nello stesso lancio** (oc:8931): sui percorsi SDA 4 la
  sync non li aggiorna, e senza riscriverli `manual_data` avrebbe riportato i valori invertiti.

## Come ci siamo arrivati

- **Svuotare i campi DEM di primo livello prima del giro** (oc:8931, scartato): nessun passo della
  catena li riscrive, e l'API v2 li avrebbe mostrati vuoti.
- **Due lanci del command, il secondo a coda finita** (oc:8931, superato): sostituito dal lancio
  unico con la catena sincrona, perché il secondo passo si dimentica e nel frattempo API e WMFE
  restano invertiti.
- **Seguire sempre l'ordine ricevuto anche con i segmenti fuori sequenza** (oc:8931, superato):
  cambiava in modo arbitrario il verso dei percorsi in cui la prima parte non è un capo.
