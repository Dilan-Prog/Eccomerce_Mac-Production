<?php

/*
 * Bóveda: documentación importada de Obsidian (clientes y técnica) + API privada para n8n.
 * Ver docs/boveda/01-diseno.md.
 */
return [

    // Carpetas que nunca se importan (en cualquier nivel).
    'excluir_carpetas' => ['.obsidian', '_sistema', 'Plantillas', '.trash'],

    // Una nota es sensible (se importa con indexar=false y la API nunca la devuelve) si su ruta
    // coincide con alguno de estos patrones. Sin \b a propósito: "Mobile_Station_Pricing_eop".
    // No incluir "cotización": marcaría las notas "Herramientas de Cotizacion" (programas de cálculo).
    'patrones_sensibles' => [
        '/price\s*(list|book)|pricing|price\s+communication|hoja\s+de\s+precios|lista\s+de\s+precios/iu',
    ],

    // Rutas exactas (relativas, sin .md) que se marcan sensibles: cotizaciones con datos de clientes.
    'rutas_sensibles' => [
        '80 Texto de manuales/GUIAS DE SELECCION HPS - quimicalderas - 0083',
        '80 Texto de manuales/Bray - MAC DEL NORTE PMS-210219-MTY',
    ],

    // Carpetas en el servidor desde donde el panel puede reimportar (Importar / Exportar).
    // Si están vacías, el panel solo muestra el comando artisan.
    'rutas' => [
        'clientes' => env('BOVEDA_RUTA_CLIENTES'),
        'tecnica' => env('BOVEDA_RUTA_TECNICA'),
    ],

    // Exportación a Obsidian: carpeta temporal para armar el .zip.
    'exportar_dir' => storage_path('app/boveda/exportar'),

    'api' => [
        'limite_busqueda' => 8,
        'limite_busqueda_max' => 25,
        'longitud_fragmento' => 600,
        'por_minuto' => 300,
    ],
];
