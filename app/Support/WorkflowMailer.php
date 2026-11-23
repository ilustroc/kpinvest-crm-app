<?php

namespace App\Support;

use App\Mail\WorkflowMail;
use App\Models\CnaSolicitud;
use App\Models\PromesaPago;
use App\Models\User;
use App\Support\Authorization\Roles;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class WorkflowMailer
{
    public static function promesaPendiente(PromesaPago $promesa): void
    {
        $context = self::promesaContext($promesa);
        $subject = "[CRM] Promesa pendiente de preaprobación - #{$promesa->id} - DNI {$context['dni']}";

        self::sendActionMail(
            self::supervisorRecipients($context['asesor']),
            $subject,
            'Promesa pendiente de preaprobación',
            $context['promesa_fields'],
            self::authorizationUrl('promesa', $promesa->id, $promesa->dni, 'pendiente'),
            'Abrir autorización',
            'Un asesor registró una promesa que requiere revisión de supervisión.',
            'Pendiente',
            'Promesas',
        );

        self::sendInformativeMail(
            $context['asesor'],
            "[CRM] Promesa registrada - #{$promesa->id} - DNI {$context['dni']}",
            'Promesa registrada correctamente',
            $context['promesa_fields'],
            'Tu promesa fue registrada y está pendiente de preaprobación.',
            'Pendiente',
            'Promesas',
        );
    }

    public static function promesaPreaprobada(PromesaPago $promesa): void
    {
        $context = self::promesaContext($promesa);
        $createdBySupervisor = $context['requester_role'] === Roles::SUPERVISOR
            && (int) $promesa->pre_aprobado_por === (int) $promesa->user_id;
        $subject = "[CRM] Promesa preaprobada - requiere aprobación - #{$promesa->id} - DNI {$context['dni']}";

        self::sendActionMail(
            self::adminRecipients(),
            $subject,
            'Promesa preaprobada: requiere aprobación',
            $context['promesa_fields'],
            self::authorizationUrl('promesa', $promesa->id, $promesa->dni, 'preaprobada'),
            'Abrir autorización',
            'La promesa está preaprobada y requiere decisión de administración.',
            'Preaprobada',
            'Promesas',
        );

        self::sendInformativeMail(
            $context['asesor'],
            "[CRM] Promesa preaprobada - #{$promesa->id} - DNI {$context['dni']}",
            $createdBySupervisor ? 'Promesa registrada correctamente' : 'Promesa preaprobada',
            $context['promesa_fields'],
            $createdBySupervisor
                ? 'Tu promesa fue registrada como preaprobada y está esperando aprobación administrativa.'
                : 'Tu promesa fue preaprobada por supervisión y pasó a revisión administrativa.',
            'Preaprobada',
            'Promesas',
        );
    }

    public static function promesaRechazadaSup(PromesaPago $promesa, ?string $note = null): void
    {
        $context = self::promesaContext($promesa, $note);

        self::sendInformativeMail(
            $context['asesor'],
            "[CRM] Promesa rechazada por supervisor - #{$promesa->id} - DNI {$context['dni']}",
            'Promesa rechazada por supervisor',
            $context['promesa_fields'],
            'Tu promesa fue rechazada durante la revisión de supervisión.',
            'Rechazada por supervisor',
            'Promesas',
        );
    }

    public static function promesaResuelta(PromesaPago $promesa, bool $approved, ?string $note = null): void
    {
        $context = self::promesaContext($promesa, $note);
        $status = $approved ? 'Aprobada' : 'Rechazada';

        self::sendInformativeMail(
            $context['asesor'],
            '[CRM] Promesa '.strtolower($status)." - #{$promesa->id} - DNI {$context['dni']}",
            "Promesa {$status}",
            $context['promesa_fields'],
            $approved
                ? 'Tu promesa fue aprobada. El acuerdo está disponible en el CRM cuando corresponde a este tipo de propuesta.'
                : 'Tu promesa fue rechazada por administración.',
            $status,
            'Promesas',
        );
    }

    public static function cnaPendiente(CnaSolicitud $cna): void
    {
        $context = self::cnaContext($cna);
        $subject = "[CRM] CNA pendiente de preaprobación - Carta {$cna->nro_carta} - DNI {$context['dni']}";

        self::sendActionMail(
            self::supervisorRecipients($context['asesor']),
            $subject,
            'CNA pendiente de preaprobación',
            $context['cna_fields'],
            self::authorizationUrl('cna', $cna->id, $cna->dni, 'pendiente'),
            'Abrir autorización',
            'Un asesor registró una CNA que requiere revisión de supervisión.',
            'Pendiente',
            'CNA',
        );

        self::sendInformativeMail(
            $context['asesor'],
            "[CRM] CNA enviada - DNI {$context['dni']} - {$context['cliente']}",
            'CNA registrada correctamente',
            $context['cna_fields'],
            'Tu CNA fue registrada y está pendiente de preaprobación.',
            'Pendiente',
            'CNA',
        );
    }

    public static function cnaPreaprobada(CnaSolicitud $cna): void
    {
        $context = self::cnaContext($cna);
        $createdBySupervisor = $context['requester_role'] === Roles::SUPERVISOR
            && (int) $cna->pre_aprobado_por === (int) $cna->user_id;
        $subject = "[CRM] CNA en espera de aprobación - Carta {$cna->nro_carta} - DNI {$context['dni']}";

        self::sendActionMail(
            self::adminRecipients(),
            $subject,
            'Nueva CNA en espera de aprobación',
            $context['cna_fields'],
            self::authorizationUrl('cna', $cna->id, $cna->dni, 'preaprobada'),
            'Abrir autorización',
            'La CNA está preaprobada y requiere decisión de administración.',
            'En espera de aprobación',
            'CNA',
        );

        self::sendInformativeMail(
            $context['asesor'],
            "[CRM] CNA registrada y en espera - Carta {$cna->nro_carta} - DNI {$context['dni']}",
            $createdBySupervisor ? 'CNA registrada correctamente' : 'CNA preaprobada',
            $context['cna_fields'],
            $createdBySupervisor
                ? 'Tu CNA fue registrada como preaprobada y está esperando aprobación administrativa.'
                : 'Tu CNA fue preaprobada por supervisión y pasó a revisión administrativa.',
            'En espera de aprobación',
            'CNA',
        );
    }

    public static function cnaRechazadaSup(CnaSolicitud $cna, ?string $note = null): void
    {
        $context = self::cnaContext($cna, $note);

        self::sendInformativeMail(
            $context['asesor'],
            "[CRM] CNA rechazada por supervisor - DNI {$context['dni']} - {$context['cliente']}",
            'CNA rechazada por supervisor',
            $context['cna_fields'],
            'Tu CNA fue rechazada durante la revisión de supervisión.',
            'Rechazada por supervisor',
            'CNA',
        );
    }

    public static function cnaResuelta(CnaSolicitud $cna, bool $approved, ?string $note = null): void
    {
        $context = self::cnaContext($cna, $note);
        $status = $approved ? 'Aprobada' : 'Rechazada';

        self::sendInformativeMail(
            $context['asesor'],
            '[CRM] CNA '.strtolower($status)." - DNI {$context['dni']} - {$context['cliente']}",
            "CNA {$status}",
            $context['cna_fields'],
            $approved
                ? 'Tu solicitud fue aprobada y el documento CNA ya está disponible en el CRM.'
                : 'Tu solicitud CNA fue rechazada por administración.',
            $status,
            'CNA',
        );
    }

    public static function promesaContext(PromesaPago $promesa, ?string $note = null): array
    {
        $promesa->loadMissing('operaciones', 'cuotas', 'user.supervisor', 'supervisor', 'administrador');

        $doc = (string) ($promesa->numdoc ?? $promesa->dni);
        $requester = $promesa->user ?: User::with('supervisor')->find($promesa->user_id);
        $requesterRole = Roles::normalize($requester?->role);
        $cliente = self::nombreClientePorDni($doc);
        $operations = $promesa->operaciones->pluck('operacion')->filter()->implode(', ')
            ?: (string) ($promesa->operacion ?? '');
        $amount = $promesa->tipo === 'cancelacion'
            ? (string) ($promesa->monto ?? '0')
            : $promesa->montoNegociado();

        $fields = [
            'Tipo de solicitud' => 'Promesa de pago',
            'Identificador de promesa' => '#'.$promesa->id,
            'Cliente' => $cliente ?: '-',
            'Documento' => $doc,
            'Operacion(es)' => $operations ?: '-',
            'Tipo de promesa' => $promesa->tipo === 'cancelacion' ? 'Cancelacion' : 'Convenio',
            'Importe' => 'S/ '.number_format((float) $amount, 2, '.', ','),
            'Fecha de pago' => optional($promesa->fecha_pago)->format('d/m/Y') ?: '-',
            self::requesterLabel($requester) => $requester?->name ?: '-',
        ];

        $fields = self::withAssignedSupervisor($fields, $requester);

        if ($promesa->pre_aprobado_por) {
            $fields['Supervisor que preaprobó'] = $promesa->supervisor?->name ?: '-';
        }

        if ($promesa->aprobado_por) {
            $fields['Administrador que aprobó'] = $promesa->administrador?->name ?: '-';
        }

        if ($promesa->nota) {
            $fields['Observacion'] = (string) $promesa->nota;
        }

        $decisionNote = trim((string) ($note ?: $promesa->nota_rechazo));
        if ($decisionNote !== '') {
            $fields[str_starts_with((string) $promesa->workflow_estado, 'rechazada') ? 'Motivo de rechazo' : 'Nota de decisión'] = $decisionNote;
        }

        return [
            'asesor' => $requester,
            'solicitante' => $requester,
            'requester_role' => $requesterRole,
            'numdoc' => $doc,
            'dni' => $doc,
            'cliente' => $cliente ?: '-',
            'fields' => $fields,
            'promesa_fields' => $fields,
        ];
    }

    public static function cnaContext(CnaSolicitud $cna, ?string $note = null): array
    {
        $cna->loadMissing('solicitante.supervisor', 'preAprobadoPor', 'aprobadoPor');
        $doc = (string) ($cna->numdoc ?? $cna->dni);
        $requester = $cna->solicitante ?: User::with('supervisor')->find($cna->user_id);
        $requesterRole = Roles::normalize($requester?->role);
        $cliente = $cna->titular ?: self::nombreClientePorDni($doc);
        $operations = collect((array) ($cna->operaciones ?? []))
            ->map(fn ($operation) => trim((string) $operation))
            ->filter()
            ->implode(', ');

        $fields = [
            'Tipo de solicitud' => 'Carta de No Adeudo (CNA)',
            'Nro. carta' => (string) $cna->nro_carta,
            'Cliente' => $cliente ?: '-',
            'Documento' => $doc,
            'Operacion(es)' => $operations ?: '-',
            'Monto pagado' => $cna->monto_pagado !== null
                ? 'S/ '.number_format((float) $cna->monto_pagado, 2, '.', ',')
                : 'No informado',
            'Fecha de pago realizado' => optional($cna->fecha_pago_realizado)->format('d/m/Y') ?: '-',
            self::requesterLabel($requester) => $requester?->name ?: '-',
        ];

        $fields = self::withAssignedSupervisor($fields, $requester);

        if ($cna->pre_aprobado_por) {
            $fields['Supervisor que preaprobó'] = $cna->preAprobadoPor?->name ?: '-';
        }

        if ($cna->aprobado_por) {
            $fields['Administrador que aprobó'] = $cna->aprobadoPor?->name ?: '-';
        }

        if ($cna->observacion) {
            $fields['Observacion'] = (string) $cna->observacion;
        }

        $decisionNote = trim((string) ($note ?: $cna->motivo_rechazo));
        if ($decisionNote !== '') {
            $fields[str_starts_with((string) $cna->workflow_estado, 'rechazada') ? 'Motivo de rechazo' : 'Nota de decisión'] = $decisionNote;
        }

        return [
            'asesor' => $requester,
            'solicitante' => $requester,
            'requester_role' => $requesterRole,
            'numdoc' => $doc,
            'dni' => $doc,
            'cliente' => $cliente ?: '-',
            'fields' => $fields,
            'cna_fields' => $fields,
        ];
    }

    private static function supervisorRecipients(?User $asesor): array
    {
        return self::supervisorRecipientUsers($asesor)
            ->pluck('email')
            ->all();
    }

    public static function supervisorRecipientUsers(?User $asesor): Collection
    {
        $supervisor = $asesor?->supervisor;

        if ($supervisor && self::isActiveRecipient($supervisor)) {
            return collect([$supervisor]);
        }

        return self::adminRecipientUsers();
    }

    private static function adminRecipients(): array
    {
        return self::adminRecipientUsers()
            ->pluck('email')
            ->all();
    }

    public static function adminRecipientUsers(): Collection
    {
        return User::query()
            ->where('role', Roles::ADMINISTRADOR)
            ->where('active', 1)
            ->get()
            ->filter(fn (User $user) => self::isActiveRecipient($user))
            ->unique('id')
            ->values();
    }

    private static function sendInformativeMail(
        ?User $recipient,
        string $subject,
        string $title,
        array $fields,
        string $intro,
        string $status,
        string $module,
    ): void {
        if (! self::isActiveRecipient($recipient)) {
            return;
        }

        self::sendActionMail(
            [$recipient->email],
            $subject,
            $title,
            $fields,
            route('clientes.show', $fields['Documento']),
            'Ver estado',
            $intro,
            $status,
            $module,
        );
    }

    private static function sendActionMail(
        array $recipients,
        string $subject,
        string $title,
        array $fields,
        string $actionUrl,
        string $actionText,
        string $intro,
        string $status,
        string $module,
    ): void {
        foreach (array_unique(array_filter($recipients)) as $email) {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            Mail::to($email)->send(new WorkflowMail(
                subject: $subject,
                title: $title,
                fields: $fields,
                actionUrl: $actionUrl,
                actionText: $actionText,
                intro: $intro,
                status: $status,
                module: $module,
            ));
        }
    }

    public static function authorizationUrl(string $type, int|string $id, string $dni, string $status): string
    {
        return route('autorizacion', [
            'tipo' => $type,
            'id' => $id,
            'q' => $dni,
            'status' => $status,
        ]);
    }

    public static function statusUrl(string $dni): string
    {
        return route('clientes.show', $dni);
    }

    private static function nombreClientePorDni(string $dni): string
    {
        return (string) DB::table('clientes_cuentas')
            ->where('numdoc', trim($dni))
            ->value('nombre') ?: '';
    }

    private static function isActiveRecipient(?User $user): bool
    {
        return $user
            && (bool) $user->active
            && filter_var($user->email, FILTER_VALIDATE_EMAIL);
    }

    private static function requesterLabel(?User $user): string
    {
        return match (Roles::normalize($user?->role)) {
            Roles::ASESOR => 'Asesor solicitante',
            Roles::SUPERVISOR => 'Supervisor solicitante',
            Roles::ADMINISTRADOR => 'Administrador solicitante',
            Roles::SOPORTE => 'Soporte solicitante',
            default => 'Solicitante',
        };
    }

    private static function withAssignedSupervisor(array $fields, ?User $requester): array
    {
        if (Roles::normalize($requester?->role) !== Roles::ASESOR) {
            return $fields;
        }

        $assignedSupervisor = $requester?->supervisor;

        if ($assignedSupervisor) {
            $fields['Supervisor a cargo'] = $assignedSupervisor->name;
        }

        return $fields;
    }
}
