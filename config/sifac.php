<?php

return [
    // Timbrado de CFDI: «pruebas» simula el timbre (sin validez fiscal) hasta que se conecte un PAC
    'timbrado' => env('SIFAC_TIMBRADO', 'pruebas'),
];
