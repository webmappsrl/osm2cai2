<?php

namespace Tests\Unit\Models;

use App\Models\HikingRoute;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class HikingRouteOsmfeaturesLookupTest extends TestCase
{
    use DatabaseTransactions;

    private const OSMFEATURES_ID = 'R8929001';

    protected function setUp(): void
    {
        parent::setUp();

        config(['scout.driver' => null]);
        Bus::fake();
        Queue::fake();

        if (! Schema::hasColumn('hiking_routes', 'osmfeatures_id')) {
            DB::statement('ALTER TABLE hiking_routes ADD COLUMN osmfeatures_id varchar(255)');
        }
        if (! Schema::hasColumn('hiking_routes', 'osmfeatures_data')) {
            DB::statement('ALTER TABLE hiking_routes ADD COLUMN osmfeatures_data jsonb');
        }
        if (! Schema::hasColumn('hiking_routes', 'osmfeatures_updated_at')) {
            DB::statement('ALTER TABLE hiking_routes ADD COLUMN osmfeatures_updated_at timestamp');
        }
    }

    private function createRoute(array $attributes, string $wkt): HikingRoute
    {
        return HikingRoute::factory()->createQuietly($attributes + [
            'osmfeatures_id' => self::OSMFEATURES_ID,
            'geometry' => DB::raw("ST_GeomFromText('MULTILINESTRINGZ(($wkt))', 4326)"),
            'geometry_raw_data' => DB::raw("ST_GeomFromText('MULTILINESTRINGZ(($wkt))', 4326)"),
        ]);
    }

    private function touchRow(HikingRoute $route): void
    {
        DB::table('hiking_routes')->where('id', $route->id)->update(['name' => 'touched '.$route->id]);
    }

    private function firstPhysicalId(): int
    {
        return DB::selectOne('select id from hiking_routes where osmfeatures_id = ? limit 1', [self::OSMFEATURES_ID])->id;
    }

    /**
     * Crea route padre e tappa, poi aggiorna il padre: la tappa viene letta per prima.
     *
     * @return array{0: HikingRoute, 1: HikingRoute}
     */
    private function createParentAndStage(): array
    {
        $parent = $this->createRoute(['app_id' => 1, 'name' => 'parent'], '1 1 0, 2 2 0');
        $child = $this->createRoute(['app_id' => 2, 'name' => 'stage', 'parent_hiking_route_id' => $parent->id], '3 3 0, 4 4 0');
        $this->touchRow($parent);

        $this->assertSame($child->id, $this->firstPhysicalId(), 'precondizione: la tappa e\' la prima riga fisica');

        return [$parent, $child];
    }

    public function test_first_by_osmfeatures_id_returns_route_without_parent(): void
    {
        [$parent] = $this->createParentAndStage();

        $this->assertSame($parent->id, HikingRoute::where('osmfeatures_id', self::OSMFEATURES_ID)->first()->id);
    }

    public function test_update_or_create_by_osmfeatures_id_writes_route_without_parent(): void
    {
        [$parent, $child] = $this->createParentAndStage();

        HikingRoute::updateOrCreate(['osmfeatures_id' => self::OSMFEATURES_ID], ['name' => 'updated']);

        $this->assertSame('updated', HikingRoute::find($parent->id)->name);
        $this->assertSame('stage', HikingRoute::find($child->id)->name);
        $this->assertSame(2, DB::table('hiking_routes')->where('osmfeatures_id', self::OSMFEATURES_ID)->count());
    }

    public function test_first_prefers_lowest_id_among_rows_without_parent(): void
    {
        $low = $this->createRoute(['app_id' => 1, 'name' => 'low'], '1 1 0, 2 2 0');
        $high = $this->createRoute(['app_id' => 1, 'name' => 'high'], '3 3 0, 4 4 0');
        $this->touchRow($low);

        $this->assertSame($high->id, $this->firstPhysicalId(), 'precondizione: id piu\' alto letto per primo');

        $this->assertSame($low->id, HikingRoute::where('osmfeatures_id', self::OSMFEATURES_ID)->first()->id);
    }

    public function test_single_row_is_returned_unchanged(): void
    {
        $only = $this->createRoute(['app_id' => 2, 'name' => 'only'], '1 1 0, 2 2 0');

        $this->assertSame($only->id, HikingRoute::where('osmfeatures_id', self::OSMFEATURES_ID)->first()->id);
    }

    public function test_qualified_column_is_recognized(): void
    {
        [$parent] = $this->createParentAndStage();

        $this->assertSame($parent->id, HikingRoute::where('hiking_routes.osmfeatures_id', self::OSMFEATURES_ID)->first()->id);
    }

    public function test_explicit_order_is_kept(): void
    {
        [, $child] = $this->createParentAndStage();

        $found = HikingRoute::where('osmfeatures_id', self::OSMFEATURES_ID)->orderBy('parent_hiking_route_id')->first();

        $this->assertSame($child->id, $found->id);
    }

    public function test_non_equality_lookup_is_not_reordered(): void
    {
        $this->createParentAndStage();

        DB::enableQueryLog();
        HikingRoute::where('osmfeatures_id', 'ilike', 'R8929%')->first();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertStringNotContainsString('parent_hiking_route_id', end($queries)['query']);
    }

    public function test_get_returns_all_rows(): void
    {
        $this->createParentAndStage();

        DB::enableQueryLog();
        $rows = HikingRoute::where('osmfeatures_id', self::OSMFEATURES_ID)->get();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(2, $rows);
        $this->assertStringNotContainsString('parent_hiking_route_id', end($queries)['query']);
    }
}
