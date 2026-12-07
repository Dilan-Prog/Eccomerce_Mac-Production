/*!
 * familias.js — Cómo se agrupan y se presentan los productos en el catálogo.
 * Esto es lo ÚNICO que se edita a mano. Los productos (los activos del sitio) llegan solos
 * desde la base de datos del sitio (window.MDN_FUENTE).
 *
 * Cada producto entra en la PRIMERA familia cuya regla coincida:
 *   si.marca        nombre exacto de la marca en la BD
 *   si.categoria    lista de categorías (BD)
 *   si.subcategoria lista de subcategorías (BD)
 *   si.familia      lista de categorías de tercer nivel (child_categories en la BD, p. ej. "UDC 1200")
 *   si.nombre       expresión regular sobre "nombre + modelo"
 * Un producto que no coincide con ninguna regla igual sale: se crea una familia automática
 * con su subcategoría (o su categoría) como título.
 *
 * heroe: expresión regular para elegir el producto destacado (si tiene foto)
 * Presentación:  tema  navy · deep · steel · light      textura  grid · circuit · spark · flame
 *
 * Las listas aceptan también los nombres viejos de categorías (antes de la reorganización de 2026)
 * para que el folleto no se desarme si en algún momento conviven.
 */
window.MDN_CONFIG = {
  sitio: 'https://www.macdelnorte.com',
  whatsapp: '528135825559',
  logo: 'https://macdelnorte.com/uploads/logo/webp-horizontal.webp',
  qrTienda: 'img/qr-tienda.svg',
  qrWhatsapp: 'img/qr-whatsapp.svg',
  // Páginas de separador para marcas con al menos este número de productos
  minimoSeparador: 20,
  // Máximo de modelos por bloque: hoja completa, media hoja
  capacidad: { L: 48, M: 20 },
  // Familias cuyo producto principal (con foto) sale en el collage de la portada, en este orden
  portada: ['udc2800', 'hc900', 'masterlogic', 'limit', 'dc1200', 'mm', 'vfd', 'flama'],
  // Orden en que aparecen las familias dentro de cada marca (las que no estén aquí van al final).
  // El orden también acomoda las familias chicas para que no quede una hoja casi vacía.
  ordenFamilias: [
    // Honeywell
    'dc1000', 'dc1200', 'udc2800', 'udcadv', 'hc900', 'masterlogic', 'ceplc', 'vfd',
    'flama', 'amp', 'press', 'combustion', 'display', 'act', 'hcir', 'video', 'instr', 'gas', 'valv', 'microh',
    // CNTD
    'limit', 'microc', 'relev', 'prox', 'timer',
    // DLine
    'dl-acero', 'dl-inox', 'dl-hierro', 'dl-esfera', 'dl-petrolera', 'dl-check', 'dl-aguja',
    // Maxon
    'mx-acc', 'mx-electrodos',
    // McDonnell & Miller y Mac del Norte
    'mm', 'mdntermo', 'mdnswitch', 'maleta',
    // Marcas chicas
    'eclipse', 'elster', 'krom'
  ],

  // Orden de las marcas en el catálogo (las que no estén aquí van al final)
  marcas: [
    { bd: 'Honeywell', nombre: 'Honeywell', tema: 'deep', logo: 'https://www.macdelnorte.com/uploads/images-media_6a676e02dd33a.webp',
      frase: 'Distribuidor autorizado. Control, automatización y combustión con entrega desde Monterrey.', estrella: 'udc2800' },
    { bd: 'CNTD Electric Technology', nombre: 'CNTD Electric Technology', tema: 'steel',
      frase: 'Interruptores, sensores y relevadores para máquinas, bandas y tableros.', estrella: 'limit' },
    { bd: 'DLine', nombre: 'DLine', tema: 'steel',
      frase: 'Válvulas industriales de compuerta, globo, check, esfera y mariposa.', estrella: 'dl-acero' },
    { bd: 'Maxon', nombre: 'Maxon', tema: 'deep',
      frase: 'Refacciones, electrodos y sensores de flama para quemadores industriales.', estrella: 'mx-electrodos' },
    { bd: 'McDonnell & Miller', nombre: 'McDonnell & Miller', frase: 'Controles de nivel y flujo para calderas.', estrella: 'mm' },
    { bd: 'Mac Del Norte', nombre: 'Mac del Norte', frase: 'Termopares, RTD, switches y equipo de demostración de marca propia.', estrella: 'mdntermo' },
    { bd: 'Eclipse', nombre: 'Eclipse', frase: 'Combustión industrial: actuadores, válvulas y sensores de flama.', estrella: 'eclipse' },
    { bd: 'Elster', nombre: 'Elster', frase: 'Medición de gas.', estrella: 'elster' },
    { bd: 'Krom Schoder', nombre: 'Kromschröder', frase: 'Medición y control de gas.', estrella: 'krom' }
  ],

  // Nombre bonito de las categorías de la BD (sin acentos en la BD)
  categorias: {
    'Instrumentacion': 'Instrumentación', 'Automatizacion y Control': 'Automatización y Control', 'Combustion FSG': 'Combustión FSG',
    'Combustion y Gas': 'Combustión y Gas', 'Valvulas': 'Válvulas', 'VideoRegistradores': 'Videoregistradores',
    'McDonnell & Miller': 'Control de calderas'
  },

  familias: [
    // ---------- Honeywell · plataformas que se reconocen por el modelo (van primero: algunas están mal categorizadas) ----------
    { id: 'hcir', si: { marca: 'Honeywell', nombre: '(^|\\s)HCIR' }, titulo: 'Pantallas HMI', pestana: 'Pantallas HMI', frase: 'Interfaces de operador táctiles de 7 a 15 pulgadas', tema: 'steel', textura: 'grid' },
    { id: 'masterlogic', si: { marca: 'Honeywell', nombre: '(^|\\s)(2ML[A-Z]|ML[EFIU]-|HTK-ML)|master ?logic' }, titulo: 'MasterLogic PLC', heroe: 'CPU', frase: 'PLC modular ML200 y ML50: CPU, bases, E/S y comunicación', tema: 'deep', textura: 'grid' },
    { id: 'hc900', si: { marca: 'Honeywell', nombre: '(^|\\s)(900[A-Z0-9]{2,}-|HTK-HC)|HC ?900' }, titulo: 'ControlEdge HC900', heroe: '^900C', pestana: 'ControlEdge HC900 / 900',
      frase: 'Controlador híbrido para lazos, lógica y seguridad SIL 2', tema: 'navy', textura: 'circuit' },
    { id: 'hc900', si: { marca: 'Honeywell', familia: ['HC900'] } },
    { id: 'masterlogic', si: { marca: 'Honeywell', subcategoria: ['Master Logic'] } },
    { id: 'hcir', si: { marca: 'Honeywell', subcategoria: ['HMI'] } },
    // ---------- Honeywell · Controladores ----------
    { id: 'dc1000', si: { marca: 'Honeywell', familia: ['UDC 1000'] }, titulo: 'UDC 1000', kicker: 'Antes DC1000', frase: 'Control de temperatura compacto 1/32 a 1/4 DIN', tema: 'navy', textura: 'circuit' },
    { id: 'dc1000', si: { marca: 'Honeywell', subcategoria: ['DC1000'] } },
    { id: 'dc1200', si: { marca: 'Honeywell', familia: ['UDC 1200'] }, titulo: 'UDC 1200', kicker: 'Antes DC1200', frase: 'El controlador PID más vendido', tema: 'deep', textura: 'circuit' },
    { id: 'dc1200', si: { marca: 'Honeywell', subcategoria: ['DC1200'] } },
    { id: 'udc2800', si: { marca: 'Honeywell', familia: ['UDC 2800'] }, titulo: 'UDC 2800', frase: 'Pantalla grande, PID universal y comunicación Modbus', tema: 'light', textura: 'grid' },
    { id: 'udc2800', si: { marca: 'Honeywell', subcategoria: ['UDC 2800'] } },
    { id: 'udcadv', si: { marca: 'Honeywell', subcategoria: ['Controladores 1/4 DIN (96 x 96 mm)', 'Controladores 1/8 DIN (48 x 96 mm)', 'Programadores'] },
      titulo: 'UDC / DCP', kicker: 'Controladores avanzados', pestana: 'UDC 1700 · 2500 · 3200 · 3500 · DCP',
      frase: 'Lazos múltiples, programadores de rampa y entradas universales', tema: 'steel', textura: 'grid' },
    { id: 'udcadv', si: { marca: 'Honeywell', categoria: ['Controladores y Programadores'] } },
    // ---------- Honeywell · Automatización ----------
    { id: 'vfd', si: { marca: 'Honeywell', subcategoria: ['Variadores De Frecuencia'] }, titulo: 'MasterVert H100', pestana: 'Variadores MasterVert H100',
      frase: 'Variadores de frecuencia para bombas, ventiladores y bandas', tema: 'light', textura: 'spark' },
    { id: 'ceplc', si: { marca: 'Honeywell', categoria: ['Automatizacion y Control'] }, titulo: 'ControlEdge PLC / RTU', pestana: 'ControlEdge PLC / RTU',
      frase: 'PLC IEC 61131-3 y RTU con ciberseguridad integrada', tema: 'steel', textura: 'circuit' },
    // ---------- Honeywell · Combustión ----------
    { id: 'gas', si: { marca: 'Honeywell', subcategoria: ['Medidores de Gas'] }, titulo: 'Medición de gas', frase: 'Medidores de turbina, rotativos, convertidores de volumen y analizadores', tema: 'navy', textura: 'circuit' },
    { id: 'gas', si: { marca: 'Honeywell', categoria: ['Gas', 'Analytics'] } },
    { id: 'flama', si: { marca: 'Honeywell', subcategoria: ['Controladores de Flama', 'Bases para Control de Flama', 'Tarjetas de Purga'] }, titulo: 'Controladores de flama',
      frase: 'Serie 7800 para quemadores de una y varias etapas', tema: 'deep', textura: 'flame' },
    { id: 'amp', si: { marca: 'Honeywell', subcategoria: ['Amplificadores'] }, titulo: 'Amplificadores', pestana: 'Amplificadores de flama', frase: 'Señal de flama UV, IR y rectificación para la serie 7800', tema: 'navy', textura: 'spark' },
    { id: 'display', si: { marca: 'Honeywell', subcategoria: ['Modulo Display'] }, titulo: 'Módulo display', frase: 'Diagnóstico y configuración de la serie 7800', tema: 'steel', textura: 'grid' },
    { id: 'press', si: { marca: 'Honeywell', subcategoria: ['Pressuretrol', 'Interruptores de presion'] }, titulo: 'Control de presión', pestana: 'Pressuretrol e interruptores',
      frase: 'Pressuretrol para vapor e interruptores de presión de gas y aire', tema: 'light', textura: 'grid' },
    { id: 'act', si: { marca: 'Honeywell', subcategoria: ['Actuadores', 'Modutroles'] }, titulo: 'Actuadores y Modutrol', pestana: 'Actuadores y Modutrol', frase: 'Para válvulas, compuertas y relación aire-gas', tema: 'navy', textura: 'grid' },
    { id: 'combustion', si: { marca: 'Honeywell', categoria: ['Combustion y Gas', 'Combustion FSG'] }, titulo: 'Detección e ignición', pestana: 'Detección, ignición y accesorios',
      frase: 'Fotoceldas, electrodos, transformadores, válvulas y refacciones para quemadores', tema: 'deep', textura: 'flame' },
    // ---------- Honeywell · resto ----------
    { id: 'video', si: { marca: 'Honeywell', categoria: ['Registro y Monitoreo', 'VideoRegistradores'] }, titulo: 'Registro y monitoreo', pestana: 'Videoregistradores TrendView',
      frase: 'Videoregistradores eZtrend y GR, software Trend Manager y refacciones', tema: 'deep', textura: 'grid' },
    { id: 'instr', si: { marca: 'Honeywell', categoria: ['Instrumentacion'] }, titulo: 'Instrumentación', frase: 'Transmisores de presión, temperatura y nivel, medidores de flujo y manifolds', tema: 'light', textura: 'circuit' },
    { id: 'valv', si: { marca: 'Honeywell', categoria: ['Valvulas'] }, titulo: 'Válvulas', frase: 'Válvulas para gas y procesos', tema: 'steel', textura: 'grid' },
    { id: 'microh', si: { marca: 'Honeywell', categoria: ['Switches y Relevadores', 'Micro Switch', 'Resideo'] }, titulo: 'Switches y relevadores', frase: 'Micro switches, timers y contadores', tema: 'light', textura: 'grid' },
    // ---------- CNTD ----------
    { id: 'limit', si: { marca: 'CNTD Electric Technology', subcategoria: ['Limit Switches'] }, titulo: 'Limit Switch', frase: 'Interruptores de posición NO/NC para máquinas y bandas', tema: 'navy', textura: 'grid' },
    { id: 'limit', si: { marca: 'CNTD Electric Technology', categoria: ['Limit Switch'] } },
    { id: 'prox', si: { marca: 'CNTD Electric Technology', subcategoria: ['Sensores de Proximidad'] }, titulo: 'Sensores de proximidad', frase: 'Inductivos, capacitivos, magnéticos y fotoeléctricos', tema: 'steel', textura: 'circuit' },
    { id: 'prox', si: { marca: 'CNTD Electric Technology', categoria: ['Sensores de Proximidad'] } },
    { id: 'microc', si: { marca: 'CNTD Electric Technology', subcategoria: ['Micro Switches'] }, titulo: 'Micro Switch', frase: 'Estándar, miniatura, subminiatura y sellados', tema: 'deep', textura: 'spark' },
    { id: 'microc', si: { marca: 'CNTD Electric Technology', categoria: ['Micro Switch'] } },
    { id: 'relev', si: { marca: 'CNTD Electric Technology', subcategoria: ['Relevadores y SSR'] }, titulo: 'Relevadores y SSR', frase: 'Relevadores de estado sólido y de control', tema: 'light', textura: 'circuit' },
    { id: 'relev', si: { marca: 'CNTD Electric Technology', categoria: ['Relevadores y SSR'] } },
    { id: 'timer', si: { marca: 'CNTD Electric Technology' }, titulo: 'Timers y contadores', pestana: 'Timers, contadores y programadores', frase: 'Temporizadores, contadores y programadores para tablero', tema: 'navy', textura: 'circuit' },
    // ---------- DLine (válvulas) ----------
    { id: 'dl-petrolera', si: { marca: 'DLine', nombre: 'petrolera' }, titulo: 'Línea petrolera', frase: 'Válvulas esfera y check columpio para la industria petrolera', tema: 'navy', textura: 'flame' },
    { id: 'dl-acero', si: { marca: 'DLine', subcategoria: ['Acero Fundido', 'Acero Forjado'] }, titulo: 'Acero fundido y forjado', pestana: 'Válvulas de acero', frase: 'Compuerta, globo y check para vapor, agua y procesos de alta presión', tema: 'deep', textura: 'grid' },
    { id: 'dl-inox', si: { marca: 'DLine', subcategoria: ['Acero Inoxidable'] }, titulo: 'Acero inoxidable', frase: 'Compuerta, globo y check en inoxidable para procesos corrosivos', tema: 'light', textura: 'grid' },
    { id: 'dl-hierro', si: { marca: 'DLine', subcategoria: ['Hierro Fundido'] }, titulo: 'Hierro fundido', frase: 'Compuerta, globo y check para servicio general', tema: 'steel', textura: 'grid' },
    { id: 'dl-esfera', si: { marca: 'DLine', subcategoria: ['Esfera'] }, titulo: 'Válvulas de esfera', frase: 'Cierre rápido de un cuarto de vuelta', tema: 'navy', textura: 'grid' },
    { id: 'dl-check', si: { marca: 'DLine', subcategoria: ['Check Wafer', 'Mariposa'] }, titulo: 'Check wafer y mariposa', frase: 'Válvulas compactas entre bridas', tema: 'light', textura: 'grid' },
    { id: 'dl-aguja', si: { marca: 'DLine', subcategoria: ['Aguja'] }, titulo: 'Válvulas de aguja', frase: 'Válvulas y manifolds para instrumentación', tema: 'steel', textura: 'circuit' },
    // ---------- Maxon ----------
    { id: 'mx-electrodos', si: { marca: 'Maxon', subcategoria: ['Electrodos y Bujias de Ignicion', 'Electrodos y Bujias Sensores de Flama'] }, titulo: 'Electrodos y sensores de flama',
      pestana: 'Electrodos y sensores', frase: 'Bujías de ignición y varillas de rectificación para quemadores Maxon', tema: 'deep', textura: 'flame' },
    { id: 'mx-acc', si: { marca: 'Maxon' }, titulo: 'Refacciones Maxon', pestana: 'Refacciones y actuadores', frase: 'Refacciones originales, accesorios y actuadores para quemadores y válvulas Maxon', tema: 'navy', textura: 'spark' },
    // ---------- Mac del Norte ----------
    { id: 'maleta', si: { marca: 'Mac Del Norte', subcategoria: ['Maletas Demo'] }, titulo: 'Maleta demo', frase: 'Videoregistrador montado en maleta para pruebas en campo', tema: 'light', textura: 'grid' },
    { id: 'maleta', si: { marca: 'Mac Del Norte', categoria: ['VideoRegistradores', 'Registro y Monitoreo'] } },
    { id: 'mdnswitch', si: { marca: 'Mac Del Norte', categoria: ['Switches y Relevadores'] }, titulo: 'Switches', frase: 'Micro switches y limit switches', tema: 'steel', textura: 'grid' },
    { id: 'mdntermo', si: { marca: 'Mac Del Norte' }, titulo: 'Termopares y RTD', frase: 'Fabricados en Monterrey a la medida de tu proceso', tema: 'deep', textura: 'flame' },
    // ---------- Marcas chicas ----------
    { id: 'mm', si: { marca: 'McDonnell & Miller' }, titulo: 'Nivel y flujo', pestana: 'Control de nivel y flujo', mosaico: true,
      frase: 'Controles de bajo nivel de agua, flotadores e interruptores de flujo para calderas', tema: 'navy', textura: 'grid' },
    { id: 'eclipse', si: { marca: 'Eclipse' }, titulo: 'Combustión Eclipse', pestana: 'Combustión', frase: 'Actuadores, válvulas y sensores de flama', tema: 'steel', textura: 'flame' },
    { id: 'elster', si: { marca: 'Elster' }, titulo: 'Medición de gas', frase: 'Medidores rotativos RABO', tema: 'light', textura: 'grid' },
    { id: 'krom', si: { marca: 'Krom Schoder' }, titulo: 'Medición de gas', frase: 'Quantómetros de turbina', tema: 'navy', textura: 'grid' }
  ]
};
