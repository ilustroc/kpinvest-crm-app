<?php

namespace Tests\Unit;

use App\Services\Cdc\CaptureV3Schema;
use Database\Seeders\CosechasFondosSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CosechasFondosMigrationTest extends TestCase
{
    public function test_catalog_tables_remain_outside_the_cdc_v3_contract(): void
    {
        $tables = (new CaptureV3Schema)->manifest['tables'];

        $this->assertArrayNotHasKey('fondos', $tables);
        $this->assertArrayNotHasKey('cosechas_fondos', $tables);
    }

    public function test_migration_up_down_and_seeder_idempotence(): void
    {
        $originalConnection = config('database.default');
        config([
            'database.default' => 'catalog_migration_test',
            'database.connections.catalog_migration_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge('catalog_migration_test');

        $migration = require database_path('migrations/2026_12_16_000001_create_fondos_catalog_tables.php');

        try {
            $migration->up();

            $this->assertTrue(Schema::hasTable('fondos'));
            $this->assertTrue(Schema::hasTable('cosechas_fondos'));
            $this->assertSame(3, DB::table('fondos')->count());
            $this->assertSame(30, DB::table('cosechas_fondos')->count());
            $this->assertTrue(DB::table('cosechas_fondos')->where('cosecha', 'COMPARTAMOS_3')->exists());

            (new CosechasFondosSeeder)->run();
            (new CosechasFondosSeeder)->run();

            $this->assertSame(3, DB::table('fondos')->count());
            $this->assertSame(30, DB::table('cosechas_fondos')->count());

            $migration->down();

            $this->assertFalse(Schema::hasTable('cosechas_fondos'));
            $this->assertFalse(Schema::hasTable('fondos'));
        } finally {
            DB::purge('catalog_migration_test');
            config(['database.default' => $originalConnection]);
            DB::purge($originalConnection);
        }
    }
}
