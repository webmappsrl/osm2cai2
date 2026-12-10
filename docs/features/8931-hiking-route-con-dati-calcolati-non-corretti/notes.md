> Ticket: oc:8931
> Overview approvata il 2026-12-09 · impronta `2d022b04e3534a3743e1feb676479f1058156694`

## Modifiche ai requisiti

### 2026-12-10 — campi DEM dei percorsi girati riscritti nello stesso lancio
- **Requisito:** [R3](overview.md#r3)
- **Effetto:** modificato
- **Decide:** dev, dopo la review
- **Perché:** la sync da osmfeatures salta i percorsi SDA 4
  (`wm-osmfeatures/src/Jobs/OsmfeaturesSyncJob.php:47-50`), quindi dopo il giro i campi di
  primo livello restano invertiti, `updateManualData` li ricopia in `manual_data` e
  [R6](overview.md#r6) non sarebbe soddisfatto: l'API v2 legge i campi di primo livello
  (`getPublicProperties()`), il WMFE dà la precedenza a `manual_data`. Per farlo in un lancio
  solo, il salvataggio dei percorsi girati avviene con la coda sincrona (`queue.default` = `sync`,
  rimessa com'era subito dopo): la catena di wm-package finisce prima della riscrittura. Un errore
  della catena dopo il DEM viene segnalato e il command prosegue. Test:
  `test_flip_rewrites_top_level_dem_fields_*`, `test_flip_without_recomputed_dem_data_*`,
  `test_chain_error_is_reported_*`. Verifica in locale il 2026-12-10 sulla 6023 portata nello
  stato di produzione, con il DEM corretto in locale: un lancio, API v2 e GeoJSON WMFE nel verso
  Rivetti → Valvogna, `manual_data` vuoto.
- **Scartato:** svuotare i campi prima del giro (nessun passo della catena li riscrive e l'API v2
  li mostrerebbe vuoti); un secondo lancio a coda finita (`--sync-dem-fields`), sostituito dal
  lancio unico su richiesta del dev.
- **Testo nuovo:**
  > Il command non modifica `manual_data` dei percorsi di cui non gira la geometria. Sui percorsi di cui gira la geometria, a catena di wm-package finita, riscrive i campi DEM di primo livello con i valori del nuovo `dem_data` e svuota `manual_data`, nello stesso lancio; se `dem_data` non risulta ricalcolato non tocca quei campi e segnala il percorso.

## Divergenze dal piano

- Task 2: il ricalcolo di [R7](overview.md#r7) accoda `UpdateEcTrackDemJob` seguito da
  `UpdateEcTrackAwsJob`, non il solo job DEM: `updateDemData` salva in modo quieto e senza il
  secondo job il WMFE restava con i valori vecchi (trovato dalla review finale).
- Task 3: i test del command cancellano alla fine i file di backup che creano in
  `storage/app/oc-8931/`; i primi giri di prova li avevano lasciati.
- Task 1 e 3 (deciso dal dev il 2026-12-10): `HikingRouteDirectionService` e
  `HikingRouteDirectionBackup` non esistono più come classi in `app/Services/`; la loro logica è
  in metodi privati di `FixHikingRouteDirectionCommand`, che è una tantum e si rimuove dopo
  l'esecuzione in produzione, come gli altri command di bonifica del repo. I test della decisione
  sul verso sono diventati test del command (`test_line_running_from_first_to_last_member_*`,
  `test_ends_within_tolerance_*`, `test_*_not_decidable`, `test_multi_part_saved_*`,
  `test_line_in_the_right_direction_*`); il caso con la geometria salvata come `LineString` non
  c'è più, perché la colonna è `MultiLineStringZ`. Così «Moduli toccati» dell'overview torna
  esatto: il codice nuovo sta solo nel command.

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
