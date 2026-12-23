<?php

namespace Tests\Feature;

use App\Exports\CnaExport;
use App\Models\CnaSolicitud;
use App\Models\User;
use App\Services\CnaReportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class CnaReportOperationsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_each_cna_operation_has_its_own_report_and_export_row(): void
    {
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $document = (string) random_int(10000000, 99999999);
        $operations = ['00110287039600129944', '00110287059600130055'];
        $user = User::create([
            'name' => 'Gestor reporte CNA',
            'email' => 'cna-report-'.Str::uuid().'@example.test',
            'password' => bcrypt('secret123'),
            'role' => 'administrador',
            'active' => 1,
        ]);

        foreach ($operations as $index => $operation) {
            DB::table('clientes_cuentas')->insert([
                'numdoc' => $document,
                'nombre' => 'Cliente con dos operaciones',
                'operacion' => $operation,
                'cuenta' => 'CTA-'.($index + 1),
                'entidad' => 'ENTIDAD '.($index + 1),
            ]);
        }

        $cna = CnaSolicitud::create([
            'dni' => $document,
            'titular' => 'Cliente con dos operaciones',
            'operaciones' => $operations,
            'nro_carta' => 'TEST-'.Str::upper(Str::random(10)),
            'correlativo' => random_int(100000, 999999),
            'producto' => 'CONSUMO',
            'monto_pagado' => 2500,
            'fecha_pago_realizado' => now()->toDateString(),
            'workflow_estado' => 'aprobada',
            'user_id' => $user->id,
            'aprobado_por' => $user->id,
            'aprobado_at' => now(),
        ]);

        $service = app(CnaReportService::class);
        $query = $service->getFilteredQuery(['documento' => $document])->where('cna.id', $cna->id);
        $rows = (clone $query)->orderBy('op.ordinal')->get();

        $this->assertCount(2, $rows);
        $this->assertSame($operations, $rows->pluck('nro_operacion')->all());
        $this->assertSame(['CTA-1', 'CTA-2'], $rows->pluck('nro_cuenta')->all());
        $this->assertSame(['ENTIDAD 1', 'ENTIDAD 2'], $rows->pluck('entidad')->all());
        $this->assertSame(0, $service->getFilteredQuery(['documento' => '00000000'])
            ->where('cna.id', $cna->id)->count());

        $this->actingAs($user)
            ->get(route('reportes.cna', ['documento' => $document]))
            ->assertOk()
            ->assertSee($operations[0])
            ->assertSee($operations[1])
            ->assertSee('2 registros');

        $path = (new CnaExport(clone $query))->export();
        try {
            $sheet = IOFactory::load($path)->getActiveSheet();
            $this->assertSame($operations, [
                $sheet->getCell('K2')->getValue(),
                $sheet->getCell('K3')->getValue(),
            ]);
            $this->assertSame(3, $sheet->getHighestRow());
        } finally {
            @unlink($path);
        }
    }
}
