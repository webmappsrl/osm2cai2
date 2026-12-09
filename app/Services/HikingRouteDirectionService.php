<?php

namespace App\Services;

/**
 * Stabilisce se la geometria salvata di un percorso va al contrario rispetto all'ordine dei
 * membri della relazione OSM (oc:8931).
 *
 * Il riferimento è la geometria di osmfeatures (`osmfeatures_data.geometry`): una parte per way,
 * nell'ordine dei membri. Il verso di disegno delle singole way non conta: la partenza è il capo
 * della prima parte che non tocca la seconda, l'arrivo il capo dell'ultima che non tocca la
 * penultima. Tutto lavora su array GeoJSON, senza query.
 */
class HikingRouteDirectionService
{
    /** Distanza massima, in metri, tra un capo della geometria salvata e un capo di riferimento. */
    public const END_TOLERANCE_METERS = 50;

    /**
     * Partenza e arrivo del percorso secondo l'ordine dei membri.
     *
     * @return array|null [startPoint, endPoint], oppure null se non si possono stabilire
     *                    (geometria assente o di una parte sola, capi ambigui, anello)
     */
    public function referenceEnds(?array $osmfeaturesGeometry): ?array
    {
        $parts = $this->parts($osmfeaturesGeometry);
        if ($parts === null || count($parts) < 2) {
            return null;
        }

        $start = $this->freeEnd($parts[0], $parts[1]);
        $end = $this->freeEnd($parts[count($parts) - 1], $parts[count($parts) - 2]);
        if ($start === null || $end === null) {
            return null;
        }

        if ($this->distanceMeters($start, $end) < self::END_TOLERANCE_METERS) {
            return null;
        }

        return [$start, $end];
    }

    /**
     * @return bool|null true se la geometria salvata (una parte sola) va dall'arrivo alla
     *                   partenza, false se va dalla partenza all'arrivo, null se non si può dire
     */
    public function isReversed(array $savedGeometry, ?array $osmfeaturesGeometry): ?bool
    {
        $saved = $this->parts($savedGeometry);
        if ($saved === null || count($saved) !== 1) {
            return null;
        }

        $ends = $this->referenceEnds($osmfeaturesGeometry);
        if ($ends === null) {
            return null;
        }

        [$start, $end] = $ends;
        $first = reset($saved[0]);
        $last = end($saved[0]);

        $reversedFits = $this->near($first, $end) && $this->near($last, $start);
        $straightFits = $this->near($first, $start) && $this->near($last, $end);
        if (! $reversedFits && ! $straightFits) {
            return null;
        }

        // Se i capi di riferimento sono vicini, una linea può stare nella tolleranza in entrambi i
        // versi: vince quello con i capi più vicini.
        $reversedGap = $this->distanceMeters($first, $end) + $this->distanceMeters($last, $start);
        $straightGap = $this->distanceMeters($first, $start) + $this->distanceMeters($last, $end);
        if ($reversedFits && $straightFits) {
            return $reversedGap < $straightGap;
        }

        return $reversedFits;
    }

    /**
     * true se la geometria ha almeno due parti e almeno una non comincia esattamente dove finisce
     * la precedente.
     */
    public function hasIncoherentParts(array $savedGeometry): bool
    {
        $parts = $this->parts($savedGeometry);
        if ($parts === null || count($parts) < 2) {
            return false;
        }

        for ($i = 1, $n = count($parts); $i < $n; $i++) {
            if (! $this->samePoint(end($parts[$i - 1]), reset($parts[$i]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Le parti di una LineString o MultiLineString, ognuna con almeno un punto; null se la
     * geometria non è di quei tipi o ha parti vuote.
     */
    private function parts(?array $geometry): ?array
    {
        $type = $geometry['type'] ?? null;
        $coordinates = $geometry['coordinates'] ?? null;
        if (! is_array($coordinates)) {
            return null;
        }

        $parts = match ($type) {
            'LineString' => [$coordinates],
            'MultiLineString' => $coordinates,
            default => null,
        };
        if ($parts === null || $parts === []) {
            return null;
        }

        foreach ($parts as $part) {
            if (! is_array($part) || $part === [] || ! is_array(reset($part)) || ! is_array(end($part))) {
                return null;
            }
        }

        return array_values($parts);
    }

    /** Il capo di $part che non tocca $neighbour; null se lo toccano entrambi o nessuno. */
    private function freeEnd(array $part, array $neighbour): ?array
    {
        $first = reset($part);
        $last = end($part);
        $firstTouches = $this->touchesEnds($first, $neighbour);
        $lastTouches = $this->touchesEnds($last, $neighbour);

        if ($firstTouches === $lastTouches) {
            return null;
        }

        return $firstTouches ? $last : $first;
    }

    private function touchesEnds(array $point, array $part): bool
    {
        return $this->samePoint($point, reset($part)) || $this->samePoint($point, end($part));
    }

    private function samePoint(array $a, array $b): bool
    {
        return $a[0] == $b[0] && $a[1] == $b[1];
    }

    private function near(array $a, array $b): bool
    {
        return $this->distanceMeters($a, $b) <= self::END_TOLERANCE_METERS;
    }

    /** Distanza approssimata in metri (equirettangolare), sufficiente per confronti a 50 m. */
    private function distanceMeters(array $a, array $b): float
    {
        $dx = ($a[0] - $b[0]) * cos(deg2rad(($a[1] + $b[1]) / 2));
        $dy = $a[1] - $b[1];

        return sqrt($dx * $dx + $dy * $dy) * 111000;
    }
}
