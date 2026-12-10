> Ticket: oc:9028
> Overview approvata il 2026-12-10 · impronta `1650290fe9dbc4ff45d2a0fc5ade2936fc5812e3`

# Notes — [OSM2CAI] popolamento non corretto del campo geometria rilievo

## Modifiche ai requisiti

Nessuna.

## Divergenze dal piano, task per task

Nessuna.

## Bug trovati

- 2026-12-10 — `getFeatureMap(null)` del trait `FeatureCollectionMapTrait` (wm-package) usa `$this->geometry`: ogni chiamante che passa una geometria opzionale vuota riceve la geometria del modello. È l'origine di questo bug e del difetto analogo in `Poles::getFeatureCollectionMap()`.

## Decisioni

- 2026-12-10 — Il branch nasce da `origin/develop`, non dal branch di oc:8931 (non ancora mergiato).
  - **Scartato:** correggere il fallback in wm-package: è condiviso, e cambierebbe le mappe di altri modelli e progetti.
- 2026-12-10 — Fase challenge saltata, d'accordo con il dev: la modifica è una condizione in un metodo di sola lettura.

## Follow-up

- `Poles::getFeatureCollectionMap()` (`app/Models/Poles.php`) chiama `getFeatureMap($route->geometry_raw_data)` sul palo: per un percorso senza rilievo disegna la geometria del palo con il tooltip del percorso.
- 757 percorsi (dump del 12/05/2026) hanno `geometry_raw_data` uguale a `geometry`: origine non verificata (import da osm2cai v1 o file caricato uguale alla traccia OSM).
- Due SDA 4 di app_id 1 non hanno rilievo (dump del 12/05/2026), entrambi validati in osm2cai v1: id 12146 (relazione OSM 2120055, ref 608B, 2022-12-04) e id 21482 (relazione OSM 12727336, ref 942, 2023-05-13). Le validazioni attuali richiedono il rilievo: va caricato da chi gestisce quei percorsi.
