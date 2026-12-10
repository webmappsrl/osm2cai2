> Ticket: oc:9028
> Stato: seguito senza divergenze

# Piano — linea del rilievo solo se il rilievo esiste

## Task 1 — Test che riproduce il bug
`tests/Feature/HikingRouteFeatureCollectionMapTest.php`: crea una `HikingRoute` con `geometry` e senza `geometry_raw_data`, chiama `getFeatureCollectionMap()` e verifica che nessuna feature abbia `properties.strokeColor = red` ([R1](overview.md#r1)). Un secondo test con `geometry_raw_data` valorizzato verifica che la feature rossa ci sia e abbia la geometria del rilievo, non quella del percorso ([R2](overview.md#r2)). Il primo deve fallire prima della correzione.

## Task 2 — Correzione
In `HikingRoute::getFeatureCollectionMap()` la condizione diventa `if ($uncheckedGeometryFeature && $this->geometry_raw_data)`: senza rilievo si passa al ramo `else`, che non aggiunge la feature rossa ([R1](overview.md#r1), [R2](overview.md#r2)).

## Task 3 — Verifica
Test del Task 1 verdi; prova in locale su un percorso senza rilievo (id 2) e su uno con rilievo (id 149) che la mappa restituisca rispettivamente nessuna feature rossa e la feature rossa con il rilievo.

Commit (lo fa il dev): `fix(oc:9028): show the survey line on the hiking route map only when a survey exists`
