<?php

use App\Models\Fondo;

return [
    'cna_templates' => [
        Fondo::FONDO_I => 'app/templates/cna_fondo_acreencia_arequipa.docx',
        Fondo::FONDO_II => 'app/templates/cna_fondo_acreencia_arequipa_2.docx',
        Fondo::KP_INVEST => 'app/templates/cna_kpinvest.docx',
    ],
];
