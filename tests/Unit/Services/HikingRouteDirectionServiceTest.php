<?php

namespace Tests\Unit\Services;

use App\Services\HikingRouteDirectionService;
use PHPUnit\Framework\TestCase;

/**
 * Verso della geometria salvata rispetto all'ordine dei membri della relazione (oc:8931).
 *
 * Punti di comodo, a circa 111 m l'uno dall'altro: A=[10,45], B=[10.001,45], C=[10.002,45].
 */
class HikingRouteDirectionServiceTest extends TestCase
{
    private const A = [10.0, 45.0];

    private const B = [10.001, 45.0];

    private const C = [10.002, 45.0];

    private HikingRouteDirectionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new HikingRouteDirectionService;
    }

    private function multi(array $parts): array
    {
        return ['type' => 'MultiLineString', 'coordinates' => $parts];
    }

    /** Riferimento di osmfeatures: due membri in ordine A→B→C, il secondo disegnato al contrario. */
    private function reference(): array
    {
        return $this->multi([[self::A, self::B], [self::C, self::B]]);
    }

    public function test_saved_line_running_from_last_to_first_member_is_reversed(): void
    {
        $this->assertTrue($this->service->isReversed($this->multi([[self::C, self::B, self::A]]), $this->reference()));
        $this->assertTrue($this->service->isReversed(['type' => 'LineString', 'coordinates' => [self::C, self::B, self::A]], $this->reference()));
    }

    public function test_saved_line_running_from_first_to_last_member_is_not_reversed(): void
    {
        $this->assertFalse($this->service->isReversed($this->multi([[self::A, self::B, self::C]]), $this->reference()));
    }

    public function test_ends_within_tolerance_are_recognised(): void
    {
        $nearC = [10.0022, 45.0, 1500]; // circa 15 m da C, con quota

        $this->assertTrue($this->service->isReversed($this->multi([[$nearC, self::B, [10.0, 45.0, 1400]]]), $this->reference()));
    }

    public function test_loop_is_not_decidable(): void
    {
        $loop = $this->multi([[self::A, self::B], [self::B, self::C], [self::C, self::A]]);

        $this->assertNull($this->service->isReversed($this->multi([[self::C, self::B, self::A]]), $loop));
    }

    public function test_missing_or_single_part_osmfeatures_geometry_is_not_decidable(): void
    {
        $saved = $this->multi([[self::C, self::B, self::A]]);

        $this->assertNull($this->service->isReversed($saved, null));
        $this->assertNull($this->service->isReversed($saved, []));
        $this->assertNull($this->service->isReversed($saved, $this->multi([[self::A, self::B, self::C]])));
    }

    public function test_saved_ends_far_from_reference_are_not_decidable(): void
    {
        $farAway = $this->multi([[[10.02, 45.01], [10.03, 45.01]]]);

        $this->assertNull($this->service->isReversed($farAway, $this->reference()));
    }

    public function test_multi_part_saved_geometry_is_not_decidable(): void
    {
        $this->assertNull($this->service->isReversed($this->multi([[self::C, self::B], [self::B, self::A]]), $this->reference()));
    }

    public function test_incoherent_parts_are_detected(): void
    {
        $this->assertTrue($this->service->hasIncoherentParts($this->multi([[self::B, self::A], [self::B, self::C]])));
        $this->assertFalse($this->service->hasIncoherentParts($this->multi([[self::A, self::B], [self::B, self::C]])));
        $this->assertFalse($this->service->hasIncoherentParts($this->multi([[self::B, self::A]])));
    }

    public function test_line_in_the_right_direction_is_not_reversed_when_ends_are_close(): void
    {
        // Partenza e arrivo a circa 60 m: ogni capo salvato è entro 50 m da entrambi.
        $start = [10.0, 45.0];
        $end = [10.00076, 45.0];
        $reference = $this->multi([[$start, [10.0004, 45.001]], [$end, [10.0004, 45.001]]]);
        $saved = $this->multi([[[10.00015, 45.0], [10.0004, 45.001], [10.00061, 45.0]]]);

        $this->assertFalse($this->service->isReversed($saved, $reference));
    }
}
