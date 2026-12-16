<?php

namespace App\Support;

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
}
