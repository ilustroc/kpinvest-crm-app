{{-- resources/views/clientes/show.blade.php --}}
@extends('layouts.app')
@section('title', 'Cliente '.$dni)
@section('crumb', 'Cliente')
@section('tailwind_only', true)

@section('content')
    @php
        $totPagos = (float) $pagos->sum(fn($p) => (float) ($p->monto_pagado ?? $p->monto ?? 0));
        $ccdDocs = collect($ccdByDni[$dni] ?? []);
        $canDeletePagos = \Illuminate\Support\Facades\Gate::allows('delete-client-payments');

        $accountCount = $cuentas->pluck('cuenta')->filter(fn ($account) => trim((string) $account) !== '')->unique()->count();
        $operationCount = $cuentas->count();
        $cnaHasErrors = $errors->has('fecha_pago_realizado')
            || $errors->has('monto_pagado')
            || $errors->has('operaciones')
            || $errors->has('cuenta')
            || $errors->has('observacion');

        // La CNA se persiste por operación. Se normaliza la clave para no depender
        // de espacios accidentales en el valor almacenado.
        $cnasByOperationKey = collect($cnasByOperacion ?? [])->mapWithKeys(
            fn ($items, $operation) => [trim((string) $operation) => collect($items)]
        );
    @endphp

    <x-layout.page-shell data-module="clientes-show">
        @if(session('ok') || session('status'))
            <x-feedback.alert variant="success">{{ session('ok') ?: session('status') }}</x-feedback.alert>
        @endif

        @if($errors->any())
            <x-feedback.alert variant="danger">{{ $errors->first() }}</x-feedback.alert>
        @endif

        <x-clientes.header
            :dni="$dni"
            :titular="$titular"
            :cuentas="$cuentas"
            :pagos="$pagos"
            :tot-capital="$totCapital"
            :tot-deuda="$totDeuda"
            :tot-pagos="$totPagos"
        />

        <div class="min-w-0 space-y-5">
            <x-clientes.action-panel
                id="cuentas"
                title="CUENTAS DEL CLIENTE"
                subtitle="{{ $accountCount }} {{ $accountCount === 1 ? 'cuenta' : 'cuentas' }} · {{ $operationCount }} {{ $operationCount === 1 ? 'operación' : 'operaciones' }} · Selecciona una operación para generar una propuesta"
            >
                <x-slot:actions>
                    <div class="flex flex-wrap items-center gap-2">
                        <x-ui.button
                            id="btnSolicitarAsignacion"
                            type="button"
                            variant="secondary"
                            data-modal-open="#modalSolicitarAsignacion"
                            disabled
                            class="w-full justify-center sm:w-auto"
                        >
                            <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M18 7.5v3m0 0v3m0-3h3m-3 0h-3m-2.25-4.125a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0ZM3 19.235v-.11a6.375 6.375 0 0 1 12.75 0v.109A12.318 12.318 0 0 1 9.374 21c-2.331 0-4.512-.645-6.374-1.766Z" />
                            </svg>
                            Solicitar asignación
                            <span id="selCountAsignacion" class="rounded-full bg-slate-200/80 px-2 py-0.5 text-[10px] font-bold leading-none text-kp-ink">0</span>
                        </x-ui.button>

                        <x-ui.button
                            id="btnPropuesta"
                            type="button"
                            data-modal-open="#modalPropuesta"
                            disabled
                            class="w-full justify-center sm:w-auto"
                        >
                            <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                            </svg>
                            Generar propuesta
                            <span id="selCount" class="rounded-full bg-white/20 px-2 py-0.5 text-[10px] font-bold leading-none">0</span>
                        </x-ui.button>
                    </div>
                </x-slot:actions>

                <x-tables.table id="tblCuentas" :flush="true" :contained="true" min-width="min-w-[980px]" class="[&_th]:px-3 [&_td]:px-3">
                    <thead>
                        <tr>
                            <x-tables.th align="center" class="w-9">
                                <input type="checkbox" id="chkAll" class="size-4 rounded border-kp-border accent-kp-primary kp-focus" aria-label="Seleccionar todas las operaciones">
                            </x-tables.th>
                            <x-tables.th>OPERACIÓN / PRODUCTO</x-tables.th>
                            <x-tables.th>ENTIDAD / COSECHA</x-tables.th>
                            <x-tables.th>ASESOR</x-tables.th>
                            <x-tables.th align="right">CAPITAL</x-tables.th>
                            <x-tables.th align="right">INTERÉS</x-tables.th>
                            <x-tables.th align="right">TOTAL</x-tables.th>
                            <x-tables.th align="center">CNA</x-tables.th>
                            <x-tables.th align="center">CCD</x-tables.th>
                            <x-tables.th>PAGOS</x-tables.th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($cuentas as $c)
                            @php
                                $cnt = (int) ($c->pagos_count ?? 0);
                                $sum = (float) ($c->pagos_sum ?? 0);
                                $cnas = $cnasByOperationKey->get(trim((string) $c->operacion), collect());
                                $last = $cnas->sortByDesc(fn($x) => (string) ($x->created_at ?? ''))->first();
                                $estado = strtolower((string) ($last->workflow_estado ?? ''));
                                $capital = (float) ($c->deuda_capital ?? $c->saldo_capital ?? 0);
                                $interes = $c->interes !== null && is_numeric($c->interes) ? (float) $c->interes : null;
                                $total = (float) ($c->deuda_total ?? 0);
                                $currency = strtoupper(trim((string) ($c->moneda ?? 'PEN'))) ?: 'PEN';
                                $asesor = trim((string) ($c->asesor ?? ''));
                                $cnaIds = $cnas->pluck('id')->filter()->unique()->implode(',');
                            @endphp

                            <tr data-cuenta="{{ $c->cuenta }}"
                                data-oper="{{ $c->operacion }}"
                                data-cosecha="{{ $c->cosecha }}"
                                data-entidad="{{ $c->entidad }}"
                                data-producto="{{ $c->producto }}"
                                data-moneda="{{ $currency }}"
                                data-asesor="{{ $asesor }}"
                                data-capital="{{ $capital }}"
                                data-interes="{{ $interes ?? '' }}"
                                data-total="{{ $total }}"
                                data-pagos-count="{{ $cnt }}"
                                data-pagos-sum="{{ $sum }}"
                                data-cna-count="{{ $cnas->count() }}"
                                data-cna-ids="{{ $cnaIds }}"
                                data-cna-status="{{ $last->workflow_estado ?? '' }}"
                                data-cna-nro="{{ $last->nro_carta ?? '' }}"
                                class="group cursor-pointer transition-colors hover:bg-slate-50/80 has-[:checked]:bg-kp-primary-soft/50">
                                <x-tables.td align="center">
                                    <input type="checkbox"
                                           class="chkOp size-4 rounded border-kp-border accent-kp-primary kp-focus"
                                           value="{{ $c->operacion }}"
                                           aria-label="Seleccionar operación {{ $c->operacion }}"
                                           {{ empty($c->operacion) ? 'disabled' : '' }}>
                                </x-tables.td>
                                <x-tables.td>
                                    <div class="font-semibold text-kp-ink">{{ $c->operacion ?? '-' }}</div>
                                    <div class="mt-0.5 max-w-[190px] truncate text-[10.5px] text-kp-muted" title="{{ $c->producto }}">
                                        {{ $c->producto ?? 'Sin producto' }}
                                    </div>
                                </x-tables.td>
                                <x-tables.td>
                                    <div class="max-w-[180px] truncate font-semibold text-kp-ink" title="{{ $c->entidad }}">{{ $c->entidad ?? 'Sin entidad' }}</div>
                                    <div class="mt-0.5 max-w-[180px] truncate text-[10.5px] text-kp-muted" title="{{ $c->cosecha }}">
                                        {{ $c->cosecha ?? 'Sin cosecha' }}
                                    </div>
                                </x-tables.td>
                                <x-tables.td>
                                    @if($c->is_operationally_cancelled ?? false)
                                        <div class="flex max-w-[150px] items-center" title="Operación en CANCELADOS; no implica que la deuda esté pagada">
                                            <x-ui.badge variant="warning">CANCELADOS</x-ui.badge>
                                        </div>
                                    @else
                                        <div class="flex max-w-[150px] items-center gap-1.5 text-[11px] text-slate-600" title="Asesor asignado a esta operación">
                                            <svg class="size-3.5 shrink-0 text-slate-400" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0ZM4.501 20.118a7.5 7.5 0 0 1 14.998 0A17.933 17.933 0 0 1 12 21.75c-2.676 0-5.216-.584-7.499-1.632Z" />
                                            </svg>
                                            <span class="truncate font-medium">{{ $asesor !== '' ? $asesor : 'Sin asignar' }}</span>
                                        </div>
                                    @endif
                                </x-tables.td>
                                <x-tables.td align="right">
                                    <span class="tabular-nums text-slate-600">{{ \App\Support\Money::format($capital, $currency) }}</span>
                                </x-tables.td>
                                <x-tables.td align="right">
                                    @if($interes !== null)
                                        <span class="tabular-nums text-slate-600">{{ \App\Support\Money::format($interes, $currency) }}</span>
                                    @else
                                        <span class="text-slate-400">—</span>
                                    @endif
                                </x-tables.td>
                                <x-tables.td align="right">
                                    <span class="font-semibold tabular-nums text-kp-ink">{{ \App\Support\Money::format($total, $currency) }}</span>
                                </x-tables.td>
                                <x-tables.td align="center">
                                    @if($last)
                                        @php
                                            $isApproved = str_contains($estado, 'aprob') && ! str_contains($estado, 'pre');
                                            $cnaRejected = str_contains($estado, 'rechaz');
                                            $isOnlyDocx = $isApproved && empty($last->pdf_path) && ! empty($last->docx_path);
                                        @endphp
                                        @if($isApproved && ! $isOnlyDocx)
                                            <a
                                                href="{{ route('cna.pdf', $last->id) }}"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                class="inline-flex items-center justify-center p-0.5 kp-focus focus:outline-none"
                                                aria-label="CNA {{ $last->nro_carta ?: '#'.$last->id }} (Aprobada) - Abrir PDF"
                                                title="CNA {{ $last->nro_carta ?: '#'.$last->id }} · Aprobada"
                                                data-cna-download="PDF"
                                            >
                                                <x-ui.pdf-icon class="size-5 shrink-0 transition-transform hover:scale-110 drop-shadow-sm" />
                                            </a>
                                        @elseif($isOnlyDocx)
                                            <a
                                                href="{{ route('cna.docx', $last->id) }}"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                class="inline-flex items-center justify-center p-1 text-blue-600 transition-colors hover:text-blue-700 kp-focus focus:outline-none"
                                                aria-label="CNA {{ $last->nro_carta ?: '#'.$last->id }} (Aprobada) - Descargar DOCX"
                                                title="CNA {{ $last->nro_carta ?: '#'.$last->id }} · Aprobada (DOCX)"
                                                data-cna-download="DOCX"
                                            >
                                                <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true" focusable="false">
                                                    <path d="M14 2.25H6.75A2.25 2.25 0 0 0 4.5 4.5v15a2.25 2.25 0 0 0 2.25 2.25h10.5A2.25 2.25 0 0 0 19.5 19.5V8.25L14 2.25Z" stroke-linecap="round" stroke-linejoin="round" />
                                                    <path d="M14 2.25v6h5.5" stroke-linecap="round" stroke-linejoin="round" />
                                                    <path d="m8 14 1.5 4 2.5-4 2.5 4 1.5-4" stroke-linecap="round" stroke-linejoin="round" />
                                                </svg>
                                            </a>
                                        @elseif($cnaRejected)
                                            <div class="flex flex-col items-center gap-1">
                                                <x-clientes.status-badge :status="$last->workflow_estado">Rechazada</x-clientes.status-badge>
                                                <x-cna.request-button
                                                    :dni="$dni"
                                                    :cuenta="$c->cuenta"
                                                    :operacion="$c->operacion"
                                                    :cosecha="$c->cosecha"
                                                    :entidad="$c->entidad"
                                                    :producto="$c->producto"
                                                    :pagos-count="$cnt"
                                                    :pagos-sum="$sum"
                                                    :moneda="$currency"
                                                />
                                            </div>
                                        @elseif($estado === 'preaprobada')
                                            <x-cna.waiting-state />
                                        @else
                                            <x-clientes.status-badge :status="$last->workflow_estado" />
                                        @endif
                                    @else
                                        <x-cna.request-button
                                            :dni="$dni"
                                            :cuenta="$c->cuenta"
                                            :operacion="$c->operacion"
                                            :cosecha="$c->cosecha"
                                            :entidad="$c->entidad"
                                            :producto="$c->producto"
                                            :pagos-count="$cnt"
                                            :pagos-sum="$sum"
                                            :moneda="$currency"
                                        />
                                    @endif
                                </x-tables.td>
                                <x-tables.td align="center">
                                    @php
                                        $ccdConfirmados = collect($c->ccdConfirmados ?? []);
                                    @endphp
                                    @if($ccdConfirmados->isNotEmpty())
                                        <div class="flex flex-wrap justify-center gap-1">
                                            @foreach($ccdConfirmados as $document)
                                                @php
                                                    $name = filled($document->pdf)
                                                        ? pathinfo((string) $document->pdf, PATHINFO_FILENAME)
                                                        : (($document->cosecha ? 'CCD '.$document->cosecha : 'CCD').' #'.$document->id);
                                                @endphp
                                                <a
                                                    href="{{ route('clientes.ccd.show', ['numdoc' => $dni, 'ccdCliente' => $document->id]) }}"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    class="inline-flex size-7 items-center justify-center rounded-md text-kp-secondary transition-colors hover:bg-kp-secondary-soft hover:text-kp-secondary-dark kp-focus"
                                                    title="Abrir {{ $name }}"
                                                    aria-label="Abrir {{ $name }}"
                                                >
                                                    <x-ui.registration-paper-icon class="size-5" />
                                                </a>
                                            @endforeach
                                        </div>
                                    @else
                                        <span class="text-slate-400" aria-label="Sin CCD confirmado para esta operación">—</span>
                                    @endif
                                </x-tables.td>
                                <x-tables.td>
                                    <div class="flex flex-col items-start gap-1">
                                        <x-ui.badge :variant="$cnt > 0 ? 'success' : 'neutral'">{{ $cnt }} {{ $cnt === 1 ? 'pago' : 'pagos' }}</x-ui.badge>
                                        @if($sum > 0)
                                            <span class="text-[10.5px] font-medium tabular-nums text-kp-muted">{{ \App\Support\Money::format($sum, $currency) }}</span>
                                        @endif
                                    </div>
                                </x-tables.td>
                            </tr>
                        @empty
                            <x-tables.empty-row colspan="10" message="Sin cuentas u operaciones registradas." />
                        @endforelse
                    </tbody>
                    @if($ccdDocs->isNotEmpty())
                        <tfoot>
                            <tr>
                                <td colspan="10" class="border-t border-kp-border bg-kp-surface-muted/50 px-3 py-2.5">
                                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                                        <span class="text-[11px] font-semibold uppercase tracking-[0.04em] text-slate-500">CCD sin operación verificada</span>
                                        <span class="text-[11px] text-kp-muted">La fuente no conserva una relación determinística con la cuenta.</span>
                                        <div class="flex flex-wrap items-center gap-1">
                                            @foreach($ccdDocs->sortBy('id') as $document)
                                                @php
                                                    $name = filled($document->pdf)
                                                        ? pathinfo((string) $document->pdf, PATHINFO_FILENAME)
                                                        : (($document->cosecha ? 'CCD '.$document->cosecha : 'CCD').' #'.$document->id);
                                                @endphp
                                                <a
                                                    href="{{ route('clientes.ccd.show', ['numdoc' => $dni, 'ccdCliente' => $document->id]) }}"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    class="inline-flex size-7 items-center justify-center rounded-md text-kp-secondary transition-colors hover:bg-kp-secondary-soft hover:text-kp-secondary-dark kp-focus"
                                                    title="Abrir {{ $name }}"
                                                    aria-label="Abrir {{ $name }}"
                                                >
                                                    <x-ui.registration-paper-icon class="size-5" />
                                                </a>
                                            @endforeach
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        </tfoot>
                    @endif
                </x-tables.table>

                <div class="border-t border-kp-border px-4 py-2 text-right text-[10.5px] text-kp-muted sm:hidden">
                    Desliza para ver más →
                </div>
            </x-clientes.action-panel>

            <x-clientes.payments-table :pagos="$pagos" :can-delete="$canDeletePagos" :dni="$dni" />

            <x-promesas.promise-history :promesas="$promesas" />

        </div>

        <x-promesas.payment-schedule />
        <x-promesas.create-modal :dni="$dni" />
        <x-cna.create-modal :dni="$dni" :titular="$titular" :auto-open="$cnaHasErrors" />
        <x-asignaciones.create-modal :dni="$dni" :auto-open="$errors->has('motivo')" />
    </x-layout.page-shell>
@endsection
