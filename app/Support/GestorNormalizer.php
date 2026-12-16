<?php

namespace App\Support;

use App\Services\Panel\PanelDashboardService;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class GestorNormalizer
{
    /**
     * Normaliza un nombre de gestor preservando acentos, caracteres válidos y mayúsculas/minúsculas.
     *
     * - Elimina BOM UTF-8 (U+FEFF) frecuente al importar CSV/Excel.
     * - Reemplaza U+00A0, cualquier separador Unicode (\p{Z}) y espacios/tabulaciones/saltos (\s)
     *   por un único espacio ASCII (0x20).
     * - Recorta espacios iniciales y finales.
     * - Devuelve null para valores nulos o vacíos tras la normalización.
     */
    public static function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        // Remover BOM UTF-8 (U+FEFF) frecuente al inicio de archivos/celdas CSV/Excel
        $clean = preg_replace('/\x{FEFF}+/u', '', $value);
        if ($clean === null) {
            $clean = $value;
        }

        // Reemplazar U+00A0, separadores Unicode (\p{Z}) y whitespace ASCII (\s) por un solo espacio ASCII
        $collapsed = preg_replace('/[\p{Z}\s]+/u', ' ', $clean);
        if ($collapsed === null) {
            $collapsed = $clean;
        }

        $trimmed = trim($collapsed);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Normaliza para visualización en tablas/rankings, aplicando un marcador por defecto si queda vacío.
     */
    public static function normalizeForDisplay(?string $value, string $fallback = '—'): string
    {
        return self::normalize($value) ?? $fallback;
    }

    /**
     * Clave canónica estable para agrupación/deduplicación en PHP.
     *
     * Unifica únicamente separadores Unicode/espacios y capitalización (UTF-8 lowercase),
     * conservando acentos para no realizar coincidencias aproximadas ni replicar
     * reglas de equivalencia de acentos propias de utf8mb4_unicode_ci.
     */
    public static function key(?string $value): string
    {
        $normalized = self::normalize($value);

        if ($normalized === null) {
            return '';
        }

        return mb_strtolower($normalized, 'UTF-8');
    }

    /**
     * Indica si el valor requiere normalización (comparación binaria estricta).
     */
    public static function needsNormalization(?string $value): bool
    {
        if ($value === null) {
            return false;
        }

        return $value !== self::normalize($value);
    }

    /**
     * Representación hexadecimal en mayúsculas para auditoría técnica.
     */
    public static function toHex(?string $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        return strtoupper(bin2hex($value));
    }

    /**
     * Aplica el aislamiento de pagos para un usuario con rol asesor bajo política fail-closed.
     *
     * - Si el nombre es nulo, vacío o solo espacios/Unicode: aplica `1 = 0` (0 resultados).
     * - Nunca reescribe la identidad de autorización mediante normalización de presentación.
     * - Si existe otro usuario en `users` que colisiona por collation SQL (`utf8mb4_unicode_ci`,
     *   incluidos acentos) o por clave normalizada (`ASESOR PRUEBA` vs `ASESOR  PRUEBA`),
     *   restringe con comparación binaria estricta (`BINARY gestor = ?`) para impedir fugas entre usuarios.
     */
    public static function applyAsesorScope(EloquentBuilder|QueryBuilder $query, mixed $user, string $column = 'gestor'): void
    {
        $rawName = trim((string) ($user->name ?? ''));
        $normalized = self::normalize($rawName);

        if ($rawName === '' || $normalized === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        // Identidad ambigua: dos usuarios distintos con el mismo users.name exacto -> fail-closed
        if (self::hasExactBinaryUserCollision($user, $rawName)) {
            $query->whereRaw('1 = 0');

            return;
        }

        if (self::hasUserIdentityCollision($user, $rawName, $normalized)) {
            $query->whereRaw("BINARY {$column} = ?", [$rawName]);

            return;
        }

        $query->where($column, $rawName);
    }

    /**
     * Detecta si existe otro usuario distinto con exactamente el mismo `users.name` (comparación binaria).
     */
    public static function hasExactBinaryUserCollision(mixed $user, string $rawName): bool
    {
        $userId = $user->id ?? null;

        return DB::table('users')
            ->when($userId !== null, fn ($q) => $q->where('id', '<>', $userId))
            ->whereRaw('BINARY TRIM(name) = ?', [$rawName])
            ->exists();
    }

    /**
     * Normaliza un gestor antes de persistir (Pago / PagosImport), impidiendo atribución ambigua
     * si la transformación colisiona entre usuarios distintos registrados en `users`.
     *
     * @throws \DomainException
     */
    public static function normalizeForPersistence(?string $value): ?string
    {
        $normalized = self::normalize($value);

        if ($normalized === null || $value === $normalized) {
            return $normalized;
        }

        $targetKey = self::key($normalized);
        $matchingUsers = [];

        foreach (DB::table('users')->whereNotNull('name')->select(['id', 'name'])->get() as $u) {
            $userName = trim((string) $u->name);
            if ($userName !== '' && self::key($userName) === $targetKey) {
                $matchingUsers[(int) $u->id] = $userName;
            }
        }

        if (count($matchingUsers) > 1) {
            throw new \DomainException(
                "Conflicto de normalización en gestor: el valor '{$value}' es ambiguo entre usuarios distintos (".implode(', ', array_unique(array_values($matchingUsers))).').'
            );
        }

        return $normalized;
    }

    /**
     * Detecta si existe otro usuario distinto en `users` cuya identidad colisiona con `$rawName`
     * ya sea por collation SQL (`utf8mb4_unicode_ci`) o por clave normalizada.
     */
    public static function hasUserIdentityCollision(mixed $user, string $rawName, string $normalized): bool
    {
        $userId = $user->id ?? null;

        // 1. Colisión directa en SQL (incluye equivalencias de collation utf8mb4_unicode_ci como acentos y U+00A0)
        $sqlCollision = DB::table('users')
            ->when($userId !== null, fn ($q) => $q->where('id', '<>', $userId))
            ->where(function ($q) use ($rawName, $normalized) {
                $q->where('name', $rawName);
                if ($normalized !== $rawName) {
                    $q->orWhere('name', $normalized);
                }
            })
            ->exists();

        if ($sqlCollision) {
            return true;
        }

        // 2. Colisión por clave normalizada PHP (ej. "ASESOR PRUEBA" vs "ASESOR  PRUEBA")
        $targetKey = self::key($normalized);
        $otherNames = DB::table('users')
            ->when($userId !== null, fn ($q) => $q->where('id', '<>', $userId))
            ->whereNotNull('name')
            ->pluck('name');

        foreach ($otherNames as $otherName) {
            if (self::key((string) $otherName) === $targetKey) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resuelve todas las variantes históricas exactas en `pagos.gestor` que corresponden
     * a los gestores seleccionados (uso exclusivo para filtros administrativos, nunca para autorización).
     *
     * Evita aplicar funciones SQL sobre `pagos.gestor` en `WHERE`, devolviendo una lista exacta
     * compatible con `WHERE gestor IN (...)`.
     *
     * @param  array<int, string>  $selectedGestores
     * @return array<int, string>
     */
    public static function resolveHistoricalVariants(array $selectedGestores): array
    {
        $targetKeys = [];
        $fallbackValues = [];

        foreach ($selectedGestores as $item) {
            $clean = self::normalize($item === null ? null : (string) $item);
            if ($clean !== null) {
                $targetKeys[self::key($clean)] = true;
                $fallbackValues[$clean] = $clean;
            }
        }

        if (empty($targetKeys)) {
            return [];
        }

        $variantsByKey = self::cachedDistinctGestorVariants();
        $resolved = [];

        foreach (array_keys($targetKeys) as $key) {
            foreach ($variantsByKey[$key] ?? [] as $rawVariant) {
                $resolved[$rawVariant] = $rawVariant;
            }
        }

        if (empty($resolved)) {
            return array_values($fallbackValues);
        }

        return array_values($resolved);
    }

    /**
     * Resuelve variantes históricas exactas en `pagos.gestor` cuyo nombre normalizado
     * contiene `$needle` (uso exclusivo para filtro administrativo de búsqueda en dashboard).
     *
     * @return array<int, string>
     */
    public static function resolveHistoricalVariantsContaining(string $needle): array
    {
        $needleKey = self::key($needle);
        if ($needleKey === '') {
            return [];
        }

        $variantsByKey = self::cachedDistinctGestorVariants();
        $resolved = [];

        foreach ($variantsByKey as $canonicalKey => $rawVariants) {
            if (str_contains($canonicalKey, $needleKey)) {
                foreach ($rawVariants as $rawVariant) {
                    $resolved[$rawVariant] = $rawVariant;
                }
            }
        }

        return array_values($resolved);
    }

    /**
     * Mapa cacheado por versión de dashboard: canonicalKey => list of exact raw `pagos.gestor` values.
     *
     * @return array<string, array<int, string>>
     */
    private static function cachedDistinctGestorVariants(): array
    {
        $version = (int) Cache::get(PanelDashboardService::CACHE_VERSION_KEY, 1);
        $cacheKey = "pagos_gestor_variants_v{$version}";

        return Cache::remember($cacheKey, 120, function () {
            $rawValues = DB::table('pagos')
                ->whereNotNull('gestor')
                ->where('gestor', '<>', '')
                ->select('gestor')
                ->distinct()
                ->pluck('gestor');

            $grouped = [];
            foreach ($rawValues as $raw) {
                $rawStr = (string) $raw;
                $key = self::key($rawStr);
                if ($key === '') {
                    continue;
                }
                $grouped[$key][$rawStr] = $rawStr;
            }

            return array_map('array_values', $grouped);
        });
    }
}
