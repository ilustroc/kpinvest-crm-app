<?php

namespace Tests\Feature;

use App\Exports\PaymentExport;
use App\Imports\PagosImport;
use App\Models\Pago;
use App\Models\PagoLote;
use App\Models\User;
use App\Services\Dashboard\DashboardStatsService;
use App\Services\Panel\PanelDashboardService;
use App\Services\PaymentReportService;
use App\Support\GestorNormalizer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class GestorNormalizationRecaudoTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'mysql']);
        Cache::flush();
    }

    /**
     * Inserta el caso sintético de 39 pagos / S/ 54,175.00 con 3 filas U+00A0 en diciembre.
     */
    private function seedSyntheticLupeScenario(string $entidad = 'ENTIDAD SINTETICA A'): void
    {
        $normalName = 'LUPE BASURTO';
        $nbspName = "LUPE\u{00A0}BASURTO";
        $rows = [];
        $seq = 1;

        // Octubre 2026: 16 pagos normales = 22,950.00
        for ($i = 1; $i <= 16; $i++) {
            $rows[] = [
                'numdoc' => str_pad((string) $seq, 8, '0', STR_PAD_LEFT),
                'operacion' => 'OP-SYN-'.$seq++,
                'entidad' => $entidad,
                'nombre_cliente' => 'CLIENTE SINTETICO OCT '.$i,
                'monto_pagado' => $i === 16 ? 1950.00 : 1400.00,
                'fecha' => sprintf('2026-10-%02d', min($i, 28)),
                'gestor' => $normalName,
                'cosecha' => '2026-10',
                'cuenta_recaudo' => 'CTA-SYN',
            ];
        }

        // Noviembre 2026: 15 pagos normales = 25,900.00
        for ($i = 1; $i <= 15; $i++) {
            $rows[] = [
                'numdoc' => str_pad((string) $seq, 8, '0', STR_PAD_LEFT),
                'operacion' => 'OP-SYN-'.$seq++,
                'entidad' => $entidad,
                'nombre_cliente' => 'CLIENTE SINTETICO NOV '.$i,
                'monto_pagado' => $i === 15 ? 2100.00 : 1700.00,
                'fecha' => sprintf('2026-11-%02d', min($i, 28)),
                'gestor' => $normalName,
                'cosecha' => '2026-11',
                'cuenta_recaudo' => 'CTA-SYN',
            ];
        }

        // Diciembre 2026: 3 pagos con U+00A0 (1000 + 1000 + 1300 = 3,300.00) insertados primero
        foreach ([['2026-12-01', 1000.00], ['2026-12-03', 1000.00], ['2026-12-04', 1300.00]] as $idx => [$fecha, $monto]) {
            $rows[] = [
                'numdoc' => str_pad((string) $seq, 8, '0', STR_PAD_LEFT),
                'operacion' => 'OP-SYN-'.$seq++,
                'entidad' => $entidad,
                'nombre_cliente' => 'CLIENTE SINTETICO DIC NBSP '.($idx + 1),
                'monto_pagado' => $monto,
                'fecha' => $fecha,
                'gestor' => $nbspName,
                'cosecha' => '2026-12',
                'cuenta_recaudo' => 'CTA-SYN',
            ];
        }

        // Diciembre 2026: 5 pagos normales = 2,025.00
        for ($i = 1; $i <= 5; $i++) {
            $rows[] = [
                'numdoc' => str_pad((string) $seq, 8, '0', STR_PAD_LEFT),
                'operacion' => 'OP-SYN-'.$seq++,
                'entidad' => $entidad,
                'nombre_cliente' => 'CLIENTE SINTETICO DIC NORM '.$i,
                'monto_pagado' => 405.00,
                'fecha' => sprintf('2026-12-%02d', 5 + $i),
                'gestor' => $normalName,
                'cosecha' => '2026-12',
                'cuenta_recaudo' => 'CTA-SYN',
            ];
        }

        // Inserción directa vía Query Builder (simula datos históricos previos al mutador)
        DB::table('pagos')->insert($rows);
    }

    public function test_dashboard_comparativo_top_consolidates_u00a0_variants_correctly(): void
    {
        $admin = User::factory()->create([
            'name' => 'Admin Sintetico',
            'role' => 'administrador',
            'active' => 1,
        ]);

        $this->seedSyntheticLupeScenario('ENTIDAD SINTETICA A');

        $count = DB::table('pagos')->where('entidad', 'ENTIDAD SINTETICA A')->count();
        $sum = (float) DB::table('pagos')->where('entidad', 'ENTIDAD SINTETICA A')->sum('monto_pagado');
        $this->assertSame(39, $count);
        $this->assertSame(54175.0, round($sum, 2));

        $request = Request::create('/dashboard', 'GET', [
            'mes' => '2026-12',
            'entidad' => 'ENTIDAD SINTETICA A',
        ]);

        $data = app(DashboardStatsService::class)->build($request, $admin);
        $asesores = collect($data['comparativoAsesores']);

        $this->assertCount(1, $asesores, 'No debe dividir al mismo asesor en dos filas por U+00A0');

        $row = $asesores->first();
        $this->assertSame('LUPE BASURTO', $row['nombre']);
        $this->assertSame('4C555045204241535552544F', GestorNormalizer::toHex($row['nombre']));
        $this->assertSame(22950.0, round($row['m2'], 2));
        $this->assertSame(25900.0, round($row['m1'], 2));
        $this->assertSame(5325.0, round($row['m0'], 2));
        $this->assertSame(54175.0, round($row['total'], 2));

        // Selector de asesores no debe duplicar ni exponer U+00A0
        $selectAsesores = collect($data['asesores'])->filter(fn ($v) => stripos($v, 'LUPE') !== false)->values();
        $this->assertCount(1, $selectAsesores);
        $this->assertSame('LUPE BASURTO', $selectAsesores->first());
    }

    public function test_entity_grouping_is_not_altered_by_gestor_normalization(): void
    {
        $admin = User::factory()->create([
            'name' => 'Admin Entidades',
            'role' => 'administrador',
            'active' => 1,
        ]);

        DB::table('pagos')->insert([
            [
                'numdoc' => '90000001',
                'operacion' => 'OP-ENT-1',
                'entidad' => 'BANCO   ALPHA',
                'nombre_cliente' => 'CLIENTE ENT 1',
                'monto_pagado' => 1500.00,
                'fecha' => '2026-12-05',
                'gestor' => 'GESTOR ENT TEST',
                'cosecha' => '2026-12',
                'cuenta_recaudo' => 'CTA-ENT',
            ],
            [
                'numdoc' => '90000002',
                'operacion' => 'OP-ENT-2',
                'entidad' => 'BANCO BETA',
                'nombre_cliente' => 'CLIENTE ENT 2',
                'monto_pagado' => 2500.00,
                'fecha' => '2026-12-06',
                'gestor' => 'GESTOR ENT TEST',
                'cosecha' => '2026-12',
                'cuenta_recaudo' => 'CTA-ENT',
            ],
        ]);

        $request = Request::create('/dashboard', 'GET', [
            'mes' => '2026-12',
            'asesor' => 'GESTOR ENT TEST',
        ]);

        $data = app(DashboardStatsService::class)->build($request, $admin);
        $entidades = collect($data['comparativoEntidades'])->keyBy('nombre');

        $this->assertTrue($entidades->has('BANCO   ALPHA'), 'No debe alterar espacios internos en nombres de entidad');
        $this->assertTrue($entidades->has('BANCO BETA'));
        $this->assertSame(1500.0, round($entidades['BANCO   ALPHA']['m0'], 2));
        $this->assertSame(2500.0, round($entidades['BANCO BETA']['m0'], 2));
    }

    public function test_pagos_import_and_eloquent_mutator_normalize_gestor_without_altering_other_fields(): void
    {
        $admin = User::factory()->create([
            'name' => 'Admin Import',
            'role' => 'administrador',
            'active' => 1,
        ]);

        $lote = PagoLote::create([
            'archivo' => 'test_import_u00a0.csv',
            'usuario_id' => $admin->id,
            'total_registros' => 0,
        ]);

        $csvPath = tempnam(sys_get_temp_dir(), 'pagos_u00a0_');
        $csvContent = implode("\n", [
            'Fecha,DNI,Nombre,Operacion,Monto,Agente,Cosecha,Cuenta_Recaudo,Entidad Financiera',
            "01/12/2026,12345678,CLIENTE PRUEBA 1,OP-IMP-001,1000.00,\"LUPE\u{00A0}BASURTO\",2026-12,CTA-01,ENTIDAD IMP",
            "03/12/2026,87654321,CLIENTE PRUEBA 2,OP-IMP-002,1300.50,\"  CECILIA\u{00A0}\tCASTAÑEDA  \",2026-12,CTA-02,ENTIDAD IMP",
        ]);
        file_put_contents($csvPath, "\xEF\xBB\xBF".$csvContent);

        try {
            [$ok, $skip, $errors] = (new PagosImport)->execute($csvPath, $lote->id);
        } finally {
            @unlink($csvPath);
        }

        $this->assertSame(2, $ok);
        $this->assertSame(0, $skip);
        $this->assertEmpty($errors);

        $p1 = Pago::where('operacion', 'OP-IMP-001')->firstOrFail();
        $this->assertSame('LUPE BASURTO', $p1->gestor);
        $this->assertSame('4C555045204241535552544F', GestorNormalizer::toHex($p1->gestor));
        $this->assertSame('12345678', $p1->numdoc);
        $this->assertSame('CLIENTE PRUEBA 1', $p1->nombre_cliente);
        $this->assertSame('1000.00', (string) $p1->monto_pagado);
        $this->assertSame('2026-12-01', $p1->fecha->toDateString());
        $this->assertSame($lote->id, $p1->lote_id);
        $this->assertSame('2026-12', $p1->cosecha);
        $this->assertSame('CTA-01', $p1->cuenta_recaudo);
        $this->assertSame('ENTIDAD IMP', $p1->entidad);

        $p2 = Pago::where('operacion', 'OP-IMP-002')->firstOrFail();
        $this->assertSame('CECILIA CASTAÑEDA', $p2->gestor);

        // Mutador Eloquent directo en Pago::create
        $direct = Pago::create([
            'lote_id' => $lote->id,
            'numdoc' => '11223344',
            'operacion' => 'OP-IMP-003',
            'entidad' => 'ENTIDAD IMP',
            'nombre_cliente' => 'CLIENTE PRUEBA 3',
            'monto_pagado' => 500.00,
            'fecha' => '2026-12-04',
            'gestor' => "  Escall\u{00A0}Perú  ",
            'cosecha' => '2026-12',
            'cuenta_recaudo' => 'CTA-03',
        ]);

        $this->assertSame('Escall Perú', $direct->fresh()->gestor);
    }

    public function test_payment_report_filters_facets_and_excel_export_are_consistent(): void
    {
        $this->seedSyntheticLupeScenario('ENTIDAD REPORTE SYN');

        $service = app(PaymentReportService::class);
        $filters = [
            'from' => '2026-12-01',
            'to' => '2026-12-31',
            'gestor' => ["LUPE\u{00A0}BASURTO"],
            'entidad' => ['ENTIDAD REPORTE SYN'],
        ];

        $query = $service->getFilteredQuery($filters);
        $this->assertSame(8, (clone $query)->count());
        $this->assertSame(5325.0, round((float) (clone $query)->sum('monto_pagado'), 2));

        // Facets no deben duplicar al gestor ni mostrar U+00A0
        $facets = $service->getFacets([
            'from' => '2026-12-01',
            'to' => '2026-12-31',
            'entidad' => ['ENTIDAD REPORTE SYN'],
        ]);
        $this->assertSame(['LUPE BASURTO'], $facets['gestores']);

        // Exportación Excel debe contener los 8 pagos con gestor normalizado sin U+00A0
        $xlsxPath = (new PaymentExport($query))->export();
        try {
            $spreadsheet = IOFactory::load($xlsxPath);
            $rows = $spreadsheet->getActiveSheet()->toArray();
            $this->assertCount(9, $rows); // 1 encabezado + 8 registros
            for ($i = 1; $i < count($rows); $i++) {
                $this->assertSame('LUPE BASURTO', $rows[$i][5]);
                $this->assertSame('4C555045204241535552544F', GestorNormalizer::toHex($rows[$i][5]));
            }
        } finally {
            @unlink($xlsxPath);
        }
    }

    public function test_panel_dashboard_and_dashboard_stats_preserve_asesor_isolation(): void
    {
        $lupe = User::factory()->create([
            'name' => 'LUPE BASURTO',
            'role' => 'asesor',
            'active' => 1,
        ]);

        $otroAsesor = User::factory()->create([
            'name' => 'OTRO ASESOR SINTETICO',
            'role' => 'asesor',
            'active' => 1,
        ]);

        $this->seedSyntheticLupeScenario('ENTIDAD ISOLATION SYN');

        // Insertar pago de otro asesor en diciembre
        DB::table('pagos')->insert([
            'numdoc' => '77777777',
            'operacion' => 'OP-OTRO-1',
            'entidad' => 'ENTIDAD ISOLATION SYN',
            'nombre_cliente' => 'CLIENTE OTRO ASESOR',
            'monto_pagado' => 9999.00,
            'fecha' => '2026-12-04',
            'gestor' => 'OTRO ASESOR SINTETICO',
            'cosecha' => '2026-12',
            'cuenta_recaudo' => 'CTA-OTRO',
        ]);

        // Panel individual de LUPE para diciembre 2026: solo sus S/ 5,325.00 (no los 9,999 del otro asesor)
        $panelService = app(PanelDashboardService::class);
        $panelLupe = $panelService->build($lupe, '2026-12');
        $this->assertSame(5325.0, round((float) $panelLupe['sumMes'], 2));

        $panelOtro = $panelService->build($otroAsesor, '2026-12');
        $this->assertSame(9999.0, round((float) $panelOtro['sumMes'], 2));

        // DashboardStatsService como asesor LUPE intentando filtrar otro asesor -> sigue aislado a LUPE
        $req = Request::create('/dashboard', 'GET', [
            'mes' => '2026-12',
            'entidad' => 'ENTIDAD ISOLATION SYN',
            'asesor' => 'OTRO ASESOR SINTETICO',
        ]);
        $dashLupe = app(DashboardStatsService::class)->build($req, $lupe);
        $this->assertSame(8, $dashLupe['k']['pagos_num']);
        $this->assertSame(5325.0, round($dashLupe['k']['pagos_monto'], 2));
        $this->assertSame([], $dashLupe['comparativoAsesores']);
    }

    public function test_regularization_command_dry_run_apply_idempotency_and_collision_detection(): void
    {
        $this->seedSyntheticLupeScenario('ENTIDAD CMD SYN');

        // Crear colisión sintética de usuarios para comprobar detección y bloqueo en --apply
        $col1 = User::factory()->create(['name' => 'COLISION TEST', 'role' => 'asesor', 'active' => 1]);
        $col2 = User::factory()->create(['name' => "COLISION\u{00A0}TEST", 'role' => 'asesor', 'active' => 1]);

        $beforeCount = DB::table('pagos')->count();
        $beforeSum = round((float) DB::table('pagos')->sum('monto_pagado'), 2);

        // 1. Modo simulación (sin --apply): no modifica registros y reporta colisión
        $exitDry = Artisan::call('pagos:normalizar-gestores');
        $outDry = Artisan::output();
        $this->assertSame(0, $exitDry);
        $this->assertStringContainsString('Modo SIMULACIÓN', $outDry);
        $this->assertStringContainsString('4C555045C2A04241535552544F', $outDry);
        $this->assertStringContainsString('Posibles colisiones detectadas', $outDry);

        // 1b. Modo aplicación con colisión activa: debe abortar sin modificar BD
        $exitBlocked = Artisan::call('pagos:normalizar-gestores', ['--apply' => true]);
        $outBlocked = Artisan::output();
        $this->assertSame(1, $exitBlocked);
        $this->assertStringContainsString('Operación abortada', $outBlocked);

        $u00a0AfterDry = DB::table('pagos')
            ->where('entidad', 'ENTIDAD CMD SYN')
            ->whereRaw("HEX(gestor) = '4C555045C2A04241535552544F'")
            ->count();
        $this->assertSame(3, $u00a0AfterDry, 'Ni la simulación ni un apply bloqueado por colisión deben escribir en BD');

        // Retirar colisión sintética para validar aplicación limpia
        DB::table('users')->whereIn('id', [$col1->id, $col2->id])->delete();

        // 2. Modo aplicación (--apply): actualiza solo los 3 registros U+00A0 y mantiene totales invariantes
        $exitApply = Artisan::call('pagos:normalizar-gestores', ['--apply' => true]);
        $outApply = Artisan::output();
        $this->assertSame(0, $exitApply);
        $this->assertStringContainsString('Regularización completada', $outApply);

        $u00a0AfterApply = DB::table('pagos')
            ->where('entidad', 'ENTIDAD CMD SYN')
            ->whereRaw("HEX(gestor) = '4C555045C2A04241535552544F'")
            ->count();
        $this->assertSame(0, $u00a0AfterApply);

        $this->assertSame($beforeCount, DB::table('pagos')->count());
        $this->assertSame($beforeSum, round((float) DB::table('pagos')->sum('monto_pagado'), 2));

        // 3. Idempotencia: segunda ejecución con --apply no modifica nada
        $exitSecond = Artisan::call('pagos:normalizar-gestores', ['--apply' => true]);
        $outSecond = Artisan::output();
        $this->assertSame(0, $exitSecond);
        $this->assertStringContainsString('idempotente', $outSecond);
    }

    public function test_asesor_with_empty_or_unicode_whitespace_name_fails_closed(): void
    {
        $this->seedSyntheticLupeScenario('ENTIDAD FAILCLOSED SYN');

        $invalidNames = ['', '   ', "\u{00A0}", "\u{FEFF}\t\u{00A0} "];
        $dashService = app(DashboardStatsService::class);
        $panelService = app(PanelDashboardService::class);

        foreach ($invalidNames as $idx => $badName) {
            $asesor = User::factory()->create([
                'name' => $badName,
                'role' => 'asesor',
                'active' => 1,
            ]);

            $req = Request::create('/dashboard', 'GET', [
                'mes' => '2026-12',
                'entidad' => 'ENTIDAD FAILCLOSED SYN',
            ]);

            $dash = $dashService->build($req, $asesor);
            $this->assertSame(0, $dash['k']['pagos_num'], "Fail-closed falló en DashboardStatsService (caso {$idx})");
            $this->assertSame(0.0, round($dash['k']['pagos_monto'], 2));
            $this->assertCount(0, $dash['cosechas']);
            $this->assertCount(0, $dash['entidades']);

            $panel = $panelService->build($asesor, '2026-12');
            $this->assertSame(0.0, round((float) $panel['sumMes'], 2), "Fail-closed falló en PanelDashboardService (caso {$idx})");
            $this->assertSame(0.0, round((float) $panel['kpiPagosHoy'], 2));
        }
    }

    public function test_asesor_user_name_collisions_do_not_widen_visibility(): void
    {
        // Par 1: colisión por espacio doble ("ASESOR PRUEBA" vs "ASESOR  PRUEBA")
        $userSingle = User::factory()->create(['name' => 'ASESOR PRUEBA', 'role' => 'asesor', 'active' => 1]);
        $userDouble = User::factory()->create(['name' => 'ASESOR  PRUEBA', 'role' => 'asesor', 'active' => 1]);

        // Par 2: colisión por acento bajo utf8mb4_unicode_ci ("JOSE PEREZ" vs "JOSÉ PEREZ")
        $userPlain = User::factory()->create(['name' => 'JOSE PEREZ', 'role' => 'asesor', 'active' => 1]);
        $userAccent = User::factory()->create(['name' => 'JOSÉ PEREZ', 'role' => 'asesor', 'active' => 1]);

        DB::table('pagos')->insert([
            [
                'numdoc' => '80000001',
                'operacion' => 'OP-COL-1',
                'entidad' => 'ENTIDAD COLISION SYN',
                'nombre_cliente' => 'CLI COL 1',
                'monto_pagado' => 111.00,
                'fecha' => '2026-12-05',
                'gestor' => 'ASESOR PRUEBA',
                'cosecha' => '2026-12',
                'cuenta_recaudo' => 'CTA-COL',
            ],
            [
                'numdoc' => '80000002',
                'operacion' => 'OP-COL-2',
                'entidad' => 'ENTIDAD COLISION SYN',
                'nombre_cliente' => 'CLI COL 2',
                'monto_pagado' => 222.00,
                'fecha' => '2026-12-05',
                'gestor' => 'ASESOR  PRUEBA',
                'cosecha' => '2026-12',
                'cuenta_recaudo' => 'CTA-COL',
            ],
            [
                'numdoc' => '80000003',
                'operacion' => 'OP-COL-3',
                'entidad' => 'ENTIDAD COLISION SYN',
                'nombre_cliente' => 'CLI COL 3',
                'monto_pagado' => 333.00,
                'fecha' => '2026-12-05',
                'gestor' => 'JOSE PEREZ',
                'cosecha' => '2026-12',
                'cuenta_recaudo' => 'CTA-COL',
            ],
            [
                'numdoc' => '80000004',
                'operacion' => 'OP-COL-4',
                'entidad' => 'ENTIDAD COLISION SYN',
                'nombre_cliente' => 'CLI COL 4',
                'monto_pagado' => 444.00,
                'fecha' => '2026-12-05',
                'gestor' => 'JOSÉ PEREZ',
                'cosecha' => '2026-12',
                'cuenta_recaudo' => 'CTA-COL',
            ],
        ]);

        $dashService = app(DashboardStatsService::class);
        $panelService = app(PanelDashboardService::class);
        $req = Request::create('/dashboard', 'GET', ['mes' => '2026-12', 'entidad' => 'ENTIDAD COLISION SYN']);

        // ASESOR PRUEBA ve solo 111.00; ASESOR  PRUEBA ve solo 222.00
        $this->assertSame(111.0, round($dashService->build($req, $userSingle)['k']['pagos_monto'], 2));
        $this->assertSame(222.0, round($dashService->build($req, $userDouble)['k']['pagos_monto'], 2));
        $this->assertSame(111.0, round((float) $panelService->build($userSingle, '2026-12')['sumMes'], 2));
        $this->assertSame(222.0, round((float) $panelService->build($userDouble, '2026-12')['sumMes'], 2));

        // JOSE PEREZ ve solo 333.00; JOSÉ PEREZ ve solo 444.00
        $this->assertSame(333.0, round($dashService->build($req, $userPlain)['k']['pagos_monto'], 2));
        $this->assertSame(444.0, round($dashService->build($req, $userAccent)['k']['pagos_monto'], 2));
        $this->assertSame(333.0, round((float) $panelService->build($userPlain, '2026-12')['sumMes'], 2));
        $this->assertSame(444.0, round((float) $panelService->build($userAccent, '2026-12')['sumMes'], 2));
    }

    public function test_historical_variants_are_coherent_across_dashboard_report_export_and_legacy_urls(): void
    {
        $admin = User::factory()->create([
            'name' => 'Admin Historico',
            'role' => 'administrador',
            'active' => 1,
        ]);

        $entidad = 'ENTIDAD HISTORICA SYN';
        $variants = [
            ['HIST ASESOR', 100.00],
            ["HIST\u{00A0}ASESOR", 200.00],
            ['HIST  ASESOR', 300.00],
            ["HIST\tASESOR", 400.00],
            ["\u{FEFF}HIST ASESOR", 500.00],
            ['Hist Asesor', 600.00],
        ];

        $rows = [];
        foreach ($variants as $i => [$rawGestor, $monto]) {
            $rows[] = [
                'numdoc' => '8100000'.$i,
                'operacion' => 'OP-HIST-'.$i,
                'entidad' => $entidad,
                'nombre_cliente' => 'CLI HIST '.$i,
                'monto_pagado' => $monto,
                'fecha' => '2026-12-0'.($i + 1),
                'gestor' => $rawGestor,
                'cosecha' => '2026-12',
                'cuenta_recaudo' => 'CTA-HIST',
            ];
        }

        // Inserción directa vía Query Builder (datos históricos sin normalizar)
        DB::table('pagos')->insert($rows);
        Cache::flush();

        // 1. Dashboard ranking y filtro administrativo (incluyendo URL antigua con U+00A0)
        $dashService = app(DashboardStatsService::class);
        $dashAll = $dashService->build(Request::create('/dashboard', 'GET', [
            'mes' => '2026-12',
            'entidad' => $entidad,
        ]), $admin);
        $this->assertCount(1, $dashAll['comparativoAsesores']);
        $this->assertSame(2100.0, round($dashAll['comparativoAsesores'][0]['m0'], 2));

        $dashFiltered = $dashService->build(Request::create('/dashboard', 'GET', [
            'mes' => '2026-12',
            'entidad' => $entidad,
            'asesor' => "HIST\u{00A0}ASESOR",
        ]), $admin);
        $this->assertSame(6, $dashFiltered['k']['pagos_num']);
        $this->assertSame(2100.0, round($dashFiltered['k']['pagos_monto'], 2));
        $this->assertSame('HIST ASESOR', $dashFiltered['fAsesor']);

        // 2. Reporte de pagos: faceta deduplicada + filtro captura las 6 variantes exactas (S/ 2,100.00)
        $reportService = app(PaymentReportService::class);
        $facets = $reportService->getFacets([
            'from' => '2026-12-01',
            'to' => '2026-12-31',
            'entidad' => [$entidad],
        ]);
        $this->assertSame(['HIST ASESOR'], $facets['gestores']);

        $query = $reportService->getFilteredQuery([
            'from' => '2026-12-01',
            'to' => '2026-12-31',
            'entidad' => [$entidad],
            'gestor' => ['HIST ASESOR'],
        ]);
        $this->assertSame(6, (clone $query)->count());
        $this->assertSame(2100.0, round((float) (clone $query)->sum('monto_pagado'), 2));

        // 3. Exportación Excel: 6 filas con gestor normalizado
        $xlsxPath = (new PaymentExport($query))->export();
        try {
            $spreadsheet = IOFactory::load($xlsxPath);
            $sheetRows = $spreadsheet->getActiveSheet()->toArray();
            $this->assertCount(7, $sheetRows); // 1 encabezado + 6 registros
            for ($r = 1; $r < count($sheetRows); $r++) {
                $this->assertSame('HIST ASESOR', strtoupper($sheetRows[$r][5]));
                $this->assertStringNotContainsString("\u{00A0}", $sheetRows[$r][5]);
            }
        } finally {
            @unlink($xlsxPath);
        }

        // 4. URL antigua en ReportePagosController (?gestor[]=HIST%C2%A0ASESOR) mantiene gestorSel normalizado
        $resp = $this->actingAs($admin)->get('/reportes/pagos?from=2026-12-01&to=2026-12-31&entidad[]='.urlencode($entidad).'&gestor[]='.urlencode("HIST\u{00A0}ASESOR"));
        $resp->assertOk();
        $resp->assertViewHas('gestorSel', ['HIST ASESOR']);
    }

    public function test_identical_duplicate_user_names_fail_closed_for_both_asesores(): void
    {
        $dup1 = User::factory()->create(['name' => 'ASESOR IDENTICO', 'role' => 'asesor', 'active' => 1]);
        $dup2 = User::factory()->create(['name' => 'ASESOR IDENTICO', 'role' => 'asesor', 'active' => 1]);

        DB::table('pagos')->insert([
            'numdoc' => '82000001',
            'operacion' => 'OP-DUP-1',
            'entidad' => 'ENTIDAD DUP SYN',
            'nombre_cliente' => 'CLI DUP 1',
            'monto_pagado' => 750.00,
            'fecha' => '2026-12-10',
            'gestor' => 'ASESOR IDENTICO',
            'cosecha' => '2026-12',
            'cuenta_recaudo' => 'CTA-DUP',
        ]);

        $dashService = app(DashboardStatsService::class);
        $panelService = app(PanelDashboardService::class);
        $req = Request::create('/dashboard', 'GET', ['mes' => '2026-12', 'entidad' => 'ENTIDAD DUP SYN']);

        foreach ([$dup1, $dup2] as $asesor) {
            $dash = $dashService->build($req, $asesor);
            $this->assertSame(0, $dash['k']['pagos_num']);
            $this->assertSame(0.0, round($dash['k']['pagos_monto'], 2));

            $panel = $panelService->build($asesor, '2026-12');
            $this->assertSame(0.0, round((float) $panel['sumMes'], 2));
        }
    }

    public function test_pago_mutator_and_pagos_import_reject_ambiguous_normalization_on_user_collision(): void
    {
        $admin = User::factory()->create(['name' => 'Admin Collision Imp', 'role' => 'administrador', 'active' => 1]);
        User::factory()->create(['name' => 'ASESOR CONFLICTO', 'role' => 'asesor', 'active' => 1]);
        User::factory()->create(['name' => 'ASESOR  CONFLICTO', 'role' => 'asesor', 'active' => 1]);

        $lote = PagoLote::create([
            'archivo' => 'test_collision_imp.csv',
            'usuario_id' => $admin->id,
            'total_registros' => 0,
        ]);

        // 1. Mutador Eloquent debe rechazar atribución ambigua
        $thrown = false;
        try {
            Pago::create([
                'lote_id' => $lote->id,
                'numdoc' => '83000001',
                'operacion' => 'OP-CONF-1',
                'entidad' => 'ENTIDAD CONF SYN',
                'nombre_cliente' => 'CLI CONF 1',
                'monto_pagado' => 300.00,
                'fecha' => '2026-12-11',
                'gestor' => 'ASESOR  CONFLICTO',
                'cosecha' => '2026-12',
                'cuenta_recaudo' => 'CTA-CONF',
            ]);
        } catch (\DomainException $e) {
            $thrown = true;
            $this->assertStringContainsString('Conflicto de normalización', $e->getMessage());
        }
        $this->assertTrue($thrown, 'Pago::create debe rechazar normalización ambigua ante colisión de usuarios');
        $this->assertSame(0, Pago::where('operacion', 'OP-CONF-1')->count());

        // 2. PagosImport debe omitir la fila ambigua e informar el conflicto sin detener filas válidas
        $csvPath = tempnam(sys_get_temp_dir(), 'pagos_conf_');
        $csvContent = implode("\n", [
            'Fecha,DNI,Nombre,Operacion,Monto,Agente,Cosecha,Cuenta_Recaudo,Entidad Financiera',
            "11/12/2026,83000002,CLI CONF 2,OP-CONF-2,400.00,\"ASESOR\u{00A0}CONFLICTO\",2026-12,CTA-CONF,ENTIDAD CONF SYN",
            '11/12/2026,83000003,CLI CONF 3,OP-CONF-3,500.00,ASESOR SIN CONFLICTO,2026-12,CTA-CONF,ENTIDAD CONF SYN',
        ]);
        file_put_contents($csvPath, "\xEF\xBB\xBF".$csvContent);

        try {
            [$ok, $skip, $errors] = (new PagosImport)->execute($csvPath, $lote->id);
        } finally {
            @unlink($csvPath);
        }

        $this->assertSame(1, $ok);
        $this->assertSame(1, $skip);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Conflicto de normalización', $errors[0]);
        $this->assertSame(0, Pago::where('operacion', 'OP-CONF-2')->count());
        $this->assertSame(1, Pago::where('operacion', 'OP-CONF-3')->count());
    }

    public function test_historical_filters_stay_complete_after_new_import_and_cache_invalidation(): void
    {
        $admin = User::factory()->create(['name' => 'Admin Cache Hist', 'role' => 'administrador', 'active' => 1]);
        $entidad = 'ENTIDAD CACHE HIST SYN';

        // 1. Insertar variantes históricas y calentar caché de variantes
        DB::table('pagos')->insert([
            [
                'numdoc' => '84000001',
                'operacion' => 'OP-CH-1',
                'entidad' => $entidad,
                'nombre_cliente' => 'CLI CH 1',
                'monto_pagado' => 100.00,
                'fecha' => '2026-12-01',
                'gestor' => 'CACHE  HIST ASESOR',
                'cosecha' => '2026-12',
                'cuenta_recaudo' => 'CTA-CH',
            ],
            [
                'numdoc' => '84000002',
                'operacion' => 'OP-CH-2',
                'entidad' => $entidad,
                'nombre_cliente' => 'CLI CH 2',
                'monto_pagado' => 200.00,
                'fecha' => '2026-12-02',
                'gestor' => "CACHE\u{00A0}HIST ASESOR",
                'cosecha' => '2026-12',
                'cuenta_recaudo' => 'CTA-CH',
            ],
        ]);
        Cache::flush();

        $reportService = app(PaymentReportService::class);
        $beforeQuery = $reportService->getFilteredQuery([
            'from' => '2026-12-01',
            'to' => '2026-12-31',
            'entidad' => [$entidad],
            'gestor' => ['CACHE HIST ASESOR'],
        ]);
        $this->assertSame(2, (clone $beforeQuery)->count());
        $this->assertSame(300.0, round((float) (clone $beforeQuery)->sum('monto_pagado'), 2));

        // 2. Nueva importación CSV (inserta variante normalizada + invalida caché)
        $lote = PagoLote::create([
            'archivo' => 'test_cache_hist.csv',
            'usuario_id' => $admin->id,
            'total_registros' => 0,
        ]);
        $csvPath = tempnam(sys_get_temp_dir(), 'pagos_ch_');
        $csvContent = implode("\n", [
            'Fecha,DNI,Nombre,Operacion,Monto,Agente,Cosecha,Cuenta_Recaudo,Entidad Financiera',
            "03/12/2026,84000003,CLI CH 3,OP-CH-3,350.00,\"CACHE\u{00A0}HIST   ASESOR\",2026-12,CTA-CH,{$entidad}",
        ]);
        file_put_contents($csvPath, "\xEF\xBB\xBF".$csvContent);

        try {
            [$ok, $skip, $errors] = (new PagosImport)->execute($csvPath, $lote->id);
        } finally {
            @unlink($csvPath);
        }

        $this->assertSame(1, $ok);
        $this->assertSame(0, $skip);
        $this->assertEmpty($errors);

        // 3. Sin limpiar caché manualmente, los filtros administrativos deben devolver las 3 filas (S/ 650.00)
        $afterQuery = $reportService->getFilteredQuery([
            'from' => '2026-12-01',
            'to' => '2026-12-31',
            'entidad' => [$entidad],
            'gestor' => ['CACHE HIST ASESOR'],
        ]);
        $this->assertSame(3, (clone $afterQuery)->count());
        $this->assertSame(650.0, round((float) (clone $afterQuery)->sum('monto_pagado'), 2));

        $dash = app(DashboardStatsService::class)->build(Request::create('/dashboard', 'GET', [
            'mes' => '2026-12',
            'entidad' => $entidad,
            'asesor' => 'CACHE HIST ASESOR',
        ]), $admin);
        $this->assertSame(3, $dash['k']['pagos_num']);
        $this->assertSame(650.0, round($dash['k']['pagos_monto'], 2));
    }
}
