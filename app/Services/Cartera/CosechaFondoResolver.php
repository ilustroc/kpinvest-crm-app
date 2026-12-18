<?php

namespace App\Services\Cartera;

use App\Models\Fondo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

class CosechaFondoResolver
{
    /** @var Collection<int, Fondo>|null */
    private ?Collection $funds = null;

    /** @var array<string, Fondo>|null */
    private ?array $harvestMap = null;

    public static function normalizeCosecha(?string $cosecha): ?string
    {
        if ($cosecha === null) {
            return null;
        }

        $withoutBom = preg_replace('/\x{FEFF}+/u', '', $cosecha) ?? $cosecha;
        $collapsed = preg_replace('/[\p{Z}\s]+/u', ' ', $withoutBom) ?? $withoutBom;
        $normalized = mb_strtoupper(trim($collapsed), 'UTF-8');

        return $normalized === '' ? null : $normalized;
    }

    public function resolveByCosecha(?string $cosecha): Fondo
    {
        $normalized = self::normalizeCosecha($cosecha);
        $fondo = $normalized === null ? null : $this->harvestMap()[$normalized] ?? null;

        if ($fondo instanceof Fondo) {
            return $fondo;
        }

        Log::warning('Cosecha no registrada en el catálogo de fondos; se aplicó el fondo predeterminado.', [
            'cosecha_raw' => $cosecha,
            'cosecha_normalizada' => $normalized,
        ]);

        return $this->defaultFondo();
    }

    public function findByCosecha(?string $cosecha): ?Fondo
    {
        $normalized = self::normalizeCosecha($cosecha);

        return $normalized === null ? null : $this->harvestMap()[$normalized] ?? null;
    }

    public function resolveByCnaNumber(?string $nroCarta): Fondo
    {
        $number = trim((string) $nroCarta);

        foreach ($this->fundsBySuffixLength() as $fondo) {
            if ($fondo->cna_sufijo !== null && str_ends_with($number, $fondo->cna_sufijo)) {
                return $fondo;
            }
        }

        return $this->defaultFondo();
    }

    public function resolveByLegalName(string $legalName): Fondo
    {
        $normalized = mb_strtoupper(trim($legalName), 'UTF-8');
        $fondo = $this->funds()->first(
            fn (Fondo $item): bool => mb_strtoupper($item->nombre_legal, 'UTF-8') === $normalized
        );

        return $fondo ?? $this->defaultFondo();
    }

    public function defaultFondo(): Fondo
    {
        $fondo = $this->funds()->firstWhere('es_default', true);

        if (! $fondo instanceof Fondo) {
            throw new RuntimeException('El catálogo no tiene un fondo activo marcado como predeterminado.');
        }

        return $fondo;
    }

    /** @return list<string> */
    public function activeSuffixes(): array
    {
        return $this->fundsBySuffixLength()
            ->pluck('cna_sufijo')
            ->filter(fn (mixed $suffix): bool => is_string($suffix) && $suffix !== '')
            ->values()
            ->all();
    }

    /**
     * Expresión correlacionada y portable entre MySQL 8 y MariaDB.
     * El nombre de columna solo acepta identificadores internos validados.
     */
    public function sqlClassificationExpression(string $column, string $field = 'nombre_legal'): string
    {
        if (! in_array($field, ['codigo', 'etiqueta', 'nombre_legal'], true)) {
            throw new InvalidArgumentException('Campo de fondo no permitido para la clasificación SQL.');
        }

        $qualifiedColumn = $this->quoteQualifiedIdentifier($column);
        $quotedField = "`{$field}`";

        return "COALESCE(
            (SELECT f_suffix.{$quotedField}
             FROM fondos AS f_suffix
             WHERE f_suffix.activo = 1
               AND f_suffix.cna_sufijo IS NOT NULL
               AND RIGHT({$qualifiedColumn}, CHAR_LENGTH(f_suffix.cna_sufijo)) = f_suffix.cna_sufijo
             ORDER BY CHAR_LENGTH(f_suffix.cna_sufijo) DESC, f_suffix.id ASC
             LIMIT 1),
            (SELECT f_default.{$quotedField}
             FROM fondos AS f_default
             WHERE f_default.activo = 1 AND f_default.es_default = 1
             ORDER BY f_default.id ASC
             LIMIT 1)
        )";
    }

    public function flushCache(): void
    {
        $this->funds = null;
        $this->harvestMap = null;
    }

    /** @return Collection<int, Fondo> */
    private function funds(): Collection
    {
        return $this->funds ??= Fondo::query()
            ->where('activo', true)
            ->with(['cosechas' => fn ($query) => $query->where('activo', true)])
            ->orderByDesc('es_default')
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, Fondo> */
    private function fundsBySuffixLength(): Collection
    {
        return $this->funds()
            ->filter(fn (Fondo $fondo): bool => is_string($fondo->cna_sufijo) && $fondo->cna_sufijo !== '')
            ->sortByDesc(fn (Fondo $fondo): int => mb_strlen($fondo->cna_sufijo, 'UTF-8'))
            ->values();
    }

    /** @return array<string, Fondo> */
    private function harvestMap(): array
    {
        if ($this->harvestMap !== null) {
            return $this->harvestMap;
        }

        $map = [];

        foreach ($this->funds() as $fondo) {
            foreach ($fondo->cosechas as $harvest) {
                $map[$harvest->cosecha] = $fondo;
            }
        }

        return $this->harvestMap = $map;
    }

    private function quoteQualifiedIdentifier(string $identifier): string
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $identifier)) {
            throw new InvalidArgumentException('Identificador SQL no permitido.');
        }

        return collect(explode('.', $identifier))
            ->map(fn (string $part): string => "`{$part}`")
            ->implode('.');
    }
}
