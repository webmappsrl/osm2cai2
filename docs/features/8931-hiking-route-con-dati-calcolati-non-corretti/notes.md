> Ticket: oc:8931
> Overview approvata il 2026-12-09 · impronta `2d022b04e3534a3743e1feb676479f1058156694`

## Modifiche ai requisiti

## Divergenze dal piano

- Task 2: il ricalcolo di [R7](overview.md#r7) accoda `UpdateEcTrackDemJob` seguito da
  `UpdateEcTrackAwsJob`, non il solo job DEM: `updateDemData` salva in modo quieto e senza il
  secondo job il WMFE restava con i valori vecchi (trovato dalla review finale).
- Task 3: i test del command cancellano alla fine i file di backup che creano in
  `storage/app/oc-8931/`; i primi giri di prova li avevano lasciati.
- «Moduli toccati» dell'overview non nomina `app/Services/`, dove il piano mette
  `HikingRouteDirectionService` e `HikingRouteDirectionBackup`.

## Bug trovati

- `isReversed` dava per invertita una linea nel verso giusto quando partenza e arrivo di
  riferimento distano fra 50 e 100 m (ogni capo salvato è nella tolleranza di entrambi). Ora vince
  l'assegnazione con i capi più vicini. In locale nessun sentiero è in questa situazione.

## Decisioni

- Dry-run sul DB locale (dump di maggio): `--id=6023` non fa nulla, perché in locale il 6023 ha
  ancora 25 parti e non la linea unica di produzione; [R6](overview.md#r6) si verifica solo in
  produzione. Se in produzione il 6023 risultasse a più parti, rientrerebbe in
  [R7](overview.md#r7) e non nel giro di [R1](overview.md#r1). Sull'intero DB locale con
  `--recompute-dem`: 2 geometrie da girare, 1.018 `dem_data` da ricalcolare, 2.565 non decidibili
  (quasi tutti per geometria di osmfeatures di una parte sola).

## Follow-up

- TDH (`hiking_routes.tdh`): dopo il giro non si ricalcola sui percorsi SDA 4, perché
  `HikingRouteObserver::saving` salta `ComputeTdhJob` per lo stato 4. Sul 6023 i valori TDH
  possono restare invertiti.
- Sentieri con `properties.osmid` (5 in locale, nessuno da girare): `UpdateEcTrackFromOsmJob`
  riunirebbe la geometria da OSM e annullerebbe il giro, come per le tappe SI.
- `--restore` va eseguito a code ferme: non tiene conto dei job della catena ancora in coda, rimette
  le `properties` per intero (perdendo modifiche successive) e non rigenera il PBF.
- Il file di backup si riscrive per intero a ogni record e ha un nome al secondo: con molti
  percorsi conviene un formato in append.
- Mancano test a livello di command per `osmfeatures_data` senza geometria e per una geometria a più
  parti senza `--recompute-dem` (coperti a livello di servizio).
