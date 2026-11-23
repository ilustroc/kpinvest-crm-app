<?php

namespace App\Services\Cna;

use App\Models\CnaSolicitud;
use App\Models\User;
use App\Support\Authorization\Roles;
use App\Support\WorkflowNotifier;
use App\Support\WorkflowPerformance;
use DomainException;
use Illuminate\Support\Facades\DB;

class CnaCreationService
{
    public function __construct(
        private readonly CnaNumberingService $numbering,
        private readonly CnaDocumentService $documents,
    ) {}

    public function createFromData(string $numdoc, array $data, User $user): array
    {
        $operations = array_values(array_filter(array_map('strval', $data['operaciones'] ?? [])));

        $rawAmount = $data['monto_pagado'] ?? null;
        $amountText = is_int($rawAmount) || is_float($rawAmount) || is_string($rawAmount)
            ? trim((string) $rawAmount)
            : '';

        if (! preg_match('/^\d+(?:\.\d{1,2})?$/D', $amountText)
            || ! is_numeric($amountText)
            || (float) $amountText <= 0
            || (float) $amountText > 999999999.99) {
            throw new DomainException('El monto pagado es obligatorio y debe ser mayor que cero, con máximo dos decimales.');
        }

        $data['monto_pagado'] = number_format((float) $amountText, 2, '.', '');

        if ($operations === []) {
            throw new DomainException('Selecciona al menos una operacion para la CNA.');
        }

        $titular = $data['titular'] ?? DB::table('clientes_cuentas')
            ->where('numdoc', $numdoc)
            ->value('nombre');

        $accountRows = DB::table('clientes_cuentas')
            ->select('operacion', 'cosecha', 'entidad', 'producto')
            ->where('numdoc', $numdoc)
            ->whereIn('operacion', $operations)
            ->get();

        $foundOperations = $accountRows->pluck('operacion')->map('strval')->values();
        $missing = collect($operations)->diff($foundOperations);

        if ($missing->isNotEmpty()) {
            throw new DomainException(
                'Las operaciones ('.implode(', ', $missing->all()).') no pertenecen al documento '.$numdoc.'.'
            );
        }

        $product = $accountRows->pluck('producto')->filter()->unique()->implode(' / ') ?: null;
        $origin = $this->numbering->originFromAccountRows($accountRows);

        if (! $origin) {
            throw new DomainException('No se pudo determinar el origen para numeracion (cosecha/entidad).');
        }

        ['serie' => $serie, 'suffix' => $suffix] = $this->numbering->seriesConfig($origin);

        $role = Roles::normalize($user->role);
        $isAdminAuto = $role === Roles::ADMINISTRADOR;
        $isSupervisorAuto = $role === Roles::SUPERVISOR;
        $now = now();

        $transactionStartedAt = hrtime(true);
        $solicitud = DB::transaction(function () use (
            $numdoc,
            $data,
            $operations,
            $titular,
            $product,
            $serie,
            $suffix,
            $isAdminAuto,
            $isSupervisorAuto,
            $now,
            $user,
        ) {
            $next = $this->numbering->nextCartaForSerie($serie, $suffix);

            $payload = [
                'correlativo' => $next['corr'],
                'nro_carta' => $next['nro'],
                'numdoc' => $numdoc,
                'dni' => $numdoc,
                'titular' => $titular,
                'producto' => $product,
                'operaciones' => $operations,
                'nota' => $data['nota'] ?? null,
                'observacion' => $data['observacion'] ?? null,
                'fecha_pago_realizado' => $data['fecha_pago_realizado'],
                'monto_pagado' => $data['monto_pagado'],
                'user_id' => $user->id,
            ];

            if ($isAdminAuto) {
                $payload['workflow_estado'] = 'aprobada';
                $payload['pre_aprobado_por'] = $user->id;
                $payload['pre_aprobado_at'] = $now;
                $payload['aprobado_por'] = $user->id;
                $payload['aprobado_at'] = $now;
            } elseif ($isSupervisorAuto) {
                $payload['workflow_estado'] = 'preaprobada';
                $payload['pre_aprobado_por'] = $user->id;
                $payload['pre_aprobado_at'] = $now;
            } else {
                $payload['workflow_estado'] = 'pendiente';
            }

            return CnaSolicitud::create($payload);
        });
        WorkflowPerformance::record('creation_transaction', $transactionStartedAt, [
            'module' => 'cna',
            'entity_id' => $solicitud->id,
        ]);

        if ($isAdminAuto) {
            WorkflowPerformance::measure(
                'document_generation',
                ['module' => 'cna', 'entity_id' => $solicitud->id],
                fn () => $this->documents->generateOutputsFromTemplate($solicitud),
            );
            WorkflowNotifier::cnaResuelta($solicitud, true);

            return [$solicitud, "CNA APROBADA automaticamente. N. {$solicitud->nro_carta}"];
        }

        if ($isSupervisorAuto) {
            WorkflowNotifier::cnaPreaprobada($solicitud);

            return [$solicitud, "Solicitud de CNA PRE-APROBADA. N. {$solicitud->nro_carta}"];
        }

        WorkflowNotifier::cnaPendiente($solicitud);

        return [$solicitud, "Solicitud de CNA enviada. N. {$solicitud->nro_carta}"];
    }
}
