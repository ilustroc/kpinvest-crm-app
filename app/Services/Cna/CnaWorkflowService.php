<?php

namespace App\Services\Cna;

use App\Models\CnaSolicitud;
use App\Models\User;
use App\Support\WorkflowNotifier;
use App\Support\WorkflowPerformance;
use DomainException;
use Illuminate\Support\Facades\DB;

class CnaWorkflowService
{
    public function __construct(private readonly CnaDocumentService $documents) {}

    public function preapprove(CnaSolicitud $cna, User $user, ?string $note = null): void
    {
        $cna = DB::transaction(function () use ($cna, $user, $note): CnaSolicitud {
            $locked = CnaSolicitud::query()->lockForUpdate()->findOrFail($cna->id);

            if ($locked->workflow_estado !== 'pendiente') {
                throw new DomainException('Solo se puede pre-aprobar una solicitud pendiente.');
            }

            $this->appendNote($locked, $user, $note);
            $locked->update([
                'workflow_estado' => 'preaprobada',
                'pre_aprobado_por' => $user->id,
                'pre_aprobado_at' => now(),
                'rechazado_por' => null,
                'rechazado_at' => null,
                'motivo_rechazo' => null,
            ]);

            return $locked;
        });

        WorkflowNotifier::cnaPreaprobada($cna);
    }

    public function rejectBySupervisor(CnaSolicitud $cna, User $user, ?string $note = null): void
    {
        $note = substr((string) $note, 0, 500);
        $cna = DB::transaction(function () use ($cna, $user, $note): CnaSolicitud {
            $locked = CnaSolicitud::query()->lockForUpdate()->findOrFail($cna->id);

            if ($locked->workflow_estado !== 'pendiente') {
                throw new DomainException('Solo se puede rechazar una solicitud pendiente.');
            }

            $locked->update([
                'workflow_estado' => 'rechazada_sup',
                'rechazado_por' => $user->id,
                'rechazado_at' => now(),
                'motivo_rechazo' => $note,
            ]);

            return $locked;
        });

        WorkflowNotifier::cnaRechazadaSup($cna, $note);
    }

    public function approve(CnaSolicitud $cna, User $user, ?string $note = null): void
    {
        $cna = DB::transaction(function () use ($cna, $user, $note): CnaSolicitud {
            $locked = CnaSolicitud::query()->lockForUpdate()->findOrFail($cna->id);

            if ($locked->workflow_estado !== 'preaprobada') {
                throw new DomainException('Solo se puede aprobar una CNA pre-aprobada.');
            }

            $this->appendNote($locked, $user, $note);
            $locked->update([
                'workflow_estado' => 'aprobada',
                'aprobado_por' => $user->id,
                'aprobado_at' => now(),
            ]);

            return $locked;
        });

        WorkflowPerformance::measure(
            'document_generation',
            ['module' => 'cna', 'entity_id' => $cna->id],
            fn () => $this->documents->generateOutputsFromTemplate($cna),
        );

        WorkflowNotifier::cnaResuelta($cna, true, $note);
    }

    public function rejectByAdministrator(CnaSolicitud $cna, User $user, ?string $note = null): void
    {
        $note = substr((string) $note, 0, 500);
        $cna = DB::transaction(function () use ($cna, $user, $note): CnaSolicitud {
            $locked = CnaSolicitud::query()->lockForUpdate()->findOrFail($cna->id);

            if ($locked->workflow_estado !== 'preaprobada') {
                throw new DomainException('Solo se puede rechazar una solicitud pre-aprobada.');
            }

            $locked->update([
                'workflow_estado' => 'rechazada',
                'rechazado_por' => $user->id,
                'rechazado_at' => now(),
                'motivo_rechazo' => $note,
            ]);

            return $locked;
        });

        WorkflowNotifier::cnaResuelta($cna, false, $note);
    }

    private function appendNote(CnaSolicitud $cna, User $user, ?string $note): void
    {
        $text = trim((string) $note);

        if ($text === '') {
            return;
        }

        $prefix = '['.now()->format('Y-m-d H:i').'] '.($user->name ?? 'sistema').': ';
        $cna->nota = trim(($cna->nota ? $cna->nota."\n" : '').$prefix.$text);
    }
}
