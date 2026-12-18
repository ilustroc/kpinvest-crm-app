<?php

namespace App\Console\Commands;

use App\Services\Cartera\CosechaFondoResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AuditarCosechasFondos extends Command
{
    protected $signature = 'cartera:auditar-cosechas-fondos
        {--strict : Devuelve código 1 cuando existen cosechas sin clasificar}';

    protected $description = 'Audita, sin modificar datos, la clasificación de cosechas de cartera por fondo';

    public function handle(CosechaFondoResolver $resolver): int
    {
        if (! Schema::hasTable('clientes_cuentas') || ! Schema::hasTable('cosechas_fondos')) {
            $this->error('Faltan clientes_cuentas o las tablas del catálogo de fondos. No se modificó información.');

            return self::FAILURE;
        }

        $rows = DB::table('clientes_cuentas')
            ->select('cosecha')
            ->selectRaw('COUNT(*) AS cuentas')
            ->whereNotNull('cosecha')
            ->where('cosecha', '<>', '')
            ->groupBy('cosecha')
            ->orderBy('cosecha')
            ->get();

        $classified = [];
        $unclassified = [];

        foreach ($rows as $row) {
            $normalized = CosechaFondoResolver::normalizeCosecha((string) $row->cosecha);
            $fondo = $resolver->findByCosecha($normalized);

            if ($fondo === null) {
                $unclassified[$normalized ?? '(VACÍA)'] = ($unclassified[$normalized ?? '(VACÍA)'] ?? 0) + (int) $row->cuentas;

                continue;
            }

            $code = $fondo->codigo;
            $classified[$code] ??= [
                'etiqueta' => $fondo->etiqueta,
                'nombre_legal' => $fondo->nombre_legal,
                'cuentas' => 0,
                'cosechas' => [],
            ];
            $classified[$code]['cuentas'] += (int) $row->cuentas;
            $classified[$code]['cosechas'][$normalized] = true;
        }

        $this->info('Resumen de cuentas clasificadas por fondo');
        $this->table(
            ['Código', 'Etiqueta', 'Nombre legal', 'Cuentas', 'Cosechas'],
            collect($classified)->map(fn (array $item, string $code): array => [
                $code,
                $item['etiqueta'],
                $item['nombre_legal'],
                $item['cuentas'],
                count($item['cosechas']),
            ])->values()->all()
        );

        if ($unclassified === []) {
            $this->info('Todas las cosechas presentes en clientes_cuentas están clasificadas.');

            return self::SUCCESS;
        }

        $this->warn('Cosechas NO CLASIFICADAS');
        $this->table(
            ['Cosecha normalizada', 'Cuentas'],
            collect($unclassified)->map(fn (int $count, string $harvest): array => [$harvest, $count])->values()->all()
        );

        return $this->option('strict') ? self::FAILURE : self::SUCCESS;
    }
}
