<?php

namespace App\Console\Commands;

use App\Services\Panel\PanelDashboardService;
use App\Support\GestorNormalizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class NormalizarGestoresPagos extends Command
{
    protected $signature = 'pagos:normalizar-gestores
        {--apply : Aplica los cambios en base de datos (sin esta opción opera en modo simulación)}
        {--chunk=500 : Cantidad de registros por lote}';

    protected $description = 'Diagnostica y regulariza variantes de espacios Unicode/formato en pagos.gestor de forma segura e idempotente.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $chunkSize = max(50, (int) $this->option('chunk'));

        $this->info($apply
            ? 'Modo APLICACIÓN (--apply): se actualizará exclusivamente la columna pagos.gestor.'
            : 'Modo SIMULACIÓN (dry-run): no se realizarán escrituras en base de datos.');

        $beforeTotals = DB::table('pagos')
            ->selectRaw('COUNT(*) as total_rows, COALESCE(ROUND(SUM(monto_pagado), 2), 0) as total_monto')
            ->first();

        $beforeCount = (int) ($beforeTotals->total_rows ?? 0);
        $beforeMonto = number_format((float) ($beforeTotals->total_monto ?? 0), 2, '.', '');

        $variants = [];
        $pendingUpdates = [];
        $scanned = 0;

        DB::table('pagos')
            ->select(['id', 'gestor', 'monto_pagado'])
            ->orderBy('id')
            ->chunkById($chunkSize, function ($rows) use (&$variants, &$pendingUpdates, &$scanned) {
                foreach ($rows as $row) {
                    $scanned++;
                    $raw = $row->gestor;

                    if (! GestorNormalizer::needsNormalization($raw)) {
                        continue;
                    }

                    $normalized = GestorNormalizer::normalize($raw);
                    $hexRaw = GestorNormalizer::toHex($raw);
                    $hexNorm = GestorNormalizer::toHex($normalized);
                    $variantKey = $hexRaw.'=>'.$hexNorm;

                    if (! isset($variants[$variantKey])) {
                        $variants[$variantKey] = [
                            'antes' => (string) $raw,
                            'despues' => $normalized ?? 'NULL',
                            'hex_antes' => $hexRaw,
                            'hex_despues' => $hexNorm,
                            'registros' => 0,
                            'monto' => 0.0,
                        ];
                    }

                    $variants[$variantKey]['registros']++;
                    $variants[$variantKey]['monto'] += (float) ($row->monto_pagado ?? 0);

                    $pendingUpdates[] = [
                        'id' => (int) $row->id,
                        'gestor' => $normalized,
                    ];
                }
            });

        $collisions = $this->detectUserNameCollisions();

        $this->line("Registros analizados: {$scanned}");
        $this->line('Registros afectados: '.count($pendingUpdates));
        $this->line('Variantes detectadas: '.count($variants));
        $this->line("Totales ANTES -> Pagos: {$beforeCount} | Recaudo: S/ {$beforeMonto}");

        if (! empty($variants)) {
            $this->table(
                ['Antes', 'Después', 'HEX Antes', 'HEX Después', 'Registros', 'Monto'],
                array_map(fn (array $v) => [
                    $v['antes'],
                    $v['despues'],
                    $v['hex_antes'],
                    $v['hex_despues'],
                    $v['registros'],
                    number_format($v['monto'], 2, '.', ''),
                ], array_values($variants))
            );
        }

        if (! empty($collisions)) {
            $this->warn('Posibles colisiones detectadas en users.name tras normalización:');
            foreach ($collisions as $key => $members) {
                $this->warn("  - [{$key}]: ".implode(' | ', $members));
            }

            if ($apply) {
                $this->error('Operación abortada: existen colisiones de usuarios que impiden aplicar actualizaciones ambiguas.');

                return self::FAILURE;
            }
        } else {
            $this->info('Colisiones de usuarios: 0 detectadas.');
        }

        if (! $apply) {
            $this->info('Simulación finalizada sin modificaciones.');

            return self::SUCCESS;
        }

        if (empty($pendingUpdates)) {
            $this->info('No existen registros pendientes por normalizar (idempotente).');

            return self::SUCCESS;
        }

        $updated = 0;
        $afterCount = $beforeCount;
        $afterMonto = $beforeMonto;

        try {
            DB::transaction(function () use ($pendingUpdates, $chunkSize, $beforeCount, $beforeMonto, &$updated, &$afterCount, &$afterMonto) {
                foreach (array_chunk($pendingUpdates, $chunkSize) as $batch) {
                    foreach ($batch as $item) {
                        $updated += DB::table('pagos')
                            ->where('id', $item['id'])
                            ->update(['gestor' => $item['gestor']]);
                    }
                }

                $afterTotals = DB::table('pagos')
                    ->selectRaw('COUNT(*) as total_rows, COALESCE(ROUND(SUM(monto_pagado), 2), 0) as total_monto')
                    ->first();

                $afterCount = (int) ($afterTotals->total_rows ?? 0);
                $afterMonto = number_format((float) ($afterTotals->total_monto ?? 0), 2, '.', '');

                if ($beforeCount !== $afterCount || $beforeMonto !== $afterMonto) {
                    throw new \RuntimeException('Invariancia de totales violada tras actualización; se ejecuta rollback.');
                }
            });
        } catch (\Throwable $e) {
            $this->error('Error durante la regularización (transacción revertida): '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line("Registros actualizados: {$updated}");
        $this->line("Totales DESPUÉS -> Pagos: {$afterCount} | Recaudo: S/ {$afterMonto}");

        PanelDashboardService::invalidate();
        $this->info('Regularización completada, totales invariantes y caché del panel invalidado.');

        return self::SUCCESS;
    }

    /**
     * Detecta si dos o más usuarios distintos colisionan al aplicar la clave canónica.
     *
     * @return array<string, array<int, string>>
     */
    private function detectUserNameCollisions(): array
    {
        $grouped = [];

        foreach (DB::table('users')->select(['id', 'name'])->orderBy('id')->get() as $user) {
            $key = GestorNormalizer::key($user->name === null ? null : (string) $user->name);
            if ($key === '') {
                continue;
            }
            $grouped[$key][] = "{$user->id}:{$user->name}";
        }

        return array_filter($grouped, fn (array $members) => count($members) > 1);
    }
}
