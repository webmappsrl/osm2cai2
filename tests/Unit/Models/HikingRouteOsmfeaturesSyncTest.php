<?php

namespace Tests\Unit\Models;

use App\Models\HikingRoute;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Wm\WmPackage\Jobs\Track\UpdateEcTrackAwsJob;
use Wm\WmOsmfeatures\Jobs\OsmfeaturesSyncJob;

class HikingRouteOsmfeaturesSyncTest extends TestCase
{
    use DatabaseTransactions;

    private const OSMFEATURES_ID = 'R8929001';

    private const NEW_WKT = 'MULTILINESTRING((10 10, 11 11))';

    protected function setUp(): void
    {
        parent::setUp();

        config(['scout.driver' => null]);
        Bus::fake();
        Queue::fake();
        Http::preventStrayRequests();

        if (! Schema::hasColumn('hiking_routes', 'osmfeatures_id')) {
            DB::statement('ALTER TABLE hiking_routes ADD COLUMN osmfeatures_id varchar(255)');
        }
        if (! Schema::hasColumn('hiking_routes', 'osmfeatures_data')) {
            DB::statement('ALTER TABLE hiking_routes ADD COLUMN osmfeatures_data jsonb');
        }
        if (! Schema::hasColumn('hiking_routes', 'osmfeatures_updated_at')) {
            DB::statement('ALTER TABLE hiking_routes ADD COLUMN osmfeatures_updated_at timestamp');
        }

        Redis::shouldReceive('sadd');
        Redis::shouldReceive('expire');
    }

    private function fakeApi(int $status): void
    {
        Http::fake([
            HikingRoute::getOsmfeaturesEndpoint().self::OSMFEATURES_ID => Http::response([
                'type' => 'Feature',
                'geometry' => [
                    'type' => 'MultiLineString',
                    'coordinates' => [[[10, 10], [11, 11]]],
                ],
                'properties' => [
                    'osm_id' => 8929001,
                    'osm2cai_status' => $status,
                    'updated_at' => null,
                ],
            ], 200),
        ]);
    }

    private function createRoute(array $attributes, string $wkt): HikingRoute
    {
        return HikingRoute::factory()->createQuietly($attributes + [
            'osmfeatures_id' => self::OSMFEATURES_ID,
            'osm2cai_status' => 2,
            'osmfeatures_data' => ['properties' => ['osm_id' => 8929001, 'old' => true]],
            'geometry' => DB::raw("ST_GeomFromText('MULTILINESTRINGZ(($wkt))', 4326)"),
            'geometry_raw_data' => DB::raw("ST_GeomFromText('MULTILINESTRINGZ(($wkt))', 4326)"),
        ]);
    }

    /**
     * Crea route padre e tappa con SDA 2, poi aggiorna il padre: la tappa viene letta per prima.
     *
     * @return array{0: HikingRoute, 1: HikingRoute}
     */
    private function createParentAndStage(): array
    {
        $parent = $this->createRoute(['app_id' => 1, 'name' => 'parent'], '1 1 0, 2 2 0');
        $child = $this->createRoute([
            'app_id' => 2,
            'name' => 'stage',
            'parent_hiking_route_id' => $parent->id,
            'properties' => ['marker' => 'stage'],
        ], '3 3 0, 4 4 0');
        DB::table('hiking_routes')->where('id', $parent->id)->update(['name' => 'touched']);

        $first = DB::selectOne('select id from hiking_routes where osmfeatures_id = ? limit 1', [self::OSMFEATURES_ID])->id;
        $this->assertSame($child->id, $first, 'precondizione: la tappa e\' la prima riga fisica');

        return [$parent, $child];
    }

    private function runSync(): void
    {
        (new OsmfeaturesSyncJob(self::OSMFEATURES_ID, HikingRoute::class))->handle();
    }

    private function geometryEquals(int $id, string $wkt): bool
    {
        return (bool) DB::selectOne(
            'select ST_Equals(ST_Force2D(geometry::geometry), ST_GeomFromText(?, 4326)) as eq from hiking_routes where id = ?',
            [$wkt, $id]
        )->eq;
    }

    public function test_sync_job_updates_route_without_parent(): void
    {
        [$parent] = $this->createParentAndStage();
        $this->fakeApi(3);

        $this->runSync();

        $parent = HikingRoute::find($parent->id);
        $this->assertTrue($this->geometryEquals($parent->id, self::NEW_WKT));
        $this->assertSame(8929001, $parent->osmfeatures_data['properties']['osm_id']);
        $this->assertArrayNotHasKey('old', $parent->osmfeatures_data['properties']);
        $this->assertSame(3, $parent->osm2cai_status);
    }

    public function test_sync_job_leaves_child_geometry_and_data_untouched(): void
    {
        [, $child] = $this->createParentAndStage();
        $before = DB::table('hiking_routes')->where('id', $child->id)
            ->selectRaw('ST_AsText(geometry) as geom, osmfeatures_data, properties')->first();
        $this->fakeApi(3);

        $this->runSync();

        $after = DB::table('hiking_routes')->where('id', $child->id)
            ->selectRaw('ST_AsText(geometry) as geom, osmfeatures_data, properties')->first();
        $this->assertEquals($before, $after);
    }

    public function test_sync_job_propagates_status_to_child(): void
    {
        [, $child] = $this->createParentAndStage();
        $this->fakeApi(3);

        $this->runSync();

        $this->assertSame(3, HikingRoute::find($child->id)->osm2cai_status);
        Bus::assertDispatched(UpdateEcTrackAwsJob::class, fn ($job) => $job->getEcTrack()->id === $child->id);
    }

    public function test_no_child_dispatch_when_status_unchanged(): void
    {
        [, $child] = $this->createParentAndStage();
        $this->fakeApi(2);

        $this->runSync();

        $this->assertSame(2, HikingRoute::find($child->id)->osm2cai_status);
        Bus::assertNotDispatched(UpdateEcTrackAwsJob::class, fn ($job) => $job->getEcTrack()->id === $child->id);
    }
}
