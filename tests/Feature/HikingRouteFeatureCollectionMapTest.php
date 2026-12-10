<?php

namespace Tests\Feature;

use App\Models\HikingRoute;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * La linea rossa del rilievo nella mappa di un percorso compare solo se il rilievo esiste (oc:9028).
 */
class HikingRouteFeatureCollectionMapTest extends TestCase
{
    use DatabaseTransactions;

    private const ROUTE_WKT = '10 45 0, 10.01 45.01 0';

    private const SURVEY_WKT = '10 45 0, 10.005 45.008 0, 10.01 45.01 0';

    protected function setUp(): void
    {
        parent::setUp();

        config(['scout.driver' => null]);
        Bus::fake();
        Queue::fake();
    }

    private function createRoute(?string $surveyWkt): HikingRoute
    {
        return HikingRoute::factory()->createQuietly([
            'osm2cai_status' => 3,
            'geometry' => DB::raw("ST_GeomFromText('MULTILINESTRINGZ((".self::ROUTE_WKT."))', 4326)"),
            'geometry_raw_data' => $surveyWkt === null
                ? null
                : DB::raw("ST_GeomFromText('MULTILINESTRINGZ(($surveyWkt))', 4326)"),
        ])->fresh();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function surveyFeatures(HikingRoute $route): array
    {
        return array_values(array_filter(
            $route->getFeatureCollectionMap()['features'],
            fn ($feature) => ($feature['properties']['strokeColor'] ?? null) === 'red'
        ));
    }

    public function test_route_without_survey_has_no_survey_line(): void
    {
        $route = $this->createRoute(null);

        $this->assertSame([], $this->surveyFeatures($route));
    }

    public function test_route_with_survey_shows_the_survey_geometry(): void
    {
        $route = $this->createRoute(self::SURVEY_WKT);

        $features = $this->surveyFeatures($route);

        $this->assertCount(1, $features);
        $this->assertSame(
            [[[10, 45, 0], [10.005, 45.008, 0], [10.01, 45.01, 0]]],
            $features[0]['geometry']['coordinates']
        );
    }
}
