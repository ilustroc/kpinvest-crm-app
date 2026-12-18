<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CosechasFondosSeeder extends Seeder
{
    /** @var array<string, array{etiqueta:string,nombre_legal:string,cna_sufijo:?string,es_default:bool,cosechas:list<string>}> */
    private const CATALOG = [
        'FONDO_I' => [
            'etiqueta' => 'FONDO I',
            'nombre_legal' => 'FONDO ACREENCIA AREQUIPA',
            'cna_sufijo' => 'F',
            'es_default' => false,
            'cosechas' => ['BBVA3', 'BBVA4', 'BBVA5', 'BBVA6', 'CAJAAQP3'],
        ],
        'FONDO_II' => [
            'etiqueta' => 'FONDO II',
            'nombre_legal' => 'ACREENCIA II',
            'cna_sufijo' => 'F2',
            'es_default' => false,
            'cosechas' => ['BBVA7', 'BBVA8', 'CONFIANZA_5'],
        ],
        'KP_INVEST' => [
            'etiqueta' => 'KP INVEST SAC',
            'nombre_legal' => 'KP INVEST SAC',
            'cna_sufijo' => null,
            'es_default' => true,
            'cosechas' => [
                'BBVA1',
                'BBVA2',
                'CAJAAQP1',
                'CAJAAQP2',
                'CAJAAQP4',
                'CAJAAQP5',
                'COMPARTAMOS_1',
                'COMPARTAMOS_2',
                'COMPARTAMOS_3',
                'CONFIANZA',
                'CONFIANZA_2',
                'CONFIANZA_3',
                'CONFIANZA_4',
                'CONFIANZA_6',
                'CONFIANZA_7',
                'CONFIANZA_8',
                'CONFIANZA_9',
                'CONFIANZA_10',
                'CONFIANZA_11',
                'CONFIANZA_12',
                'SEMBRANDO',
                'WANDOO_1',
            ],
        ],
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            $now = now();
            $fundRows = [];

            foreach (self::CATALOG as $code => $definition) {
                $fundRows[] = [
                    'codigo' => $code,
                    'etiqueta' => $definition['etiqueta'],
                    'nombre_legal' => $definition['nombre_legal'],
                    'cna_sufijo' => $definition['cna_sufijo'],
                    'es_default' => $definition['es_default'],
                    'activo' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            DB::table('fondos')->upsert(
                $fundRows,
                ['codigo'],
                ['etiqueta', 'nombre_legal', 'cna_sufijo', 'es_default', 'activo', 'updated_at']
            );

            $fundIds = DB::table('fondos')
                ->whereIn('codigo', array_keys(self::CATALOG))
                ->pluck('id', 'codigo');
            $harvestRows = [];

            foreach (self::CATALOG as $code => $definition) {
                foreach ($definition['cosechas'] as $harvest) {
                    $harvestRows[] = [
                        'cosecha' => $harvest,
                        'fondo_id' => $fundIds->get($code),
                        'activo' => true,
                        'observacion' => 'Catálogo inicial CNA',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            DB::table('cosechas_fondos')->upsert(
                $harvestRows,
                ['cosecha'],
                ['fondo_id', 'activo', 'observacion', 'updated_at']
            );
        });
    }
}
