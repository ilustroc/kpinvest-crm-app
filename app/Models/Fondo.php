<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Fondo extends Model
{
    public const FONDO_I = 'FONDO_I';

    public const FONDO_II = 'FONDO_II';

    public const KP_INVEST = 'KP_INVEST';

    protected $fillable = [
        'codigo',
        'etiqueta',
        'nombre_legal',
        'cna_sufijo',
        'es_default',
        'activo',
    ];

    protected $casts = [
        'es_default' => 'boolean',
        'activo' => 'boolean',
    ];

    public function cosechas(): HasMany
    {
        return $this->hasMany(CosechaFondo::class);
    }
}
