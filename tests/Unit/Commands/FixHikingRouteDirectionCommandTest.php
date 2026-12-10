<?php

namespace Tests\Unit\Commands;

use App\Models\HikingRoute;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use Wm\WmPackage\Jobs\Track\UpdateEcTrackAwsJob;
use Wm\WmPackage\Jobs\Track\UpdateEcTrackDemJob;

/**
 * Command osm2cai:fix-hiking-route-direction (oc:8931).
 *
 * Punti di comodo, a circa 111 m l'uno dall'altro: A=(10 45), B=(10.001 45), C=(10.002 45).
 * Il riferimento di osmfeatures ha due membri in ordine A→B→C, il secondo disegnato al contrario.
 */
class FixHikingRouteDirectionCommandTest extends TestCase
{
    use DatabaseTransactions;

    private const COMMAND = 'osm2cai:fix-hiking-route-direction';

    private const REVERSED_LINE = 'MULTILINESTRINGZ((10.002 45 0, 10.001 45 0, 10 45 0))';

    private const STRAIGHT_LINE = 'MULTILINESTRINGZ((10 45 0, 10.001 45 0, 10.002 45 0))';

    /** File di backup presenti prima del test: quelli creati dal test si cancellano alla fine. */
    private array $backupFilesBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Queue::fake();
        $this->backupFilesBefore = glob(storage_path('app/oc-8931/*.json')) ?: [];
    }

    protected function tearDown(): void
    {
        foreach (array_diff(glob(storage_path('app/oc-8931/*.json')) ?: [], $this->backupFilesBefore) as $file) {
            unlink($file);
        }
        parent::tearDown();
    }

    private function reference(array $parts = [[[10, 45], [10.001, 45]], [[10.002, 45], [10.001, 45]]]): array
    {
        return ['geometry' => ['type' => 'MultiLineString', 'coordinates' => $parts]];
    }

    private function createRoute(string $wkt, array $attributes = [], ?array $osmfeaturesData = null): HikingRoute
    {
        return HikingRoute::factory()->createQuietly(array_merge([
            'app_id' => HikingRoute::OSM2CAI_APP_ID,
            'osm2cai_status' => 4,
            'validation_date' => '2026-10-26',
            'properties' => ['manual_data' => ['ascent' => 1416, 'descent' => 606]],
            'osmfeatures_data' => $osmfeaturesData ?? $this->reference(),
            'geometry' => DB::raw("ST_GeomFromText('{$wkt}', 4326)"),
        ], $attributes));
    }

    private function startPoint(HikingRoute $route): string
    {
        return DB::selectOne(
            'SELECT ST_AsText(ST_Force2D(ST_StartPoint(ST_GeometryN(geometry::geometry, 1)))) AS p FROM hiking_routes WHERE id = ?',
            [$route->id]
        )->p;
    }

    public function test_reversed_geometry_is_flipped_and_data_chain_is_started(): void
    {
        $route = $this->createRoute(self::REVERSED_LINE);
        $before = $route->fresh();

        $this->artisan(self::COMMAND, ['--id' => [$route->id]])->assertSuccessful();

        $after = $route->fresh();
        $this->assertSame('POINT(10 45)', $this->startPoint($route));
        $this->assertSame($before->osm2cai_status, $after->osm2cai_status);
        $this->assertSame($before->validator_id, $after->validator_id);
        $this->assertEquals($before->validation_date, $after->validation_date);
        $this->assertSame($before->properties['manual_data'], $after->properties['manual_data']);
        Bus::assertDispatched(UpdateEcTrackDemJob::class);
    }

    public function test_dry_run_writes_nothing_and_lists_the_route(): void
    {
        $route = $this->createRoute(self::REVERSED_LINE);

        $this->artisan(self::COMMAND, ['--dry-run' => true, '--id' => [$route->id]])
            ->expectsOutputToContain((string) $route->id)
            ->assertSuccessful();

        $this->assertSame('POINT(10.002 45)', $this->startPoint($route));
        Bus::assertNothingDispatched();
    }

    public function test_second_run_finds_nothing_to_do(): void
    {
        $route = $this->createRoute(self::REVERSED_LINE);
        $this->artisan(self::COMMAND, ['--id' => [$route->id]])->assertSuccessful();

        $this->artisan(self::COMMAND, ['--id' => [$route->id]])
            ->expectsOutputToContain('Geometrie girate: 0')
            ->assertSuccessful();
        $this->assertSame('POINT(10 45)', $this->startPoint($route));
    }

    public function test_si_stages_are_never_touched(): void
    {
        $route = $this->createRoute(self::REVERSED_LINE, ['app_id' => 2]);

        $this->artisan(self::COMMAND, ['--id' => [$route->id]])->assertSuccessful();

        $this->assertSame('POINT(10.002 45)', $this->startPoint($route));
    }

    public function test_undecidable_route_is_reported_and_not_modified(): void
    {
        $loop = $this->reference([[[10, 45], [10.001, 45]], [[10.001, 45], [10.002, 45]], [[10.002, 45], [10, 45]]]);
        $route = $this->createRoute(self::REVERSED_LINE, [], $loop);

        $this->artisan(self::COMMAND, ['--id' => [$route->id]])
            ->expectsOutputToContain('Non decidibili: 1')
            ->assertSuccessful();

        $this->assertSame('POINT(10.002 45)', $this->startPoint($route));
    }

    public function test_recompute_dem_queues_dem_job_only_for_incoherent_routes_with_dem_data(): void
    {
        $incoherent = 'MULTILINESTRINGZ((10.001 45 0, 10 45 0), (10.001 45 0, 10.002 45 0))';
        $coherent = 'MULTILINESTRINGZ((10 45 0, 10.001 45 0), (10.001 45 0, 10.002 45 0))';
        $withDem = ['dem_data' => ['ascent' => 10, 'descent' => 20]];

        $target = $this->createRoute($incoherent, ['properties' => $withDem]);
        $withoutDem = $this->createRoute($incoherent, ['properties' => []]);
        $coherentRoute = $this->createRoute($coherent, ['properties' => $withDem]);
        $ids = [$target->id, $withoutDem->id, $coherentRoute->id];

        $this->artisan(self::COMMAND, ['--recompute-dem' => true, '--id' => $ids])->assertSuccessful();

        // Il ricalcolo salva in modo quieto: il WMFE va riallineato con UpdateEcTrackAwsJob.
        Bus::assertChained([UpdateEcTrackDemJob::class, UpdateEcTrackAwsJob::class]);
        Bus::assertDispatchedTimes(UpdateEcTrackDemJob::class, 1);
        Bus::assertDispatched(UpdateEcTrackDemJob::class, fn ($job) => (fn () => $this->ecTrack)->call($job)->id === $target->id);
        $this->assertSame('POINT(10.001 45)', $this->startPoint($target));
        $this->assertSame('POINT(10.001 45)', $this->startPoint($withoutDem));
        $this->assertSame('POINT(10 45)', $this->startPoint($coherentRoute));
    }

    public function test_limit_and_id_restrict_the_routes(): void
    {
        $first = $this->createRoute(self::REVERSED_LINE);
        $second = $this->createRoute(self::REVERSED_LINE);
        $other = $this->createRoute(self::REVERSED_LINE);

        $this->artisan(self::COMMAND, ['--id' => [$first->id, $second->id], '--limit' => 1])->assertSuccessful();

        $flipped = collect([$first, $second])->filter(fn ($route) => $this->startPoint($route) === 'POINT(10 45)');
        $this->assertCount(1, $flipped);
        $this->assertSame('POINT(10.002 45)', $this->startPoint($other));
    }

    /** Esegue il command e restituisce il percorso del file di backup stampato nell'output. */
    private function runAndGetBackupPath(array $ids, array $options = []): string
    {
        \Illuminate\Support\Facades\Artisan::call(self::COMMAND, array_merge(['--id' => $ids], $options));
        preg_match('/Backup dei valori precedenti: (\S+)/', \Illuminate\Support\Facades\Artisan::output(), $match);
        $this->assertNotEmpty($match, 'percorso del backup non trovato nell\'output');

        return $match[1];
    }

    private function ewkt(HikingRoute $route): string
    {
        return DB::selectOne('SELECT ST_AsEWKT(geometry) AS g FROM hiking_routes WHERE id = ?', [$route->id])->g;
    }

    public function test_backup_file_contains_previous_geometry_and_properties(): void
    {
        $route = $this->createRoute(self::REVERSED_LINE);
        $geometryBefore = $this->ewkt($route);
        $propertiesBefore = $route->fresh()->properties;

        $path = $this->runAndGetBackupPath([$route->id]);

        $entries = json_decode(file_get_contents($path), true);
        $this->assertCount(1, $entries);
        $this->assertSame($route->id, $entries[0]['id']);
        $this->assertSame($geometryBefore, $entries[0]['geometry']);
        $this->assertEquals($propertiesBefore, $entries[0]['properties']);
    }

    public function test_restore_puts_back_previous_values(): void
    {
        $route = $this->createRoute(self::REVERSED_LINE);
        $geometryBefore = $this->ewkt($route);
        $propertiesBefore = $route->fresh()->properties;
        $path = $this->runAndGetBackupPath([$route->id]);
        $this->assertNotSame($geometryBefore, $this->ewkt($route));

        $this->artisan(self::COMMAND, ['--restore' => $path])->assertSuccessful();

        $this->assertSame($geometryBefore, $this->ewkt($route));
        $this->assertEquals($propertiesBefore, $route->fresh()->properties);
    }

    public function test_restore_with_id_touches_only_that_route(): void
    {
        $first = $this->createRoute(self::REVERSED_LINE);
        $second = $this->createRoute(self::REVERSED_LINE);
        $path = $this->runAndGetBackupPath([$first->id, $second->id]);

        $this->artisan(self::COMMAND, ['--restore' => $path, '--id' => [$first->id]])->assertSuccessful();

        $this->assertSame('POINT(10.002 45)', $this->startPoint($first));
        $this->assertSame('POINT(10 45)', $this->startPoint($second));
    }

    public function test_dry_run_creates_no_backup_file(): void
    {
        $route = $this->createRoute(self::REVERSED_LINE);
        $before = glob(storage_path('app/oc-8931/*.json')) ?: [];

        $this->artisan(self::COMMAND, ['--dry-run' => true, '--id' => [$route->id]])->assertSuccessful();

        $this->assertSame($before, glob(storage_path('app/oc-8931/*.json')) ?: []);
    }

    /**
     * Simula la catena di wm-package che, in un lancio vero, il command fa girare subito dopo il
     * salvataggio: nuovo dem_data e valori vecchi ricopiati in manual_data, come updateManualData
     * sui percorsi SDA 4. Se $error è dato, la catena si interrompe con quell'errore dopo il DEM.
     */
    private function simulateDataChainOnFlip(?string $error = null): void
    {
        HikingRoute::updated(function (HikingRoute $route) use ($error) {
            if (! $route->wasChanged('geometry')) {
                return;
            }
            $properties = DB::table('hiking_routes')->where('id', $route->id)->value('properties');
            $properties = json_decode($properties, true);
            $properties['dem_data'] = ['ascent' => 458, 'descent' => 1271, 'ele_from' => 2192, 'ele_to' => 1379, 'distance' => 15];
            $properties['manual_data'] = ['ascent' => 1416, 'descent' => 606];
            DB::table('hiking_routes')->where('id', $route->id)->update(['properties' => json_encode($properties)]);
            if ($error !== null) {
                throw new \RuntimeException($error);
            }
        });
    }

    private function flippedRouteWithOldDemData(): HikingRoute
    {
        return $this->createRoute(self::REVERSED_LINE, ['properties' => [
            'dem_data' => ['ascent' => 1271, 'descent' => 458, 'ele_from' => 1379, 'ele_to' => 2192, 'distance' => 15],
            'ascent' => 1416, 'descent' => 606, 'ele_from' => 1379, 'ele_to' => 2192,
            'manual_data' => ['ascent' => 1416, 'descent' => 606],
        ]]);
    }

    public function test_flip_rewrites_top_level_dem_fields_from_new_dem_data_and_clears_manual_data(): void
    {
        $route = $this->flippedRouteWithOldDemData();
        $this->simulateDataChainOnFlip();
        $queueBefore = config('queue.default');

        $this->artisan(self::COMMAND, ['--id' => [$route->id]])
            ->expectsOutputToContain('Campi DEM riallineati: 1')
            ->assertSuccessful();

        $properties = $route->fresh()->properties;
        $this->assertSame(458, $properties['ascent']);
        $this->assertSame(1271, $properties['descent']);
        $this->assertSame(2192, $properties['ele_from']);
        $this->assertSame(1379, $properties['ele_to']);
        $this->assertSame(15, $properties['distance']);
        $this->assertNull($properties['manual_data']);
        $this->assertSame('POINT(10 45)', $this->startPoint($route));
        $this->assertSame($queueBefore, config('queue.default'));
        Bus::assertDispatched(UpdateEcTrackAwsJob::class);
    }

    public function test_flip_without_recomputed_dem_data_leaves_fields_and_reports_it(): void
    {
        $route = $this->flippedRouteWithOldDemData();
        $before = $route->fresh()->properties;

        $this->artisan(self::COMMAND, ['--id' => [$route->id]])
            ->expectsOutputToContain('Campi DEM riallineati: 0')
            ->expectsOutputToContain('dem_data non ricalcolato (id): '.$route->id)
            ->assertSuccessful();

        $after = $route->fresh()->properties;
        $this->assertSame($before['ascent'], $after['ascent']);
        $this->assertSame($before['manual_data'], $after['manual_data']);
    }

    public function test_chain_error_is_reported_and_fields_are_still_rewritten(): void
    {
        $route = $this->flippedRouteWithOldDemData();
        $other = $this->createRoute(self::REVERSED_LINE);
        $this->simulateDataChainOnFlip("elevation chart failed\nnode:internal/modules/esm/resolve:215");

        $this->artisan(self::COMMAND, ['--id' => [$route->id, $other->id]])
            ->expectsOutputToContain('elevation chart failed')
            ->doesntExpectOutputToContain('node:internal')
            ->expectsOutputToContain('Geometrie girate: 2')
            ->assertSuccessful();

        $this->assertSame(458, $route->fresh()->properties['ascent']);
        $this->assertSame('POINT(10 45)', $this->startPoint($other));
    }

    /**
     * Lancia il command in dry-run sul percorso e verifica se lo gira e se lo conta fra i non
     * decidibili.
     */
    private function assertDirectionOutcome(string $savedWkt, ?array $osmfeaturesData, int $flipped, int $undecidable): void
    {
        $route = $this->createRoute($savedWkt, [], $osmfeaturesData);

        $this->artisan(self::COMMAND, ['--dry-run' => true, '--id' => [$route->id]])
            ->expectsOutputToContain("Geometrie girate: {$flipped}")
            ->expectsOutputToContain("Non decidibili: {$undecidable}")
            ->assertSuccessful();
    }

    public function test_line_running_from_first_to_last_member_is_not_flipped(): void
    {
        $this->assertDirectionOutcome(self::STRAIGHT_LINE, null, 0, 0);
    }

    public function test_ends_within_tolerance_are_recognised(): void
    {
        // Partenza a circa 15 m da C, con quota.
        $this->assertDirectionOutcome('MULTILINESTRINGZ((10.0022 45 1500, 10.001 45 0, 10 45 1400))', null, 1, 0);
    }

    public function test_missing_osmfeatures_geometry_is_not_decidable(): void
    {
        $this->assertDirectionOutcome(self::REVERSED_LINE, ['properties' => []], 0, 1);
    }

    public function test_single_part_osmfeatures_geometry_is_not_decidable(): void
    {
        $this->assertDirectionOutcome(self::REVERSED_LINE, $this->reference([[[10, 45], [10.001, 45], [10.002, 45]]]), 0, 1);
    }

    public function test_saved_ends_far_from_reference_are_not_decidable(): void
    {
        $this->assertDirectionOutcome('MULTILINESTRINGZ((10.02 45.01 0, 10.03 45.01 0))', null, 0, 1);
    }

    public function test_multi_part_saved_geometry_is_not_flipped(): void
    {
        $this->assertDirectionOutcome('MULTILINESTRINGZ((10.002 45 0, 10.001 45 0), (10.001 45 0, 10 45 0))', null, 0, 0);
    }

    public function test_line_in_the_right_direction_is_not_flipped_when_ends_are_close(): void
    {
        // Partenza e arrivo a circa 60 m: ogni capo salvato è entro 50 m da entrambi.
        $reference = $this->reference([[[10.0, 45.0], [10.0004, 45.001]], [[10.00076, 45.0], [10.0004, 45.001]]]);

        $this->assertDirectionOutcome('MULTILINESTRINGZ((10.00015 45 0, 10.0004 45.001 0, 10.00061 45 0))', $reference, 0, 0);
    }
}
