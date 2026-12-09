<?php

namespace App\Models\Builders;

use Illuminate\Database\Eloquent\Builder;

/**
 * Builder di HikingRoute.
 *
 * Lo stesso osmfeatures_id puo' comparire sia su una route (senza padre) sia
 * su una tappa Sentiero Italia figlia (parent_hiking_route_id valorizzato).
 * Le ricerche per uguaglianza su osmfeatures_id, comprese quelle del pacchetto
 * wm-osmfeatures (first(), updateOrCreate()), senza ordinamento restituirebbero
 * la riga che Postgres legge per prima (ordine fisico). Qui first() preferisce
 * sempre la route senza padre, e a parita' l'id piu' basso (oc:8929).
 */
class HikingRouteBuilder extends Builder
{
    /**
     * Esegue la query e restituisce il primo risultato, preferendo la route
     * senza padre quando la ricerca e' per uguaglianza su osmfeatures_id.
     *
     * @param  array|string  $columns
     * @return \Illuminate\Database\Eloquent\Model|object|static|null
     */
    public function first($columns = ['*'])
    {
        if (empty($this->query->orders) && $this->hasOsmfeaturesIdEquality($this->query->wheres ?? [])) {
            $this->orderByRaw('hiking_routes.parent_hiking_route_id is not null')
                ->orderBy('hiking_routes.id');
        }

        return parent::first($columns);
    }

    /**
     * Cerca ricorsivamente un'uguaglianza su osmfeatures_id nei where.
     * Scende nei where annidati, la forma prodotta da updateOrCreate().
     */
    private function hasOsmfeaturesIdEquality(array $wheres): bool
    {
        foreach ($wheres as $where) {
            $type = $where['type'] ?? null;

            if ($type === 'Basic'
                && ($where['operator'] ?? null) === '='
                && in_array($where['column'] ?? null, ['osmfeatures_id', 'hiking_routes.osmfeatures_id'], true)) {
                return true;
            }

            if ($type === 'Nested' && $this->hasOsmfeaturesIdEquality($where['query']->wheres ?? [])) {
                return true;
            }
        }

        return false;
    }
}
