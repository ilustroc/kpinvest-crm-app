<?php

namespace App\Services\Cna;

use App\Models\Fondo;
use App\Services\Cartera\CosechaFondoResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CnaNumberingService
{
    public function __construct(private readonly CosechaFondoResolver $resolver) {}

    public function fondoFromAccountRows(Collection $rows): Fondo
    {
        $cosechaRef = $rows->pluck('cosecha')
            ->map(fn (mixed $value): ?string => CosechaFondoResolver::normalizeCosecha(is_string($value) ? $value : null))
            ->filter()
            ->countBy()
            ->sortDesc()
            ->keys()
            ->first();

        return $this->resolver->resolveByCosecha(is_string($cosechaRef) ? $cosechaRef : null);
    }

    public function originFromAccountRows(Collection $rows): ?string
    {
        return $this->fondoFromAccountRows($rows)->nombre_legal;
    }

    public function originFromCosecha(?string $cosecha): ?string
    {
        return $this->resolver->resolveByCosecha($cosecha)->nombre_legal;
    }

    public function seriesConfig(string $origin): array
    {
        return $this->seriesConfigForFondo($this->resolver->resolveByLegalName($origin));
    }

    public function seriesConfigForFondo(Fondo $fondo): array
    {
        $suffix = $fondo->cna_sufijo ?? '';
        $relativeTemplate = config("fondos.cna_templates.{$fondo->codigo}")
            ?? config('fondos.cna_templates.'.Fondo::KP_INVEST);

        return [
            'serie' => $suffix !== '' ? $suffix : 'KPI',
            'suffix' => $suffix,
            'template' => storage_path((string) $relativeTemplate),
        ];
    }

    public function fondoFromCnaNumber(?string $nroCarta): Fondo
    {
        return $this->resolver->resolveByCnaNumber($nroCarta);
    }

    public function nextCartaForSerie(string $serie, string $suffix): array
    {
        DB::table('cna_solicitudes')->lockForUpdate()->get();

        $query = DB::table('cna_solicitudes')
            ->selectRaw('MAX(CAST(LEFT(nro_carta,6) AS UNSIGNED)) as m');

        if ($suffix !== '') {
            $query->where('nro_carta', 'like', "%{$suffix}");
        } else {
            foreach ($this->resolver->activeSuffixes() as $catalogSuffix) {
                $query->where('nro_carta', 'not like', "%{$catalogSuffix}");
            }
        }

        $max = $query->value('m');
        $correlative = (int) ($max ?: 0) + 1;
        $number = str_pad((string) $correlative, 6, '0', STR_PAD_LEFT).$suffix;

        return [
            'corr' => $correlative,
            'nro' => $number,
        ];
    }
}
