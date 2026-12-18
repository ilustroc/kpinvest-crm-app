<?php

namespace Tests\Feature;

use App\Exports\CnaExport;
use App\Models\Fondo;
use App\Services\Cartera\CosechaFondoResolver;
use App\Services\Cna\CnaNumberingService;
use App\Services\CnaReportService;
use Database\Seeders\CosechasFondosSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class CosechaFondoCatalogTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        (new CosechasFondosSeeder)->run();
        app(CosechaFondoResolver::class)->flushCache();
    }

    public function test_normalizes_and_resolves_funds_from_harvest_and_cna_number(): void
    {
        $resolver = app(CosechaFondoResolver::class);

        $this->assertSame('BBVA3', CosechaFondoResolver::normalizeCosecha("  bbva3\u{00A0} "));
        $this->assertSame('COMPARTAMOS_3', CosechaFondoResolver::normalizeCosecha(" compartamos_3\t"));
        $this->assertSame(Fondo::FONDO_I, $resolver->resolveByCosecha("  bbva3\u{00A0}")->codigo);
        $this->assertSame(Fondo::FONDO_II, $resolver->resolveByCosecha('confianza_5')->codigo);
        $this->assertSame(Fondo::KP_INVEST, $resolver->resolveByCosecha(' compartamos_3 ')->codigo);
        $this->assertSame(Fondo::FONDO_II, $resolver->resolveByCnaNumber('000125F2')->codigo);
        $this->assertSame(Fondo::FONDO_I, $resolver->resolveByCnaNumber('000125F')->codigo);
        $this->assertSame(Fondo::KP_INVEST, $resolver->resolveByCnaNumber('000125')->codigo);
    }

    public function test_unknown_harvest_uses_default_and_writes_structured_warning(): void
    {
        Log::shouldReceive('warning')
            ->once()
            ->with(
                'Cosecha no registrada en el catálogo de fondos; se aplicó el fondo predeterminado.',
                [
                    'cosecha_raw' => " nueva\u{00A0}cosecha ",
                    'cosecha_normalizada' => 'NUEVA COSECHA',
                ]
            );

        $fondo = app(CosechaFondoResolver::class)->resolveByCosecha(" nueva\u{00A0}cosecha ");

        $this->assertSame(Fondo::KP_INVEST, $fondo->codigo);
    }

    public function test_cna_correlatives_are_isolated_by_catalog_suffix(): void
    {
        DB::table('cna_solicitudes')->delete();
        $this->insertCna('000125F', 'DOC-F1', 'OP-F1');
        $this->insertCna('000009F2', 'DOC-F2', 'OP-F2');
        $this->insertCna('000777', 'DOC-KPI', 'OP-KPI');

        $numbering = app(CnaNumberingService::class);

        $this->assertSame('000126F', $numbering->nextCartaForSerie('F', 'F')['nro']);
        $this->assertSame('000010F2', $numbering->nextCartaForSerie('F2', 'F2')['nro']);
        $this->assertSame('000778', $numbering->nextCartaForSerie('KPI', '')['nro']);
    }

    public function test_cna_report_and_excel_export_keep_the_three_funds_separate(): void
    {
        $operation = 'OP-'.Str::upper(Str::random(10));
        $document = 'DOC'.Str::upper(Str::random(10));
        DB::table('clientes_cuentas')->insert([
            'numdoc' => $document,
            'cuenta' => 'CTA-'.$operation,
            'nombre' => 'Cliente catálogo fondos',
            'operacion' => $operation,
            'entidad' => 'BBVA',
            'producto' => 'CONSUMO',
            'cosecha' => 'BBVA3',
            'deuda_capital' => 100,
            'deuda_total' => 120,
        ]);

        $ids = collect([
            ['000201F', 'FONDO ACREENCIA AREQUIPA'],
            ['000202F2', 'ACREENCIA II'],
            ['000203', 'KP INVEST SAC'],
        ])->map(function (array $item) use ($document, $operation): array {
            $id = $this->insertCna($item[0], $document, $operation);

            return [$id, $item[1]];
        });

        $query = app(CnaReportService::class)
            ->getFilteredQuery([])
            ->whereIn('cna.id', $ids->pluck(0));
        $rows = (clone $query)->get()->keyBy('cna_nro');

        foreach ($ids as [$id, $legalName]) {
            $number = DB::table('cna_solicitudes')->where('id', $id)->value('nro_carta');
            $this->assertSame($legalName, $rows[$number]->fondo_inv);
        }

        $path = (new CnaExport(clone $query))->export();

        try {
            $sheet = IOFactory::load($path)->getActiveSheet();
            $exportedFunds = collect($sheet->rangeToArray('G2:G4'))
                ->flatten()
                ->sort()
                ->values()
                ->all();

            $this->assertSame([
                'ACREENCIA II',
                'FONDO ACREENCIA AREQUIPA',
                'KP INVEST SAC',
            ], $exportedFunds);
        } finally {
            @unlink($path);
        }
    }

    public function test_read_only_audit_command_reports_unclassified_harvests_and_strict_exit_code(): void
    {
        $base = Str::upper(Str::random(8));
        DB::table('clientes_cuentas')->insert([
            [
                'numdoc' => "{$base}1",
                'operacion' => "{$base}OP1",
                'cosecha' => 'BBVA3',
            ],
            [
                'numdoc' => "{$base}2",
                'operacion' => "{$base}OP2",
                'cosecha' => " nueva\u{00A0}cosecha ",
            ],
        ]);

        $this->artisan('cartera:auditar-cosechas-fondos')
            ->expectsOutputToContain('Cosechas NO CLASIFICADAS')
            ->assertExitCode(0);

        $this->artisan('cartera:auditar-cosechas-fondos', ['--strict' => true])
            ->expectsOutputToContain('NUEVA COSECHA')
            ->assertExitCode(1);
    }

    private function insertCna(string $number, string $document, string $operation): int
    {
        return (int) DB::table('cna_solicitudes')->insertGetId([
            'correlativo' => (int) substr($number, 0, 6),
            'nro_carta' => $number,
            'fecha_pago_realizado' => now()->toDateString(),
            'monto_pagado' => 100,
            'numdoc' => $document,
            'titular' => 'Cliente catálogo fondos',
            'producto' => 'CONSUMO',
            'operaciones' => json_encode([$operation], JSON_THROW_ON_ERROR),
            'workflow_estado' => 'aprobada',
            'aprobado_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
