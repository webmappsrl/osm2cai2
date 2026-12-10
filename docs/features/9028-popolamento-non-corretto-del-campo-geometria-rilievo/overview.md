> Ticket: oc:9028
> Stato: chiusa il 2026-12-10 · approvata il 2026-12-10

# [OSM2CAI] popolamento non corretto del campo geometria rilievo

## Cosa cambia
La mappa della detail view della Resource `HikingRoute` disegna la linea rossa del rilievo solo quando il percorso ha davvero un rilievo caricato (`geometry_raw_data` non vuoto). Un percorso senza rilievo mostra solo la sua geometria.

## Perché
Il cliente ha segnalato che la sync popola il rilievo con la geometria del percorso. La sync non scrive `geometry_raw_data` (verificato con una sync reale su tre percorsi, il 2026-12-10); ma la mappa, per un percorso senza rilievo, disegna comunque una linea rossa «rilievo» identica alla geometria OSM, e il cliente l'ha letta come un campo popolato. È successo anche su un percorso creato da lui, senza alcun caricamento.

## Punto di partenza
`HikingRoute::getFeatureCollectionMap()` (`app/Models/HikingRoute.php`) aggiunge sempre la feature rossa con `getFeatureMap($this->geometry_raw_data)`. `getFeatureMap()` del trait `FeatureCollectionMapTrait` (wm-package), quando riceve `null`, usa `$this->geometry`: oggi la linea rossa di un percorso senza rilievo è la geometria del percorso.

## Requisiti
- <a id="r1"></a>**R1** — La mappa di un percorso senza rilievo non contiene la feature rossa del rilievo.
  - Verifica: [HikingRouteFeatureCollectionMapTest.php](../../../tests/Feature/HikingRouteFeatureCollectionMapTest.php) › `test_route_without_survey_has_no_survey_line`
- <a id="r2"></a>**R2** — La mappa di un percorso con rilievo contiene la feature rossa con la geometria del rilievo, come oggi.
  - Verifica: [HikingRouteFeatureCollectionMapTest.php](../../../tests/Feature/HikingRouteFeatureCollectionMapTest.php) › `test_route_with_survey_shows_the_survey_geometry`

## Rischi
- `SiHikingRoute::getFeatureCollectionMap()` chiama il parent con `false`: non è toccata.
- Le Action di validazione leggono il campo reale nel DB: non cambiano.

## Out of scope
- Il fallback di `getFeatureMap(null)` su `$this->geometry` in wm-package: è usato da altri modelli e progetti, cambiarlo ha effetti fuori da questo ticket.
- `Poles::getFeatureCollectionMap()` (`app/Models/Poles.php`), che chiama `getFeatureMap($route->geometry_raw_data)` sul palo: per un percorso senza rilievo disegna la geometria del palo. Difetto dello stesso tipo, su un'altra mappa: da un ticket a parte.
- I 757 rilievi già presenti uguali alla geometria del percorso.

## Moduli toccati
- `app/Models/HikingRoute.php`
- `tests/Feature/HikingRouteFeatureCollectionMapTest.php`
- `docs/features/9028-popolamento-non-corretto-del-campo-geometria-rilievo/`
