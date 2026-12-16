<?php

namespace App\Services;

use App\Models\Pago;
use App\Support\GestorNormalizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Database\Eloquent\Builder;

class PaymentReportService
{
    public function getFilteredQuery(array $filters): Builder
    {
        $qb = Pago::query();

        // Filtros de fecha
        if (!empty($filters['from']) && !empty($filters['to'])) {
            $qb->whereBetween('fecha', [$filters['from'], $filters['to']]);
        } elseif (!empty($filters['from'])) {
            $qb->where('fecha', '>=', $filters['from']);
        } elseif (!empty($filters['to'])) {
            $qb->where('fecha', '<=', $filters['to']);
        }

        // Filtros de selección múltiple (Gestor, Cosecha, Entidad)
        foreach (['gestor', 'cosecha', 'entidad'] as $key) {
            $selected = $key === 'gestor'
                ? $this->normGestorSel($filters[$key] ?? [])
                : $this->normSel($filters[$key] ?? []);
            if (!empty($selected)) {
                $qb->whereIn($key, $selected);
            }
        }

        // Búsqueda de texto (Q)
        $q = trim($filters['q'] ?? '');
        if ($q !== '') {
            $qb->where(function ($qq) use ($q) {
                if (ctype_digit($q)) {
                    $qq->where('dni', $q)->orWhere('dni', 'like', "%{$q}%");
                } else {
                    $qq->where('nombre_cliente', 'like', "%{$q}%");
                }
            });
        }

        return $qb;
    }

    public function getFacets(array $filters): array
    {
        $key = 'rpt_pagos_facets_v3:' . md5(json_encode($filters));

        return Cache::remember($key, 120, function () use ($filters) {
            return [
                'gestores'  => $this->fetchFacet('gestor', $filters),
                'cosechas'  => $this->fetchFacet('cosecha', $filters),
                'entidades' => $this->fetchFacet('entidad', $filters),
            ];
        });
    }

    private function fetchFacet(string $field, array $filters): array
    {
        // Para cascada: ignoramos el filtro del propio campo que estamos listando
        $tempFilters = $filters;
        unset($tempFilters[$field]);

        $values = $this->getFilteredQuery($tempFilters)
            ->whereNotNull($field)
            ->where($field, '<>', '')
            ->select($field)
            ->distinct()
            ->orderBy($field)
            ->pluck($field);

        if ($field === 'gestor') {
            return $values
                ->map(fn ($value) => GestorNormalizer::normalize((string) $value))
                ->filter()
                ->unique(fn (string $value) => GestorNormalizer::key($value))
                ->sort(SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->all();
        }

        return $values->values()->all();
    }

    private function normSel(array $arr): array
    {
        return array_values(array_filter(array_map('trim', $arr), fn($v) => $v !== ''));
    }

    private function normGestorSel(array $arr): array
    {
        $normalized = [];
        foreach ($arr as $item) {
            $clean = GestorNormalizer::normalize($item === null ? null : (string) $item);
            if ($clean !== null) {
                $normalized[GestorNormalizer::key($clean)] = $clean;
            }
        }

        return array_values($normalized);
    }
}
