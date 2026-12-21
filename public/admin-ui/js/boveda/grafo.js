/*!
 * Bóveda · grafo de notas (admin) — lógica del navegador.
 *
 * UMD: en el navegador expone window.BovedaGrafo; en Node (require / vm) exporta las funciones PURAS para
 * probarlas (tests/js/boveda-grafo.test.cjs). La parte de DOM solo corre si hay `document` y
 * `window.AU_BOVEDA_GRAFO` (lo imprime resources/views/admin-ui/boveda/grafo/index.blade.php).
 *
 * Reglas de este archivo:
 *  - Títulos, carpetas y tipos vienen de las notas: se pintan con textContent, nunca con innerHTML.
 *  - Las peticiones pasan por AU.request (CSRF + JSON), definido en core/dom.js.
 *  - Cytoscape 3.30.2 se carga por CDN (versión fija) desde la vista; si no cargó, se avisa y no se rompe nada.
 */
(function (root) {
  'use strict';

  /* ------------------------------------------------------------------ *
   * Funciones puras
   * ------------------------------------------------------------------ */

  /** Colores fijos para los tipos conocidos de la Bóveda (frontmatter `tipo`). */
  var PALETA_TIPOS = {
    'equipo': '#2563EB',
    'categoria': '#059669',
    'indice': '#7C3AED',
    'texto-manual': '#94A3B8',
    'situacion': '#EA580C',
    'regla': '#DC2626',
    'estilo': '#DB2777',
    'empresa': '#0891B2',
    'ejemplo': '#CA8A04'
  };
  /** Para tipos nuevos: se elige un color estable por hash del nombre. */
  var PALETA_EXTRA = ['#0D9488', '#9333EA', '#65A30D', '#C2410C', '#4F46E5', '#BE185D', '#0369A1', '#A16207'];
  var COLOR_SIN_TIPO = '#64748B';

  var TAM_MIN = 14;
  var TAM_MAX = 60;
  var UMBRAL_LAYOUT_PESADO = 300;

  function hashTexto(s) {
    var h = 0;
    s = String(s);
    for (var i = 0; i < s.length; i++) {
      h = ((h << 5) - h + s.charCodeAt(i)) | 0;
    }
    return Math.abs(h);
  }

  /** Color de un tipo de nota. null / '' → gris. */
  function colorPorTipo(tipo) {
    if (tipo === null || tipo === undefined || tipo === '') return COLOR_SIN_TIPO;
    var t = String(tipo).toLowerCase();
    if (Object.prototype.hasOwnProperty.call(PALETA_TIPOS, t)) return PALETA_TIPOS[t];
    return PALETA_EXTRA[hashTexto(t) % PALETA_EXTRA.length];
  }

  /** Tamaño (px) del nodo según su grado, en escala raíz cuadrada entre TAM_MIN y TAM_MAX. */
  function tamanoPorGrado(grado, maxGrado) {
    var g = Math.max(0, Number(grado) || 0);
    var m = Math.max(0, Number(maxGrado) || 0);
    if (m <= 0) return TAM_MIN;
    var r = Math.sqrt(Math.min(g, m) / m);
    return Math.round(TAM_MIN + (TAM_MAX - TAM_MIN) * r);
  }

  /** Minúsculas y sin acentos, para comparar títulos. */
  function normalizarTexto(s) {
    var t = String(s === null || s === undefined ? '' : s).toLowerCase();
    if (typeof t.normalize === 'function') t = t.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    return t.trim();
  }

  /** Título corto para la etiqueta del nodo. */
  function etiqueta(titulo, max) {
    var t = String(titulo === null || titulo === undefined ? '' : titulo);
    max = max || 40;
    return t.length > max ? t.slice(0, max - 1) + '…' : t;
  }

  /**
   * Convierte la respuesta de /admin/boveda/grafo/datos en elementos de Cytoscape.
   * Los ids van como texto ("12"); las aristas como "e{origen}-{destino}".
   */
  function aElementos(data, opciones) {
    opciones = opciones || {};
    var nodos = (data && data.nodos) || [];
    var aristas = (data && data.aristas) || [];
    var centro = data && data.centro !== undefined && data.centro !== null ? String(data.centro) : null;
    var maxGrado = 0;
    nodos.forEach(function (n) { if (n.grado > maxGrado) maxGrado = n.grado; });

    var presentes = {};
    var elementos = [];
    nodos.forEach(function (n) {
      var id = String(n.id);
      presentes[id] = true;
      var clases = [];
      if (n.sensible) clases.push('sensible');
      if (centro !== null && id === centro) clases.push('centro');
      elementos.push({
        group: 'nodes',
        data: {
          id: id,
          label: etiqueta(n.titulo, opciones.maxEtiqueta),
          titulo: n.titulo,
          tipo: n.tipo === undefined ? null : n.tipo,
          carpeta: n.carpeta === undefined ? null : n.carpeta,
          boveda: n.boveda,
          grado: n.grado || 0,
          sensible: !!n.sensible,
          color: colorPorTipo(n.tipo),
          size: tamanoPorGrado(n.grado, maxGrado)
        },
        classes: clases.join(' ')
      });
    });

    var vistos = {};
    aristas.forEach(function (a) {
      var o = String(a.origen);
      var d = String(a.destino);
      if (!presentes[o] || !presentes[d] || o === d) return;
      var id = 'e' + o + '-' + d;
      if (vistos[id]) {
        vistos[id].data.peso += Number(a.peso) || 1;
        return;
      }
      var el = {
        group: 'edges',
        data: { id: id, source: o, target: d, tipo: a.tipo || 'nota', peso: Number(a.peso) || 1 }
      };
      vistos[id] = el;
      elementos.push(el);
    });

    return elementos;
  }

  /** Leyenda: [{tipo, color, cantidad}] ordenada por cantidad desc. */
  function leyenda(nodos) {
    var cuenta = {};
    (nodos || []).forEach(function (n) {
      var k = n.tipo === null || n.tipo === undefined || n.tipo === '' ? '' : String(n.tipo);
      cuenta[k] = (cuenta[k] || 0) + 1;
    });
    return Object.keys(cuenta)
      .map(function (k) { return { tipo: k === '' ? null : k, color: colorPorTipo(k === '' ? null : k), cantidad: cuenta[k] }; })
      .sort(function (a, b) { return b.cantidad - a.cantidad || String(a.tipo).localeCompare(String(b.tipo)); });
  }

  /** Sugerencias locales para el buscador: primero los que empiezan con el texto, luego por grado. */
  function sugerencias(nodos, texto, limite) {
    var q = normalizarTexto(texto);
    if (q.length < 1) return [];
    limite = limite || 8;
    var res = [];
    (nodos || []).forEach(function (n) {
      var t = normalizarTexto(n.titulo);
      var pos = t.indexOf(q);
      if (pos === -1) return;
      res.push({ nodo: n, empieza: pos === 0 ? 0 : 1 });
    });
    res.sort(function (a, b) {
      return a.empieza - b.empieza || (b.nodo.grado || 0) - (a.nodo.grado || 0) ||
        String(a.nodo.titulo).localeCompare(String(b.nodo.titulo));
    });
    return res.slice(0, limite).map(function (r) { return r.nodo; });
  }

  /** Query string con solo los filtros que tienen valor. */
  function construirQuery(filtros) {
    var partes = [];
    var orden = ['boveda', 'carpeta', 'tipo', 'centro', 'profundidad', 'incluir_manuales', 'max_nodos'];
    orden.forEach(function (k) {
      var v = filtros ? filtros[k] : undefined;
      if (v === null || v === undefined || v === '' || v === false) return;
      if (v === true) v = 1;
      partes.push(encodeURIComponent(k) + '=' + encodeURIComponent(String(v)));
    });
    return partes.join('&');
  }

  /** URL de una nota a partir de la plantilla que manda la vista. */
  function urlNota(plantilla, marcador, id) {
    return String(plantilla).split(String(marcador)).join(encodeURIComponent(String(id)));
  }

  /**
   * Normaliza la respuesta de notas.buscar (la implementa otro módulo; se toleran varias formas):
   * [..], {data:[..]}, {data:{data:[..]}}, {resultados:[..]}, {items:[..]}. Cada item: {id, titulo|title|text}.
   */
  function extraerResultadosBusqueda(json) {
    var lista = null;
    if (Array.isArray(json)) lista = json;
    else if (json && typeof json === 'object') {
      var d = json.data;
      if (Array.isArray(d)) lista = d;
      else if (d && Array.isArray(d.data)) lista = d.data;
      else if (Array.isArray(json.resultados)) lista = json.resultados;
      else if (Array.isArray(json.items)) lista = json.items;
      else if (Array.isArray(json.results)) lista = json.results;
    }
    if (!lista) return [];
    var res = [];
    lista.forEach(function (it) {
      if (!it || typeof it !== 'object') return;
      var id = Number(it.id);
      if (!id || id < 1) return;
      var titulo = it.titulo || it.title || it.text || it.nombre || ('Nota #' + id);
      res.push({ id: id, titulo: String(titulo), tipo: it.tipo || null, boveda: it.boveda || null });
    });
    return res;
  }

  /** Opciones de layout según el tamaño: cose animado para grafos chicos; sin animación o concéntrico para grandes. */
  function layoutPara(n) {
    if (n > UMBRAL_LAYOUT_PESADO) {
      return {
        name: 'concentric',
        animate: false,
        fit: true,
        padding: 30,
        minNodeSpacing: 6,
        avoidOverlap: true,
        concentric: function (node) { return node.data('grado') || 0; },
        levelWidth: function () { return 4; }
      };
    }
    return {
      name: 'cose',
      animate: n <= 150,
      animationDuration: 600,
      fit: true,
      padding: 30,
      randomize: true,
      nodeRepulsion: function () { return 8000; },
      idealEdgeLength: function () { return 70; },
      edgeElasticity: function () { return 100; },
      gravity: 0.6,
      numIter: n <= 150 ? 1000 : 600,
      componentSpacing: 60,
      nodeDimensionsIncludeLabels: false
    };
  }

  /** Vecinos de un nodo en las aristas cargadas: {salientes:[id], entrantes:[id]}. */
  function vecinosDe(id, aristas) {
    var s = [];
    var e = [];
    var k = String(id);
    (aristas || []).forEach(function (a) {
      if (String(a.origen) === String(a.destino)) return;
      if (String(a.origen) === k) s.push(a.destino);
      else if (String(a.destino) === k) e.push(a.origen);
    });
    return { salientes: s, entrantes: e };
  }

  var pure = {
    PALETA_TIPOS: PALETA_TIPOS,
    COLOR_SIN_TIPO: COLOR_SIN_TIPO,
    TAM_MIN: TAM_MIN,
    TAM_MAX: TAM_MAX,
    UMBRAL_LAYOUT_PESADO: UMBRAL_LAYOUT_PESADO,
    colorPorTipo: colorPorTipo,
    tamanoPorGrado: tamanoPorGrado,
    normalizarTexto: normalizarTexto,
    etiqueta: etiqueta,
    aElementos: aElementos,
    leyenda: leyenda,
    sugerencias: sugerencias,
    construirQuery: construirQuery,
    urlNota: urlNota,
    extraerResultadosBusqueda: extraerResultadosBusqueda,
    layoutPara: layoutPara,
    vecinosDe: vecinosDe
  };

  /* ------------------------------------------------------------------ *
   * DOM
   * ------------------------------------------------------------------ */

  function initDom(win, doc, cfg) {
    var AU = win.AU;
    var $ = function (id) { return doc.getElementById(id); };

    var el = {
      boveda: $('bg-boveda'),
      carpeta: $('bg-carpeta'),
      tipo: $('bg-tipo'),
      manuales: $('bg-manuales'),
      profundidad: $('bg-profundidad'),
      maxNodos: $('bg-max-nodos'),
      buscar: $('bg-buscar'),
      sugerencias: $('bg-sugerencias'),
      centroChip: $('bg-centro-chip'),
      centroTitulo: $('bg-centro-titulo'),
      centroQuitar: $('bg-centro-quitar'),
      stats: $('bg-stats'),
      aviso: $('bg-aviso'),
      lienzo: $('bg-lienzo'),
      cargando: $('bg-cargando'),
      leyenda: $('bg-leyenda'),
      panel: $('bg-panel'),
      panelVacio: $('bg-panel-vacio'),
      panelInfo: $('bg-panel-info'),
      pTitulo: $('bg-p-titulo'),
      pBadges: $('bg-p-badges'),
      pCarpeta: $('bg-p-carpeta'),
      pGrado: $('bg-p-grado'),
      pSalientes: $('bg-p-salientes'),
      pEntrantes: $('bg-p-entrantes'),
      pAbrir: $('bg-p-abrir'),
      pCentrar: $('bg-p-centrar'),
      btnAjustar: $('bg-ajustar'),
      btnMas: $('bg-zoom-mas'),
      btnMenos: $('bg-zoom-menos'),
      btnPng: $('bg-png'),
      btnRecargar: $('bg-recargar')
    };

    var opciones = cfg.opciones || {};
    var estado = {
      filtros: {
        boveda: '',
        carpeta: '',
        tipo: '',
        centro: null,
        profundidad: 1,
        incluir_manuales: false,
        max_nodos: opciones.maxNodosDefecto || 400
      },
      data: null,
      porId: {},
      seleccionado: null,
      peticion: 0
    };
    var cy = null;

    function setOculto(nodo, oculto) {
      if (nodo) nodo.hidden = !!oculto;
    }

    function limpiar(nodo) {
      while (nodo && nodo.firstChild) nodo.removeChild(nodo.firstChild);
    }

    function opcion(select, valor, texto) {
      var o = doc.createElement('option');
      o.value = valor;
      o.textContent = texto;
      select.appendChild(o);
    }

    function mostrarAviso(texto, tipo) {
      if (!el.aviso) return;
      el.aviso.textContent = texto || '';
      el.aviso.className = 'bg-aviso' + (tipo ? ' bg-aviso-' + tipo : '');
      setOculto(el.aviso, !texto);
    }

    /* -------- filtros -------- */

    function llenarCarpetas() {
      var actual = estado.filtros.carpeta;
      limpiar(el.carpeta);
      opcion(el.carpeta, '', 'Todas las carpetas');
      var porBoveda = opciones.carpetas || {};
      var lista = [];
      if (estado.filtros.boveda && porBoveda[estado.filtros.boveda]) {
        lista = porBoveda[estado.filtros.boveda].slice();
      } else {
        var vistos = {};
        Object.keys(porBoveda).forEach(function (b) {
          (porBoveda[b] || []).forEach(function (c) { if (!vistos[c]) { vistos[c] = true; lista.push(c); } });
        });
        lista.sort();
      }
      lista.forEach(function (c) { opcion(el.carpeta, c, c); });
      el.carpeta.value = lista.indexOf(actual) !== -1 ? actual : '';
      estado.filtros.carpeta = el.carpeta.value;
    }

    function llenarSelects() {
      limpiar(el.boveda);
      opcion(el.boveda, '', 'Ambas bóvedas');
      (opciones.bovedas || []).forEach(function (b) { opcion(el.boveda, b, b.charAt(0).toUpperCase() + b.slice(1)); });

      limpiar(el.tipo);
      opcion(el.tipo, '', 'Todos los tipos');
      (opciones.tipos || []).forEach(function (t) { opcion(el.tipo, t, t); });
      if (opciones.sinTipo) opcion(el.tipo, opciones.sinTipo, '(sin tipo)');
    }

    function leerFiltrosIniciales() {
      var f = cfg.filtros || {};
      if (f.boveda) estado.filtros.boveda = f.boveda;
      if (f.carpeta) estado.filtros.carpeta = f.carpeta;
      if (f.tipo) estado.filtros.tipo = f.tipo;
      if (f.centro && Number(f.centro) > 0) estado.filtros.centro = Number(f.centro);
      if (f.profundidad && Number(f.profundidad) === 2) estado.filtros.profundidad = 2;
      if (f.incluir_manuales && (f.incluir_manuales === '1' || f.incluir_manuales === 'true')) estado.filtros.incluir_manuales = true;
    }

    function pintarFiltros() {
      el.boveda.value = estado.filtros.boveda;
      llenarCarpetas();
      el.tipo.value = estado.filtros.tipo;
      if (el.tipo.value !== estado.filtros.tipo) { el.tipo.value = ''; estado.filtros.tipo = ''; }
      el.manuales.checked = !!estado.filtros.incluir_manuales || estado.filtros.tipo === opciones.tipoManual;
      el.manuales.disabled = estado.filtros.tipo === opciones.tipoManual;
      el.profundidad.value = String(estado.filtros.profundidad);
      el.profundidad.disabled = !estado.filtros.centro;
      el.maxNodos.value = String(estado.filtros.max_nodos);
      setOculto(el.centroChip, !estado.filtros.centro);
    }

    function sincronizarUrl() {
      if (!win.history || !win.history.replaceState) return;
      var f = Object.assign({}, estado.filtros);
      if (Number(f.max_nodos) === Number(opciones.maxNodosDefecto)) f.max_nodos = null;
      if (!f.centro || Number(f.profundidad) === 1) f.profundidad = null;
      var q = construirQuery(f);
      win.history.replaceState(null, '', win.location.pathname + (q ? '?' + q : ''));
    }

    /* -------- carga -------- */

    function cargar() {
      var n = ++estado.peticion;
      setOculto(el.cargando, false);
      mostrarAviso('');
      var url = cfg.datosUrl + '?' + construirQuery(estado.filtros);
      return AU.request(url)
        .then(function (json) {
          if (n !== estado.peticion) return; // llegó una respuesta vieja
          estado.data = (json && json.data) || { nodos: [], aristas: [] };
          sincronizarUrl();
          dibujar();
        })
        .catch(function (err) {
          if (n !== estado.peticion) return;
          if (err && err.status === 404 && estado.filtros.centro) {
            if (AU.toast && AU.toast.info) AU.toast.info('La nota central ya no existe o está archivada. Se quitó el centro.');
            estado.filtros.centro = null;
            pintarFiltros();
            return cargar();
          }
          mostrarAviso((err && err.message) || 'No se pudo cargar el grafo.', 'critical');
          if (AU.toast && AU.toast.error) AU.toast.error('No se pudo cargar el grafo.');
        })
        .then(function () {
          if (n === estado.peticion) setOculto(el.cargando, true);
        });
    }

    function pintarStats() {
      var d = estado.data || {};
      var nodos = (d.nodos || []).length;
      var aristas = (d.aristas || []).length;
      var txt = nodos.toLocaleString('es-MX') + ' notas · ' + aristas.toLocaleString('es-MX') + ' enlaces';
      if (d.recortado) {
        txt += ' · mostrando ' + nodos.toLocaleString('es-MX') + ' de ' + Number(d.total_nodos || 0).toLocaleString('es-MX') +
          ' (las de más conexiones)';
      }
      el.stats.textContent = txt;
      if (d.recortado) {
        mostrarAviso('El grafo se recortó a ' + nodos + ' notas. Filtra por bóveda, carpeta o tipo, o centra en una nota para ver el resto.', 'info');
      }
    }

    function pintarLeyenda() {
      limpiar(el.leyenda);
      leyenda((estado.data && estado.data.nodos) || []).forEach(function (item) {
        var li = doc.createElement('li');
        var punto = doc.createElement('span');
        punto.className = 'bg-leyenda-punto';
        punto.style.background = item.color;
        var txt = doc.createElement('span');
        txt.textContent = (item.tipo || '(sin tipo)') + ' · ' + item.cantidad;
        li.appendChild(punto);
        li.appendChild(txt);
        el.leyenda.appendChild(li);
      });
      var li = doc.createElement('li');
      li.className = 'bg-leyenda-sensible';
      var muestra = doc.createElement('span');
      muestra.className = 'bg-leyenda-punto bg-leyenda-punto-sensible';
      var t = doc.createElement('span');
      t.textContent = 'sensible';
      li.appendChild(muestra);
      li.appendChild(t);
      el.leyenda.appendChild(li);
    }

    function estiloCy() {
      return [
        {
          selector: 'node',
          style: {
            'background-color': 'data(color)',
            'width': 'data(size)',
            'height': 'data(size)',
            'label': 'data(label)',
            'font-size': 10,
            'font-family': 'IBM Plex Sans, system-ui, sans-serif',
            'color': '#1F2937',
            'text-valign': 'bottom',
            'text-margin-y': 3,
            'text-wrap': 'ellipsis',
            'text-max-width': '120px',
            'min-zoomed-font-size': 7,
            'text-background-color': '#FFFFFF',
            'text-background-opacity': 0.75,
            'text-background-padding': '1px',
            'border-width': 1,
            'border-color': '#FFFFFF',
            'overlay-padding': 4
          }
        },
        { selector: 'node.sensible', style: { 'border-width': 3, 'border-style': 'dashed', 'border-color': '#B91C1C' } },
        { selector: 'node.centro', style: { 'border-width': 4, 'border-style': 'double', 'border-color': '#0F172A', 'font-weight': 600 } },
        { selector: 'node.sensible.centro', style: { 'border-style': 'dashed', 'border-color': '#B91C1C' } },
        { selector: 'node:selected', style: { 'overlay-color': '#2563EB', 'overlay-opacity': 0.25, 'font-weight': 600 } },
        {
          selector: 'edge',
          style: {
            'width': 'mapData(peso, 1, 6, 1, 4)',
            'line-color': '#CBD5E1',
            'curve-style': 'straight',
            'target-arrow-shape': 'triangle',
            'target-arrow-color': '#CBD5E1',
            'arrow-scale': 0.6,
            'opacity': 0.8
          }
        },
        { selector: 'edge[tipo = "frontmatter"]', style: { 'line-style': 'dotted' } },
        { selector: '.atenuado', style: { 'opacity': 0.12, 'text-opacity': 0.12 } },
        { selector: 'edge.resaltado', style: { 'line-color': '#2563EB', 'target-arrow-color': '#2563EB', 'opacity': 1, 'width': 'mapData(peso, 1, 6, 2, 5)' } },
        { selector: 'node.resaltado', style: { 'text-opacity': 1, 'font-weight': 600, 'z-index': 10 } }
      ];
    }

    function dibujar() {
      var d = estado.data || { nodos: [], aristas: [] };
      estado.porId = {};
      (d.nodos || []).forEach(function (n) { estado.porId[String(n.id)] = n; });

      pintarStats();
      pintarLeyenda();
      pintarCentro();

      var elementos = aElementos(d);
      if (cy) { cy.destroy(); cy = null; }
      if ((d.nodos || []).length === 0) {
        mostrarAviso('No hay notas con estos filtros.', 'info');
        mostrarPanel(null);
        return;
      }

      cy = win.cytoscape({
        container: el.lienzo,
        elements: elementos,
        style: estiloCy(),
        wheelSensitivity: 0.25,
        minZoom: 0.05,
        maxZoom: 4,
        textureOnViewport: d.nodos.length > UMBRAL_LAYOUT_PESADO,
        hideEdgesOnViewport: d.nodos.length > UMBRAL_LAYOUT_PESADO,
        boxSelectionEnabled: false
      });

      var layout = cy.layout(layoutPara(d.nodos.length));
      layout.one('layoutstop', function () {
        if (d.centro) {
          var c = cy.getElementById(String(d.centro));
          if (c && c.length) { c.select(); mostrarPanel(String(d.centro)); }
        }
      });
      layout.run();

      cy.on('mouseover', 'node', function (ev) {
        var n = ev.target;
        cy.elements().addClass('atenuado');
        n.closedNeighborhood().removeClass('atenuado').addClass('resaltado');
      });
      cy.on('mouseout', 'node', function () {
        cy.elements().removeClass('atenuado resaltado');
      });
      cy.on('tap', 'node', function (ev) { mostrarPanel(ev.target.id()); });
      cy.on('tap', function (ev) { if (ev.target === cy) { cy.elements().unselect(); mostrarPanel(null); } });
      cy.on('dbltap', 'node', function (ev) { centrarEn(Number(ev.target.id())); });

      if (estado.seleccionado && estado.porId[estado.seleccionado]) mostrarPanel(estado.seleccionado);
      else mostrarPanel(d.centro ? String(d.centro) : null);
    }

    function pintarCentro() {
      var c = estado.filtros.centro;
      setOculto(el.centroChip, !c);
      el.profundidad.disabled = !c;
      if (c) {
        var n = estado.porId[String(c)];
        el.centroTitulo.textContent = n ? n.titulo : ('Nota #' + c);
      }
    }

    /* -------- panel lateral -------- */

    function listaVecinos(ul, ids) {
      limpiar(ul);
      if (!ids.length) {
        var li0 = doc.createElement('li');
        li0.className = 'bg-p-ninguno';
        li0.textContent = 'Ninguno en el grafo';
        ul.appendChild(li0);
        return;
      }
      ids.map(function (id) { return estado.porId[String(id)]; })
        .filter(Boolean)
        .sort(function (a, b) { return String(a.titulo).localeCompare(String(b.titulo)); })
        .forEach(function (n) {
          var li = doc.createElement('li');
          var b = doc.createElement('button');
          b.type = 'button';
          b.className = 'bg-p-vecino';
          b.setAttribute('data-id', String(n.id));
          var punto = doc.createElement('span');
          punto.className = 'bg-leyenda-punto';
          punto.style.background = colorPorTipo(n.tipo);
          var t = doc.createElement('span');
          t.textContent = n.titulo;
          b.appendChild(punto);
          b.appendChild(t);
          li.appendChild(b);
          ul.appendChild(li);
        });
    }

    function badge(texto, clase) {
      var s = doc.createElement('span');
      s.className = 'au-badge ' + (clase || '');
      s.textContent = texto;
      return s;
    }

    function mostrarPanel(id) {
      estado.seleccionado = id;
      var n = id ? estado.porId[String(id)] : null;
      setOculto(el.panelVacio, !!n);
      setOculto(el.panelInfo, !n);
      el.panel.classList.toggle('is-activo', !!n);
      if (!n) return;

      el.pTitulo.textContent = n.titulo;
      limpiar(el.pBadges);
      var bt = badge(n.tipo || 'sin tipo', '');
      bt.style.borderColor = colorPorTipo(n.tipo);
      el.pBadges.appendChild(bt);
      el.pBadges.appendChild(badge(n.boveda, 'au-badge-info'));
      if (n.sensible) el.pBadges.appendChild(badge('Sensible', 'au-badge-critical'));
      if (estado.data && String(estado.data.centro) === String(n.id)) el.pBadges.appendChild(badge('Centro', 'au-badge-purple'));

      el.pCarpeta.textContent = n.carpeta || '(raíz)';
      el.pGrado.textContent = String(n.grado || 0);

      var v = vecinosDe(n.id, (estado.data && estado.data.aristas) || []);
      listaVecinos(el.pSalientes, v.salientes);
      listaVecinos(el.pEntrantes, v.entrantes);

      el.pAbrir.href = urlNota(cfg.notaUrl, cfg.notaMarcador, n.id);
      el.pCentrar.setAttribute('data-id', String(n.id));
      el.pCentrar.disabled = estado.data && String(estado.data.centro) === String(n.id);
    }

    function enfocar(id) {
      if (!cy) return;
      var nodo = cy.getElementById(String(id));
      if (!nodo || !nodo.length) return;
      cy.elements().unselect();
      nodo.select();
      cy.animate({ center: { eles: nodo }, zoom: Math.max(cy.zoom(), 1.2) }, { duration: 300 });
      mostrarPanel(String(id));
    }

    function centrarEn(id) {
      if (!id) return;
      estado.filtros.centro = Number(id);
      estado.seleccionado = String(id);
      pintarFiltros();
      cargar();
    }

    /* -------- buscador -------- */

    var busquedaRemota = 0;

    function cerrarSugerencias() {
      limpiar(el.sugerencias);
      setOculto(el.sugerencias, true);
      el.buscar.setAttribute('aria-expanded', 'false');
    }

    function pintarSugerencias(items, remotas) {
      limpiar(el.sugerencias);
      if (!items.length) {
        var vacio = doc.createElement('li');
        vacio.className = 'bg-sug-vacio';
        vacio.textContent = remotas ? 'Sin resultados.' : 'Buscando…';
        el.sugerencias.appendChild(vacio);
      }
      items.forEach(function (n, i) {
        var li = doc.createElement('li');
        li.setAttribute('role', 'option');
        li.id = 'bg-sug-' + i;
        var b = doc.createElement('button');
        b.type = 'button';
        b.className = 'bg-sug-item';
        b.setAttribute('data-id', String(n.id));
        var punto = doc.createElement('span');
        punto.className = 'bg-leyenda-punto';
        punto.style.background = colorPorTipo(n.tipo);
        var t = doc.createElement('span');
        t.className = 'bg-sug-titulo';
        t.textContent = n.titulo;
        b.appendChild(punto);
        b.appendChild(t);
        if (remotas) {
          var extra = doc.createElement('span');
          extra.className = 'bg-sug-extra';
          extra.textContent = 'fuera del grafo';
          b.appendChild(extra);
        }
        li.appendChild(b);
        el.sugerencias.appendChild(li);
      });
      setOculto(el.sugerencias, false);
      el.buscar.setAttribute('aria-expanded', 'true');
    }

    function buscarRemoto(texto) {
      var n = ++busquedaRemota;
      if (!cfg.buscarUrl) { pintarSugerencias([], true); return; }
      var url = cfg.buscarUrl + '?q=' + encodeURIComponent(texto) + (estado.filtros.boveda ? '&boveda=' + encodeURIComponent(estado.filtros.boveda) : '');
      AU.request(url)
        .then(function (json) {
          if (n !== busquedaRemota) return;
          pintarSugerencias(extraerResultadosBusqueda(json).slice(0, 8), true);
        })
        .catch(function () {
          // notas.buscar puede no estar disponible todavía: no es un error del grafo.
          if (n !== busquedaRemota) return;
          pintarSugerencias([], true);
        });
    }

    var alEscribir = AU.debounce(function () {
      var texto = el.buscar.value.trim();
      if (!texto) { cerrarSugerencias(); return; }
      var locales = sugerencias((estado.data && estado.data.nodos) || [], texto, 8);
      if (locales.length) { busquedaRemota++; pintarSugerencias(locales, false); return; }
      if (texto.length < 2) { cerrarSugerencias(); return; }
      pintarSugerencias([], false);
      buscarRemoto(texto);
    }, 180);

    function elegirSugerencia(id) {
      cerrarSugerencias();
      el.buscar.value = '';
      centrarEn(Number(id));
    }

    /* -------- exportar PNG -------- */

    function exportarPng() {
      if (!cy) return;
      var blob = cy.png({ output: 'blob', full: true, scale: 2, bg: '#FFFFFF', maxWidth: 8000, maxHeight: 8000 });
      var url = win.URL.createObjectURL(blob);
      var a = doc.createElement('a');
      a.href = url;
      a.download = 'grafo-boveda' + (estado.filtros.boveda ? '-' + estado.filtros.boveda : '') + '.png';
      doc.body.appendChild(a);
      a.click();
      doc.body.removeChild(a);
      win.setTimeout(function () { win.URL.revokeObjectURL(url); }, 1000);
    }

    /* -------- eventos -------- */

    function bind() {
      el.boveda.addEventListener('change', function () {
        estado.filtros.boveda = el.boveda.value;
        llenarCarpetas();
        cargar();
      });
      el.carpeta.addEventListener('change', function () { estado.filtros.carpeta = el.carpeta.value; cargar(); });
      el.tipo.addEventListener('change', function () {
        estado.filtros.tipo = el.tipo.value;
        pintarFiltros();
        cargar();
      });
      el.manuales.addEventListener('change', function () { estado.filtros.incluir_manuales = el.manuales.checked; cargar(); });
      el.profundidad.addEventListener('change', function () { estado.filtros.profundidad = Number(el.profundidad.value) === 2 ? 2 : 1; cargar(); });
      el.maxNodos.addEventListener('change', function () { estado.filtros.max_nodos = Number(el.maxNodos.value) || opciones.maxNodosDefecto; cargar(); });
      el.centroQuitar.addEventListener('click', function () {
        estado.filtros.centro = null;
        estado.filtros.profundidad = 1;
        pintarFiltros();
        cargar();
      });

      el.buscar.addEventListener('input', alEscribir);
      el.buscar.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') { cerrarSugerencias(); return; }
        if (ev.key === 'Enter') {
          ev.preventDefault();
          var primero = el.sugerencias.querySelector('.bg-sug-item');
          if (primero) elegirSugerencia(primero.getAttribute('data-id'));
        }
        if (ev.key === 'ArrowDown') {
          var b = el.sugerencias.querySelector('.bg-sug-item');
          if (b) { ev.preventDefault(); b.focus(); }
        }
      });
      el.sugerencias.addEventListener('click', function (ev) {
        var b = ev.target.closest('.bg-sug-item');
        if (b) elegirSugerencia(b.getAttribute('data-id'));
      });
      el.sugerencias.addEventListener('keydown', function (ev) {
        var b = ev.target.closest('.bg-sug-item');
        if (!b) return;
        var li = b.parentNode;
        if (ev.key === 'ArrowDown' && li.nextElementSibling) { ev.preventDefault(); li.nextElementSibling.querySelector('button').focus(); }
        if (ev.key === 'ArrowUp') { ev.preventDefault(); if (li.previousElementSibling) li.previousElementSibling.querySelector('button').focus(); else el.buscar.focus(); }
        if (ev.key === 'Escape') { cerrarSugerencias(); el.buscar.focus(); }
      });
      doc.addEventListener('click', function (ev) {
        if (!ev.target.closest('.bg-buscador')) cerrarSugerencias();
      });

      el.panel.addEventListener('click', function (ev) {
        var v = ev.target.closest('.bg-p-vecino');
        if (v) enfocar(v.getAttribute('data-id'));
      });
      el.pCentrar.addEventListener('click', function () { centrarEn(Number(el.pCentrar.getAttribute('data-id'))); });

      el.btnAjustar.addEventListener('click', function () { if (cy) cy.animate({ fit: { padding: 30 } }, { duration: 250 }); });
      el.btnMas.addEventListener('click', function () { if (cy) cy.zoom({ level: cy.zoom() * 1.25, renderedPosition: { x: cy.width() / 2, y: cy.height() / 2 } }); });
      el.btnMenos.addEventListener('click', function () { if (cy) cy.zoom({ level: cy.zoom() / 1.25, renderedPosition: { x: cy.width() / 2, y: cy.height() / 2 } }); });
      el.btnPng.addEventListener('click', exportarPng);
      el.btnRecargar.addEventListener('click', cargar);
    }

    function start() {
      llenarSelects();
      leerFiltrosIniciales();
      pintarFiltros();
      bind();
      if (typeof win.cytoscape !== 'function') {
        setOculto(el.cargando, true);
        mostrarAviso('No se pudo cargar la librería del grafo (Cytoscape). Revisa tu conexión y recarga la página.', 'critical');
        return;
      }
      cargar();
    }

    start();
  }

  /* ------------------------------------------------------------------ *
   * Exportación UMD
   * ------------------------------------------------------------------ */

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = pure;
  }

  var win = root && typeof root === 'object' ? root : null;
  if (win && win.document) {
    win.BovedaGrafo = pure;
    if (win.AU_BOVEDA_GRAFO) {
      var go = function () { initDom(win, win.document, win.AU_BOVEDA_GRAFO); };
      if (win.document.readyState === 'loading') win.document.addEventListener('DOMContentLoaded', go);
      else go();
    }
  }
})(typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : this));
