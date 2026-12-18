<?php

namespace App\Models;

use App\Services\Cartera\CosechaFondoResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class CosechaFondo extends Model
{
    protected $table = 'cosechas_fondos';

    protected $fillable = [
        'cosecha',
        'fondo_id',
        'activo',
        'observacion',
    ];

    protected $casts = [
        'activo' => 'boolean',
    ];

    public function fondo(): BelongsTo
    {
        return $this->belongsTo(Fondo::class);
    }

    public function setCosechaAttribute(mixed $value): void
    {
        $normalized = CosechaFondoResolver::normalizeCosecha(is_string($value) ? $value : null);

        if ($normalized === null) {
            throw new InvalidArgumentException('La cosecha no puede quedar vacía después de normalizarse.');
        }

        $this->attributes['cosecha'] = $normalized;
    }
}
