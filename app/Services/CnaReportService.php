<?php

namespace App\Services;

use App\Services\Cartera\CosechaFondoResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CnaReportService
{
    private string $tCna = 'cna_solicitudes';

    private string $tCli = 'clientes_cuentas';

    private string $tUsr = 'users';

    public function __construct(private readonly CosechaFondoResolver $funds) {}

    public function getFilteredQuery(array $filters)
    {
        $fechaBaseSql = $this->fechaBaseSql();
        $fondoSql = $this->funds->sqlClassificationExpression('cna.nro_carta');

        $qb = DB::table("{$this->tCna} as cna")
            ->leftJoin(DB::raw("JSON_TABLE(
                CASE
                    WHEN JSON_VALID(cna.operaciones) THEN
                        CASE JSON_TYPE(cna.operaciones)
                            WHEN 'ARRAY' THEN cna.operaciones
                            WHEN 'STRING' THEN JSON_ARRAY(JSON_UNQUOTE(cna.operaciones))
                            ELSE JSON_ARRAY(cna.operaciones)
                        END
                    ELSE JSON_ARRAY(cna.operaciones)
                END,
                '$[*]' COLUMNS (ordinal FOR ORDINALITY, operacion VARCHAR(50) PATH '$')
            ) as op"), function ($j) {
                $j->whereRaw('1 = 1');
            })
            ->leftJoin("{$this->tCli} as cc", function ($j) {
                $j->whereRaw('cc.id = (SELECT MIN(cc_match.id) FROM clientes_cuentas AS cc_match WHERE cc_match.numdoc = cna.numdoc AND cc_match.operacion = op.operacion)');
            })
            ->leftJoin("{$this->tUsr} as u_crea", 'u_crea.id', '=', 'cna.user_id')
            ->leftJoin("{$this->tUsr} as u_pre", 'u_pre.id', '=', 'cna.pre_aprobado_por')
            ->leftJoin("{$this->tUsr} as u_apr", 'u_apr.id', '=', 'cna.aprobado_por');

        $qb->selectRaw("
            cna.id,
            cna.numdoc as documento,
            cna.titular as cliente,
            COALESCE(cc.entidad,'') as entidad,
            cna.nro_carta as cna_nro,
            DATE_FORMAT(cna.aprobado_at, '%Y-%m-%d %H:%i:%s') as cna_fec,
            {$fondoSql} as fondo_inv,
            DATE_FORMAT(cna.fecha_pago_realizado, '%Y-%m') as anio_mes,
            cna.monto_pagado as cna_imp,
            COALESCE(cc.cuenta, '') as nro_cuenta,
            COALESCE(op.operacion, '') as nro_operacion,
            COALESCE(u_crea.name, CAST(cna.user_id AS CHAR)) as gestor,
            COALESCE(u_pre.name,  CAST(cna.pre_aprobado_por AS CHAR)) as gen_gestor,
            COALESCE(u_apr.name,  CAST(cna.aprobado_por AS CHAR)) as apr_gestor,
            COALESCE(cna.workflow_estado, '') as estado
        ");

        // Filtros de fecha
        if (! empty($filters['from'])) {
            $qb->whereDate(DB::raw($fechaBaseSql), '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $qb->whereDate(DB::raw($fechaBaseSql), '<=', $filters['to']);
        }
        if (! empty($filters['documento'])) {
            $qb->where('cna.numdoc', 'like', '%'.trim((string) $filters['documento']).'%');
        }

        // Filtros Multiselect
        if (! empty($filters['estado'])) {
            $qb->whereIn('cna.workflow_estado', (array) $filters['estado']);
        }
        if (! empty($filters['gestor'])) {
            $qb->whereIn('u_crea.name', (array) $filters['gestor']);
        }
        if (! empty($filters['entidad'])) {
            $qb->whereIn('cc.entidad', (array) $filters['entidad']);
        }

        return $qb;
    }

    public function getFacets(array $filters): array
    {
        $key = 'rpt_cna_facets_v3:'.md5(json_encode($filters));

        return Cache::remember($key, 120, function () use ($filters) {
            return [
                'estados' => $this->fetchFacet('cna.workflow_estado', $filters),
                'gestores' => $this->fetchFacet('u_crea.name', $filters),
                'entidades' => $this->fetchFacet('cc.entidad', $filters),
            ];
        });
    }

    private function fetchFacet(string $field, array $filters): array
    {
        $tempFilters = $filters;
        $cleanField = last(explode('.', $field));
        unset($tempFilters[$cleanField]);

        return $this->getFilteredQuery($tempFilters)
            ->whereNotNull($field)->where($field, '<>', '')
            ->select($field)->distinct()->orderBy($field)
            ->pluck($cleanField)->values()->all();
    }

    private function fechaBaseSql(): string
    {
        return 'COALESCE(cna.aprobado_at, cna.created_at)';
    }
}
