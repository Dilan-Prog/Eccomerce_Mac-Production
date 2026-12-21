/*!
 * Bóveda · editor de notas (admin-ui/boveda/notas/editor.blade.php).
 * Ver docs/boveda/01-diseno.md §9.4.
 *
 * UMD: en el navegador expone window.BovedaEditor (también lo usa propuestas.js para las
 * diferencias y la vista previa); en Node exporta las funciones PURAS para probarlas
 * (tests/js/boveda-editor.test.cjs). La parte de DOM solo corre si existe window.AU_BOVEDA_EDITOR.
 *
 * Reglas:
 *  - Todo texto de la nota se pinta con textContent o pasa por DOMPurify; nunca innerHTML crudo.
 *  - Las peticiones van por AU.request (CSRF + JSON), de core/dom.js.
 *  - marked@12.0.2 y dompurify@3.1.6 llegan por CDN; si no cargan, la vista previa la arma el
 *    servidor (notas.vista-previa, Str::markdown con html_input=escape).
 */
(function (root) {
  'use strict';

  var REGEX_WIKILINK = /(!?)\[\[([^\[\]]+)\]\]/g;
  var PREFIJO_EXTERNO = '90 Biblioteca/';

  /* ------------------------------------------------------------------ *
   * Funciones puras: texto
   * ------------------------------------------------------------------ */

  function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  /** Normaliza saltos (CRLF/CR → LF) y quita el BOM. */
  function normalizarSaltos(texto) {
    return String(texto == null ? '' : texto).replace(/^\uFEFF/, '').replace(/\r\n?/g, '\n');
  }

  /** "destino#ancla|alias" → {destino, ancla, alias} (null si no hay destino, ej. [[#x]]). */
  function leerWikilink(interior) {
    var alias = null;
    var ancla = null;
    var s = String(interior);
    var p = s.indexOf('|');
    if (p !== -1) {
      alias = s.slice(p + 1).trim() || null;
      s = s.slice(0, p);
    }
    p = s.indexOf('#');
    if (p !== -1) {
      ancla = s.slice(p + 1).trim() || null;
      s = s.slice(0, p);
    }
    var destino = s.trim();
    if (!destino) return null;
    return { destino: destino, ancla: ancla, alias: alias };
  }

  /** Texto que se muestra de un wikilink: alias, o "destino › ancla". */
  function textoWikilink(w) {
    return w.alias || (w.destino + (w.ancla ? ' › ' + w.ancla : ''));
  }

  /**
   * Recorre el markdown línea por línea y aplica `fn(parteFueraDeCodigo)` solo fuera de bloques
   * de código (``` y ~~~~, el cierre usa el mismo carácter y al menos la misma longitud) y fuera
   * de código en línea (`…`).
   */
  function fueraDeCodigo(md, fn) {
    var lineas = normalizarSaltos(md).split('\n');
    var fence = null;
    for (var i = 0; i < lineas.length; i++) {
      var linea = lineas[i];
      var m = /^\s{0,3}(`{3,}|~{3,})(.*)$/.exec(linea);
      if (m) {
        if (fence === null) {
          fence = { ch: m[1][0], len: m[1].length };
        } else if (m[1][0] === fence.ch && m[1].length >= fence.len && m[2].trim() === '') {
          fence = null;
        }
        continue;
      }
      if (fence !== null || linea.indexOf('[[') === -1) continue;
      var partes = linea.split(/(`+[^`]*`+)/);
      for (var j = 0; j < partes.length; j += 2) {
        partes[j] = fn(partes[j]);
      }
      lineas[i] = partes.join('');
    }
    return lineas.join('\n');
  }

  /** Destinos únicos de los wikilinks fuera de código (sin los externos de 90 Biblioteca). */
  function extraerDestinos(md) {
    var vistos = {};
    var lista = [];
    fueraDeCodigo(md, function (parte) {
      parte.replace(REGEX_WIKILINK, function (todo, emb, interior) {
        var w = leerWikilink(interior);
        if (w && w.destino.indexOf(PREFIJO_EXTERNO) !== 0) {
          var k = w.destino.toLowerCase();
          if (!vistos[k]) {
            vistos[k] = true;
            lista.push(w.destino);
          }
        }
        return todo;
      });
      return parte;
    });
    return lista;
  }

  /** Escapa el texto de un enlace markdown: corchetes, barra invertida y < > (como entidades). */
  function escaparTextoEnlace(texto) {
    return String(texto)
      .replace(/\\/g, '\\\\')
      .replace(/\[/g, '\\[')
      .replace(/\]/g, '\\]')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;');
  }

  /**
   * Convierte los [[wikilinks]] a markdown/HTML para la vista previa del navegador.
   * `resolver(destino)` → {id} | null (no existe) | undefined (todavía no se sabe).
   * `urlNota(id)` → URL del editor de esa nota.
   */
  function convertirWikilinks(md, resolver, urlNota) {
    return fueraDeCodigo(md, function (parte) {
      return parte.replace(REGEX_WIKILINK, function (todo, emb, interior) {
        var w = leerWikilink(interior);
        if (!w) return todo;
        var texto = textoWikilink(w);
        if (w.destino.indexOf(PREFIJO_EXTERNO) === 0) {
          return '<span class="bv-wikilink is-externo" title="' + escapeHtml(w.destino) + '">' + escapeHtml(texto) + '</span>';
        }
        var r = resolver ? resolver(w.destino) : undefined;
        if (r && r.id) {
          return '[' + escaparTextoEnlace(texto) + '](' + encodeURI(urlNota(r.id)) + ')';
        }
        var clase = r === null ? 'is-roto' : 'is-pendiente';
        var titulo = r === null ? 'No existe: ' + w.destino : w.destino;
        return '<span class="bv-wikilink ' + clase + '" title="' + escapeHtml(titulo) + '">' + escapeHtml(texto) + '</span>';
      });
    });
  }

  /**
   * Elige, de los resultados de notas.buscar, la nota a la que apunta `destino`:
   * ruta exacta; si no, título igual (si el destino trae carpeta, la ruta debe terminar igual).
   * Desempate: misma carpeta que el origen, ruta más corta, alfabético (igual que el servidor).
   */
  function elegirDestino(destino, resultados, carpetaOrigen) {
    var k = String(destino).replace(/\\/g, '/').replace(/^\/+|\/+$/g, '').replace(/\.md$/i, '').toLowerCase();
    var lista = resultados || [];
    for (var i = 0; i < lista.length; i++) {
      if (String(lista[i].ruta).toLowerCase() === k) return lista[i];
    }
    var pos = k.lastIndexOf('/');
    var base = pos === -1 ? k : k.slice(pos + 1);
    var cand = lista.filter(function (n) {
      if (String(n.titulo).toLowerCase() !== base) return false;
      if (pos === -1) return true;
      var ruta = String(n.ruta).toLowerCase();
      return ruta.slice(-(k.length + 1)) === '/' + k;
    });
    if (!cand.length) return null;
    var carpeta = String(carpetaOrigen || '').toLowerCase();
    cand.sort(function (a, b) {
      var ca = String(a.ruta).split('/').length > 1 ? String(a.ruta).split('/')[0].toLowerCase() : '';
      var cb = String(b.ruta).split('/').length > 1 ? String(b.ruta).split('/')[0].toLowerCase() : '';
      var ma = ca === carpeta ? 0 : 1;
      var mb = cb === carpeta ? 0 : 1;
      if (ma !== mb) return ma - mb;
      if (a.ruta.length !== b.ruta.length) return a.ruta.length - b.ruta.length;
      return a.ruta.toLowerCase() < b.ruta.toLowerCase() ? -1 : 1;
    });
    return cand[0];
  }

  /* ------------------------------------------------------------------ *
   * Funciones puras: autocompletado de [[
   * ------------------------------------------------------------------ */

  /** Si el cursor está dentro de un `[[…` sin cerrar en la misma línea → {inicio, consulta}. */
  function detectarAutocompletar(texto, cursor) {
    var antes = String(texto).slice(0, cursor);
    var abre = antes.lastIndexOf('[[');
    if (abre === -1) return null;
    var consulta = antes.slice(abre + 2);
    if (/[\]\[\n|#]/.test(consulta)) return null;
    if (consulta.length > 80) return null;
    return { inicio: abre, consulta: consulta };
  }

  /** Reemplaza `[[consulta` por `[[titulo]]` (sin duplicar `]]` si ya estaban). */
  function insertarWikilink(texto, inicio, cursor, titulo) {
    var despues = texto.slice(cursor);
    var cierre = despues.indexOf(']]') === 0 ? '' : ']]';
    var insertado = '[[' + titulo + cierre;
    var nuevo = texto.slice(0, inicio) + insertado + despues;
    var pos = inicio + insertado.length + (cierre === '' ? 2 : 0);
    return { texto: nuevo, cursor: pos };
  }

  /* ------------------------------------------------------------------ *
   * Funciones puras: frontmatter YAML (mismo subconjunto que FrontmatterParser/Writer)
   * ------------------------------------------------------------------ */

  var REGEX_CLAVE = /^([^\s:#\-][^:]*?):(?:\s+(.*)|\s*)$/;

  function quitarComillas(v) {
    var s = String(v).trim();
    if (s.length >= 2 && s[0] === '"' && s[s.length - 1] === '"') {
      return s.slice(1, -1).replace(/\\"/g, '"').replace(/\\\\/g, '\\');
    }
    if (s.length >= 2 && s[0] === "'" && s[s.length - 1] === "'") {
      return s.slice(1, -1).replace(/''/g, "'");
    }
    return s;
  }

  function leerEscalar(v) {
    var s = String(v).trim();
    if (s === '') return '';
    if (s[0] === '"' || s[0] === "'") return quitarComillas(s);
    if (/^true$/i.test(s)) return true;
    if (/^false$/i.test(s)) return false;
    if (/^-?\d+$/.test(s)) return parseInt(s, 10);
    if (/^-?\d+\.\d+$/.test(s)) return parseFloat(s);
    return s;
  }

  /** `[a, "b, c"]` → ['a', 'b, c'] respetando comillas. */
  function leerListaEnLinea(interior) {
    var items = [];
    var actual = '';
    var comilla = null;
    for (var i = 0; i < interior.length; i++) {
      var c = interior[i];
      if (comilla) {
        actual += c;
        if (c === comilla && interior[i - 1] !== '\\') comilla = null;
      } else if (c === '"' || c === "'") {
        comilla = c;
        actual += c;
      } else if (c === ',') {
        items.push(actual);
        actual = '';
      } else {
        actual += c;
      }
    }
    if (actual.trim() !== '' || items.length) items.push(actual);
    return items
      .map(function (x) { return leerEscalar(x); })
      .filter(function (x) { return x !== ''; });
  }

  /**
   * YAML → lista de entradas {clave, valor, desde, hasta} (líneas [desde, hasta)).
   * Las líneas que no son clave ni pertenecen a una (comentarios, basura) se ignoran.
   */
  function parseYaml(texto) {
    var lineas = normalizarSaltos(texto).split('\n');
    var entradas = [];
    var i = 0;
    while (i < lineas.length) {
      var m = REGEX_CLAVE.exec(lineas[i]);
      if (!m || /^\s/.test(lineas[i])) {
        i++;
        continue;
      }
      var clave = m[1].trim();
      var crudo = m[2] === undefined ? '' : m[2].trim();
      var desde = i;
      i++;
      var valor;
      if (crudo === '') {
        var lista = [];
        while (i < lineas.length && (/^\s+/.test(lineas[i]) || /^-\s/.test(lineas[i]))) {
          var item = /^\s*-\s*(.*)$/.exec(lineas[i]);
          if (item) lista.push(leerEscalar(item[1]));
          i++;
        }
        valor = lista.length ? lista.filter(function (x) { return x !== ''; }) : '';
      } else if (crudo[0] === '[' && crudo[crudo.length - 1] === ']') {
        valor = leerListaEnLinea(crudo.slice(1, -1));
      } else {
        valor = leerEscalar(crudo);
      }
      entradas.push({ clave: clave, valor: valor, desde: desde, hasta: i });
    }
    return entradas;
  }

  /** Campos del formulario a partir del YAML. */
  function leerCampos(texto) {
    var campos = {
      tipo: '', aplica: [], pasar_a_humano: false,
      marca: '', modelo: '', codigo: '', estado_comercial: '',
    };
    parseYaml(texto).forEach(function (e) {
      if (!(e.clave in campos)) return;
      var v = e.valor;
      if (e.clave === 'aplica') {
        if (Array.isArray(v)) campos.aplica = v.map(String);
        else if (v !== '' && v !== null) campos.aplica = String(v).split(',').map(function (x) { return x.trim(); }).filter(Boolean);
      } else if (e.clave === 'pasar_a_humano') {
        campos.pasar_a_humano = v === true || /^(true|s[ií]|yes|1)$/i.test(String(v).trim());
      } else {
        campos[e.clave] = Array.isArray(v) ? v.join(', ') : (v === null ? '' : String(v));
      }
    });
    return campos;
  }

  function necesitaComillas(s, enLista) {
    if (s === '' || s.trim() !== s) return true;
    if (/^(true|false|yes|no|null|~)$/i.test(s)) return true;
    if (/^[-+]?(\d+\.?\d*|\.\d+)([eE][-+]?\d+)?$/.test(s)) return true;
    if (/^[\[\]{}>|*&!%@`'"#,\-?:]/.test(s) || s.indexOf(': ') !== -1 || s.indexOf(' #') !== -1) return true;
    if (enLista && (s.indexOf(',') !== -1 || s.indexOf('[') !== -1 || s.indexOf(']') !== -1)) return true;
    return false;
  }

  /** Igual que FrontmatterWriter::escalar(). */
  function escalarYaml(v, enLista) {
    if (v === null || v === undefined) return '';
    if (typeof v === 'boolean') return v ? 'true' : 'false';
    if (typeof v === 'number') return String(v);
    var s = String(v);
    if (necesitaComillas(s, !!enLista)) {
      return '"' + s.replace(/\\/g, '\\\\').replace(/"/g, '\\"') + '"';
    }
    return s;
  }

  /** Líneas YAML de una clave (lista en línea si cabe en 100 caracteres; si no, en bloque). */
  function lineasCampo(clave, valor) {
    if (Array.isArray(valor)) {
      if (!valor.length) return [];
      var enLinea = '[' + valor.map(function (x) { return escalarYaml(x, true); }).join(', ') + ']';
      if (enLinea.length <= 100) return [clave + ': ' + enLinea];
      return [clave + ':'].concat(valor.map(function (x) { return '  - ' + escalarYaml(x, false); }));
    }
    if (valor === null || valor === undefined || valor === '') return [];
    return [clave + ': ' + escalarYaml(valor, false)];
  }

  /**
   * Cambia (o agrega, o quita si el valor es vacío) una clave del YAML sin tocar las demás líneas.
   * `valor` false se escribe como `false` (quien llama decide si prefiere quitar la clave).
   */
  function aplicarCampo(texto, clave, valor) {
    var limpio = normalizarSaltos(texto);
    var lineas = limpio === '' ? [] : limpio.split('\n');
    var nuevas = lineasCampo(clave, valor);
    var entrada = null;
    parseYaml(limpio).forEach(function (e) {
      if (e.clave === clave && !entrada) entrada = e;
    });
    if (entrada) {
      Array.prototype.splice.apply(lineas, [entrada.desde, entrada.hasta - entrada.desde].concat(nuevas));
    } else if (nuevas.length) {
      while (lineas.length && lineas[lineas.length - 1].trim() === '') lineas.pop();
      lineas = lineas.concat(nuevas);
    }
    return lineas.join('\n');
  }

  function tieneClave(texto, clave) {
    return parseYaml(texto).some(function (e) { return e.clave === clave; });
  }

  /** `.md` aproximado (frontmatter + cuerpo) para comparar versiones. */
  function componerMarkdown(yaml, contenido) {
    var y = normalizarSaltos(yaml).replace(/\n+$/, '');
    var c = normalizarSaltos(contenido).replace(/\n+$/, '');
    var md = y.trim() !== '' ? '---\n' + y + '\n---\n' : '';
    if (md && c) md += '\n';
    md += c;
    return md ? md + '\n' : '';
  }

  /* ------------------------------------------------------------------ *
   * Funciones puras: diferencias (sobre las partes de jsdiff.diffLines)
   * ------------------------------------------------------------------ */

  /** Partes de jsdiff → líneas {tipo: eq|add|del, texto, a, b} con número de línea viejo/nuevo. */
  function lineasDiff(partes) {
    var salida = [];
    var a = 1;
    var b = 1;
    (partes || []).forEach(function (p) {
      var texto = String(p.value);
      if (texto.slice(-1) === '\n') texto = texto.slice(0, -1);
      var lineas = texto.split('\n');
      lineas.forEach(function (l) {
        if (p.added) salida.push({ tipo: 'add', texto: l, a: null, b: b++ });
        else if (p.removed) salida.push({ tipo: 'del', texto: l, a: a++, b: null });
        else salida.push({ tipo: 'eq', texto: l, a: a++, b: b++ });
      });
    });
    return salida;
  }

  function resumenDiff(lineas) {
    var r = { agregadas: 0, quitadas: 0 };
    lineas.forEach(function (l) {
      if (l.tipo === 'add') r.agregadas++;
      if (l.tipo === 'del') r.quitadas++;
    });
    return r;
  }

  /** Vista unificada; los tramos sin cambios largos se colapsan dejando `contexto` líneas. */
  function diffUnificadoHtml(lineas, contexto) {
    var ctx = contexto === undefined ? 3 : contexto;
    var mostrar = lineas.map(function () { return false; });
    lineas.forEach(function (l, i) {
      if (l.tipo !== 'eq') {
        for (var j = Math.max(0, i - ctx); j <= Math.min(lineas.length - 1, i + ctx); j++) mostrar[j] = true;
      }
    });
    var html = '<table class="bv-diff bv-diff-unificado"><tbody>';
    var ocultas = 0;
    var vaciar = function () {
      if (ocultas > 0) {
        html += '<tr class="bv-diff-salto"><td colspan="3">… ' + ocultas + ' línea' + (ocultas === 1 ? '' : 's') + ' sin cambios …</td></tr>';
        ocultas = 0;
      }
    };
    lineas.forEach(function (l, i) {
      if (!mostrar[i]) {
        ocultas++;
        return;
      }
      vaciar();
      var signo = l.tipo === 'add' ? '+' : l.tipo === 'del' ? '−' : ' ';
      html += '<tr class="bv-diff-' + l.tipo + '"><td class="bv-diff-num">' + (l.a || '') + '</td><td class="bv-diff-num">' + (l.b || '') +
        '</td><td class="bv-diff-texto"><span class="bv-diff-signo">' + signo + '</span>' + escapeHtml(l.texto) + '</td></tr>';
    });
    vaciar();
    if (!lineas.some(function (l) { return l.tipo !== 'eq'; })) {
      html += '<tr class="bv-diff-salto"><td colspan="3">Sin diferencias.</td></tr>';
    }
    return html + '</tbody></table>';
  }

  /** Vista lado a lado: los bloques quitados y agregados seguidos se emparejan línea por línea. */
  function diffLadoALadoHtml(lineas) {
    var filas = [];
    var i = 0;
    while (i < lineas.length) {
      if (lineas[i].tipo === 'eq') {
        filas.push([lineas[i], lineas[i]]);
        i++;
        continue;
      }
      var dels = [];
      var adds = [];
      while (i < lineas.length && lineas[i].tipo === 'del') dels.push(lineas[i++]);
      while (i < lineas.length && lineas[i].tipo === 'add') adds.push(lineas[i++]);
      for (var k = 0; k < Math.max(dels.length, adds.length); k++) filas.push([dels[k] || null, adds[k] || null]);
    }
    var celda = function (l, lado) {
      if (!l) return '<td class="bv-diff-num"></td><td class="bv-diff-texto bv-diff-vacio"></td>';
      var clase = l.tipo === 'eq' ? 'eq' : l.tipo;
      return '<td class="bv-diff-num">' + ((lado === 'a' ? l.a : l.b) || '') + '</td><td class="bv-diff-texto bv-diff-' + clase + '">' + escapeHtml(l.texto) + '</td>';
    };
    var html = '<table class="bv-diff bv-diff-lado"><thead><tr><th colspan="2">Actual</th><th colspan="2">Propuesto</th></tr></thead><tbody>';
    filas.forEach(function (f) {
      html += '<tr>' + celda(f[0], 'a') + celda(f[1], 'b') + '</tr>';
    });
    return html + '</tbody></table>';
  }

  var pure = {
    escapeHtml: escapeHtml,
    normalizarSaltos: normalizarSaltos,
    leerWikilink: leerWikilink,
    textoWikilink: textoWikilink,
    extraerDestinos: extraerDestinos,
    convertirWikilinks: convertirWikilinks,
    elegirDestino: elegirDestino,
    detectarAutocompletar: detectarAutocompletar,
    insertarWikilink: insertarWikilink,
    parseYaml: parseYaml,
    leerCampos: leerCampos,
    escalarYaml: escalarYaml,
    lineasCampo: lineasCampo,
    aplicarCampo: aplicarCampo,
    tieneClave: tieneClave,
    componerMarkdown: componerMarkdown,
    lineasDiff: lineasDiff,
    resumenDiff: resumenDiff,
    diffUnificadoHtml: diffUnificadoHtml,
    diffLadoALadoHtml: diffLadoALadoHtml,
  };

  /* ------------------------------------------------------------------ *
   * Ayudas de navegador compartidas (también las usa propuestas.js)
   * ------------------------------------------------------------------ */

  /**
   * Crea un renderizador de vista previa con caché de wikilinks resueltos vía notas.buscar.
   * opts: {win, boveda, urlBuscar, urlNota(id), urlVistaPrevia, carpeta()}
   */
  function crearVistaPrevia(opts) {
    var win = opts.win;
    var cache = {}; // destino en minúsculas → {id} | null
    var pendientes = {};
    var enCurso = 0;

    function resolver(destino) {
      var k = destino.toLowerCase();
      return Object.prototype.hasOwnProperty.call(cache, k) ? cache[k] : undefined;
    }

    function buscarDestinos(destinos, alTerminar) {
      var faltan = destinos.filter(function (d) {
        var k = d.toLowerCase();
        return !Object.prototype.hasOwnProperty.call(cache, k) && !pendientes[k];
      }).slice(0, 25);
      if (!faltan.length) return;
      faltan.forEach(function (d) {
        var k = d.toLowerCase();
        pendientes[k] = true;
        enCurso++;
        var base = d.split('/').pop();
        var url = opts.urlBuscar + '?boveda=' + encodeURIComponent(opts.boveda()) + '&q=' + encodeURIComponent(base);
        win.AU.request(url).then(function (r) {
          var n = elegirDestino(d, (r && r.data) || [], opts.carpeta ? opts.carpeta() : '');
          cache[k] = n ? { id: n.id, titulo: n.titulo } : null;
        }).catch(function () {
          cache[k] = null;
        }).then(function () {
          delete pendientes[k];
          enCurso--;
          if (enCurso === 0 && alTerminar) alTerminar();
        });
      });
    }

    function render(md, destino) {
      var tieneLibs = typeof win.marked !== 'undefined' && typeof win.DOMPurify !== 'undefined';
      if (!tieneLibs) {
        // Respaldo: el servidor arma el HTML (Str::markdown con html_input=escape).
        return win.AU.request(opts.urlVistaPrevia, {
          method: 'POST',
          body: { contenido: md, boveda: opts.boveda(), ruta: opts.ruta ? opts.ruta() : null },
        }).then(function (r) {
          destino.innerHTML = r.html || '';
        }).catch(function () {
          destino.textContent = 'No se pudo armar la vista previa.';
        });
      }
      var pintar = function () {
        var conEnlaces = convertirWikilinks(md, resolver, opts.urlNota);
        var parse = win.marked.parse || win.marked;
        var html = parse.call(win.marked, conEnlaces, { gfm: true, breaks: false });
        destino.innerHTML = win.DOMPurify.sanitize(html, { USE_PROFILES: { html: true } });
      };
      pintar();
      buscarDestinos(extraerDestinos(md), pintar);
      return Promise.resolve();
    }

    return { render: render, resolver: resolver };
  }

  pure.crearVistaPrevia = crearVistaPrevia;

  /* ------------------------------------------------------------------ *
   * DOM del editor
   * ------------------------------------------------------------------ */

  function initDom(win, doc, cfg) {
    var AU = win.AU;
    var $ = function (id) { return doc.getElementById(id); };

    var els = {
      ruta: $('bv-ruta'),
      boveda: $('bv-boveda'),
      version: $('bv-version'),
      estado: $('bv-estado'),
      sucio: $('bv-sucio'),
      guardar: $('bv-guardar'),
      archivar: $('bv-archivar'),
      restaurar: $('bv-restaurar'),
      yaml: $('bv-yaml'),
      contenido: $('bv-contenido'),
      preview: $('bv-preview'),
      sugerencias: $('bv-sugerencias'),
      versiones: $('bv-versiones'),
      versionVista: $('bv-version-vista'),
      salientes: $('bv-enlaces-salientes'),
      entrantes: $('bv-enlaces-entrantes'),
      titulo: doc.querySelector('[data-bv-titulo]'),
    };

    var nota = cfg.nota;
    var editable = cfg.modo === 'crear' ? !!cfg.puedeCrear : !!(nota && nota.editable && cfg.puedeEditar);
    var estado = {
      version: nota ? nota.version : null,
      guardado: null,
      guardando: false,
    };

    var urlNota = function (id) { return cfg.urls.notaBase + '/' + id; };
    var carpetaActual = function () {
      var r = (els.ruta ? els.ruta.value : cfg.ruta) || '';
      var p = r.indexOf('/');
      return p === -1 ? '' : r.slice(0, p);
    };
    var vista = crearVistaPrevia({
      win: win,
      boveda: function () { return cfg.boveda; },
      urlBuscar: cfg.urls.buscar,
      urlVistaPrevia: cfg.urls.vistaPrevia,
      urlNota: urlNota,
      carpeta: carpetaActual,
      ruta: function () { return els.ruta ? els.ruta.value : cfg.ruta; },
    });

    /* ---------- estado guardado / cambios sin guardar ---------- */

    function instantanea() {
      return JSON.stringify([
        els.ruta ? els.ruta.value : '',
        els.yaml ? normalizarSaltos(els.yaml.value) : '',
        els.contenido ? normalizarSaltos(els.contenido.value) : '',
      ]);
    }

    function hayCambios() {
      return editable && estado.guardado !== null && instantanea() !== estado.guardado;
    }

    function marcarGuardado() {
      estado.guardado = instantanea();
      actualizarSucio();
    }

    function actualizarSucio() {
      if (els.sucio) els.sucio.hidden = !hayCambios();
    }

    win.addEventListener('beforeunload', function (e) {
      if (hayCambios()) {
        e.preventDefault();
        e.returnValue = '';
      }
    });

    /* ---------- vista previa ---------- */

    var pintarPreview = AU.debounce(function () {
      if (els.preview && els.contenido) vista.render(els.contenido.value, els.preview);
    }, 250);

    /* ---------- frontmatter: formulario ⇄ YAML ---------- */

    var campos = {
      tipo: $('bv-fm-tipo'),
      pasar_a_humano: $('bv-fm-pasar'),
      marca: $('bv-fm-marca'),
      modelo: $('bv-fm-modelo'),
      codigo: $('bv-fm-codigo'),
      estado_comercial: $('bv-fm-estado_comercial'),
    };
    var aplicaCaja = $('bv-fm-aplica');
    var aplicaInput = $('bv-fm-aplica-input');
    var aplica = [];

    function pintarAplica() {
      if (!aplicaCaja) return;
      AU.qsa('.bv-chip', aplicaCaja).forEach(function (c) { c.remove(); });
      aplica.forEach(function (valor, i) {
        var chip = doc.createElement('span');
        chip.className = 'bv-chip';
        chip.appendChild(doc.createTextNode(valor));
        if (editable) {
          var x = doc.createElement('button');
          x.type = 'button';
          x.className = 'bv-chip-quitar';
          x.setAttribute('aria-label', 'Quitar ' + valor);
          x.textContent = '×';
          x.addEventListener('click', function () {
            aplica.splice(i, 1);
            pintarAplica();
            alCambiarCampo('aplica');
          });
          chip.appendChild(x);
        }
        aplicaCaja.insertBefore(chip, aplicaInput);
      });
    }

    function camposDesdeYaml() {
      if (!els.yaml) return;
      var c = leerCampos(els.yaml.value);
      Object.keys(campos).forEach(function (k) {
        var el = campos[k];
        if (!el) return;
        if (el.type === 'checkbox') el.checked = !!c[k];
        else if (doc.activeElement !== el) el.value = c[k] || '';
      });
      aplica = c.aplica.slice();
      pintarAplica();
    }

    function alCambiarCampo(clave) {
      if (!els.yaml) return;
      var valor;
      if (clave === 'aplica') {
        valor = aplica.slice();
      } else if (clave === 'pasar_a_humano') {
        valor = !!campos.pasar_a_humano.checked;
        // `false` solo se escribe si la clave ya estaba (si no, la ausencia ya significa false).
        if (!valor && !tieneClave(els.yaml.value, clave)) return;
      } else {
        valor = campos[clave].value.trim();
      }
      els.yaml.value = aplicarCampo(els.yaml.value, clave, valor);
      actualizarSucio();
    }

    Object.keys(campos).forEach(function (k) {
      var el = campos[k];
      if (!el) return;
      el.disabled = !editable;
      el.addEventListener(el.type === 'checkbox' ? 'change' : 'input', function () { alCambiarCampo(k); });
    });

    if (aplicaInput) {
      aplicaInput.disabled = !editable;
      var agregarAplica = function () {
        var v = aplicaInput.value.replace(/,/g, ' ').trim();
        if (v && aplica.indexOf(v) === -1) {
          aplica.push(v);
          pintarAplica();
          alCambiarCampo('aplica');
        }
        aplicaInput.value = '';
      };
      aplicaInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ',') {
          e.preventDefault();
          agregarAplica();
        } else if (e.key === 'Backspace' && aplicaInput.value === '' && aplica.length) {
          aplica.pop();
          pintarAplica();
          alCambiarCampo('aplica');
        }
      });
      aplicaInput.addEventListener('change', agregarAplica);
    }

    if (els.yaml) {
      els.yaml.readOnly = !editable;
      els.yaml.addEventListener('input', AU.debounce(function () {
        camposDesdeYaml();
        actualizarSucio();
      }, 200));
    }

    /* ---------- autocompletado de [[ ---------- */

    var auto = { abierto: false, items: [], activo: 0, inicio: 0, pedido: 0 };

    function cerrarSugerencias() {
      auto.abierto = false;
      if (els.sugerencias) els.sugerencias.hidden = true;
    }

    /** Posición del cursor dentro del textarea (div espejo con los mismos estilos). */
    function coordenadasCursor(ta, pos) {
      var espejo = doc.createElement('div');
      var estilo = win.getComputedStyle(ta);
      ['boxSizing', 'width', 'fontFamily', 'fontSize', 'fontWeight', 'lineHeight', 'letterSpacing',
        'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft', 'borderTopWidth', 'borderLeftWidth',
        'tabSize', 'wordBreak'].forEach(function (p) { espejo.style[p] = estilo[p]; });
      espejo.style.position = 'absolute';
      espejo.style.visibility = 'hidden';
      espejo.style.whiteSpace = 'pre-wrap';
      espejo.style.overflowWrap = 'break-word';
      espejo.textContent = ta.value.slice(0, pos);
      var marca = doc.createElement('span');
      marca.textContent = '\u200b';
      espejo.appendChild(marca);
      doc.body.appendChild(espejo);
      var top = marca.offsetTop - ta.scrollTop;
      var left = marca.offsetLeft - ta.scrollLeft;
      var alto = parseFloat(estilo.lineHeight) || 18;
      espejo.remove();
      return { top: top + alto + 4, left: left };
    }

    function pintarSugerencias() {
      var ul = els.sugerencias;
      ul.innerHTML = '';
      if (!auto.items.length) {
        var vacio = doc.createElement('li');
        vacio.className = 'bv-sugerencia is-vacia';
        vacio.textContent = 'Sin notas que coincidan';
        ul.appendChild(vacio);
      }
      auto.items.forEach(function (n, i) {
        var li = doc.createElement('li');
        li.className = 'bv-sugerencia' + (i === auto.activo ? ' is-activa' : '');
        li.setAttribute('role', 'option');
        var t = doc.createElement('strong');
        t.textContent = n.titulo;
        var r = doc.createElement('span');
        r.textContent = n.ruta + (n.tipo ? ' · ' + n.tipo : '');
        li.appendChild(t);
        li.appendChild(r);
        li.addEventListener('mousedown', function (e) {
          e.preventDefault();
          elegirSugerencia(i);
        });
        ul.appendChild(li);
      });
      var c = coordenadasCursor(els.contenido, els.contenido.selectionStart);
      ul.style.top = Math.max(0, Math.min(c.top, els.contenido.clientHeight)) + 'px';
      ul.style.left = Math.max(0, Math.min(c.left, els.contenido.clientWidth - 260)) + 'px';
      ul.hidden = false;
      auto.abierto = true;
    }

    function elegirSugerencia(i) {
      var n = auto.items[i];
      if (!n) return;
      // Si hay otra nota activa con el mismo título en la lista, se usa la ruta para no ser ambiguo.
      var repetido = auto.items.some(function (o) { return o !== n && o.titulo.toLowerCase() === n.titulo.toLowerCase(); });
      var r = insertarWikilink(els.contenido.value, auto.inicio, els.contenido.selectionStart, repetido ? n.ruta : n.titulo);
      els.contenido.value = r.texto;
      els.contenido.setSelectionRange(r.cursor, r.cursor);
      els.contenido.focus();
      cerrarSugerencias();
      actualizarSucio();
      pintarPreview();
    }

    var pedirSugerencias = AU.debounce(function (consulta) {
      var n = ++auto.pedido;
      var url = cfg.urls.buscar + '?boveda=' + encodeURIComponent(cfg.boveda) + '&q=' + encodeURIComponent(consulta);
      AU.request(url).then(function (r) {
        if (n !== auto.pedido) return;
        auto.items = (r && r.data) || [];
        auto.activo = 0;
        pintarSugerencias();
      }).catch(cerrarSugerencias);
    }, 150);

    if (els.contenido) {
      els.contenido.readOnly = !editable;
      els.contenido.addEventListener('input', function () {
        actualizarSucio();
        pintarPreview();
        var d = detectarAutocompletar(els.contenido.value, els.contenido.selectionStart);
        if (d && editable) {
          auto.inicio = d.inicio;
          pedirSugerencias(d.consulta);
        } else {
          cerrarSugerencias();
        }
      });
      els.contenido.addEventListener('keydown', function (e) {
        if (!auto.abierto) return;
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
          e.preventDefault();
          var n = auto.items.length;
          if (!n) return;
          auto.activo = (auto.activo + (e.key === 'ArrowDown' ? 1 : n - 1)) % n;
          pintarSugerencias();
        } else if ((e.key === 'Enter' || e.key === 'Tab') && auto.items.length) {
          e.preventDefault();
          elegirSugerencia(auto.activo);
        } else if (e.key === 'Escape') {
          e.preventDefault();
          cerrarSugerencias();
        }
      });
      els.contenido.addEventListener('blur', function () { setTimeout(cerrarSugerencias, 150); });
      els.contenido.addEventListener('scroll', cerrarSugerencias);
    }

    /* ---------- guardar ---------- */

    function mensajeError(err) {
      return (err && err.data && err.data.message) || (err && err.message) || 'Ocurrió un error';
    }

    function guardar(versionForzada) {
      if (!editable || estado.guardando) return;
      if (cfg.modo === 'editar' && !hayCambios() && versionForzada === undefined) {
        AU.toast.info('No hay cambios por guardar.');
        return;
      }
      estado.guardando = true;
      if (els.guardar) els.guardar.disabled = true;

      var cuerpo = {
        ruta: els.ruta.value,
        contenido: els.contenido.value,
        frontmatter_yaml: els.yaml.value,
      };
      var peticion;
      if (cfg.modo === 'crear') {
        cuerpo.boveda = cfg.boveda;
        peticion = AU.request(cfg.urls.store, { method: 'POST', body: cuerpo });
      } else {
        cuerpo.version_base = versionForzada !== undefined ? versionForzada : estado.version;
        peticion = AU.request(cfg.urls.update, { method: 'PUT', body: cuerpo });
      }

      peticion.then(function (r) {
        AU.toast.success(r.message || 'Guardado');
        if (cfg.modo === 'crear') {
          estado.guardado = instantanea();
          win.location.href = r.redirect;
          return;
        }
        var n = r.nota || {};
        estado.version = n.version;
        if (els.version) els.version.textContent = 'v' + n.version;
        if (n.ruta && els.ruta) els.ruta.value = n.ruta;
        if (n.titulo && els.titulo) {
          els.titulo.textContent = n.titulo;
          doc.title = n.titulo + ' — Bóveda';
        }
        marcarGuardado();
        if (r.enlaces) pintarEnlaces(r.enlaces);
        cargarVersiones();
      }).catch(function (err) {
        if (err && err.status === 409 && err.data && err.data.version_actual) {
          AU.confirm({
            title: 'Alguien más cambió esta nota',
            text: mensajeError(err) + ' Si guardas encima, sus cambios quedan solo en el historial de versiones.',
            confirmText: 'Guardar encima',
            cancelText: 'Cancelar',
            tone: 'critical',
          }).then(function (res) {
            if (res.confirmed) {
              estado.guardando = false;
              guardar(err.data.version_actual);
            }
          });
          return;
        }
        AU.toast.error(mensajeError(err));
      }).then(function () {
        estado.guardando = false;
        if (els.guardar) els.guardar.disabled = false;
      });
    }

    if (els.guardar) {
      els.guardar.hidden = !editable;
      els.guardar.addEventListener('click', function () { guardar(); });
    }

    doc.addEventListener('keydown', function (e) {
      if ((e.ctrlKey || e.metaKey) && (e.key === 's' || e.key === 'S')) {
        e.preventDefault();
        guardar();
      }
    });

    if (els.ruta) {
      els.ruta.readOnly = !editable;
      els.ruta.addEventListener('input', actualizarSucio);
    }

    if (els.boveda) {
      els.boveda.addEventListener('change', function () {
        if (hayCambios() && !win.confirm('Tienes cambios sin guardar. ¿Cambiar de bóveda y perderlos?')) {
          els.boveda.value = cfg.boveda;
          return;
        }
        estado.guardado = instantanea();
        win.location.href = cfg.urls.crear + '?boveda=' + encodeURIComponent(els.boveda.value);
      });
    }

    /* ---------- archivar / restaurar ---------- */

    function cambiarEstado(url, titulo, texto, confirmar) {
      AU.confirm({ title: titulo, text: texto, confirmText: confirmar, tone: 'warning' }).then(function (res) {
        if (!res.confirmed) return;
        AU.request(url, { method: 'POST' }).then(function (r) {
          AU.toast.success(r.message || 'Listo');
          estado.guardado = instantanea();
          setTimeout(function () { win.location.reload(); }, 400);
        }).catch(function (err) { AU.toast.error(mensajeError(err)); });
      });
    }

    if (els.archivar) {
      els.archivar.addEventListener('click', function () {
        if (hayCambios()) {
          AU.toast.error('Guarda o descarta tus cambios antes de archivar.');
          return;
        }
        cambiarEstado(cfg.urls.archivar, 'Archivar nota', 'La API dejará de devolverla y los enlaces hacia ella se marcarán como rotos. Puedes restaurarla después.', 'Archivar');
      });
    }
    if (els.restaurar) {
      els.restaurar.addEventListener('click', function () {
        cambiarEstado(cfg.urls.restaurar, 'Restaurar nota', 'La nota vuelve a estar activa.', 'Restaurar');
      });
    }

    /* ---------- enlaces ---------- */

    function itemEnlace(texto, url, detalle, clase) {
      var li = doc.createElement('li');
      var nodo;
      if (url) {
        nodo = doc.createElement('a');
        nodo.href = url;
      } else {
        nodo = doc.createElement('span');
      }
      nodo.className = 'bv-enlace ' + (clase || '');
      nodo.textContent = texto;
      li.appendChild(nodo);
      if (detalle) {
        var d = doc.createElement('small');
        d.textContent = detalle;
        li.appendChild(d);
      }
      return li;
    }

    function pintarEnlaces(enlaces) {
      if (els.salientes) {
        els.salientes.innerHTML = '';
        (enlaces.salientes || []).forEach(function (e) {
          var texto = e.titulo || e.destino_texto;
          var detalle = [];
          if (e.alias) detalle.push('como «' + e.alias + '»');
          if (e.ancla) detalle.push('#' + e.ancla);
          if (e.tipo === 'frontmatter') detalle.push('campo ' + (e.campo || ''));
          var clase = '';
          if (e.tipo === 'externo') {
            clase = 'is-externo';
            detalle.push('PDF / externo');
          } else if (!e.destino_id) {
            clase = 'is-roto';
            detalle.push('roto');
          }
          els.salientes.appendChild(itemEnlace(texto, e.url, detalle.join(' · '), clase));
        });
        if (!els.salientes.children.length) els.salientes.appendChild(itemEnlace('Sin enlaces salientes', null, null, 'is-vacio'));
      }
      if (els.entrantes) {
        els.entrantes.innerHTML = '';
        (enlaces.entrantes || []).forEach(function (e) {
          els.entrantes.appendChild(itemEnlace(e.titulo, e.url, e.ruta, ''));
        });
        if (!els.entrantes.children.length) els.entrantes.appendChild(itemEnlace('Ninguna nota enlaza aquí', null, null, 'is-vacio'));
      }
    }

    /* ---------- versiones ---------- */

    function urlVersion(v, sufijo) {
      return cfg.urls.notaBase + '/' + nota.id + '/versiones/' + v + (sufijo || '');
    }

    function mostrarVersion(titulo, contenidoNodo) {
      if (!els.versionVista) return;
      els.versionVista.innerHTML = '';
      var cab = doc.createElement('div');
      cab.className = 'bv-version-vista-cab';
      var h = doc.createElement('strong');
      h.textContent = titulo;
      var cerrar = doc.createElement('button');
      cerrar.type = 'button';
      cerrar.className = 'au-btn au-btn-sm';
      cerrar.textContent = 'Cerrar';
      cerrar.addEventListener('click', function () {
        els.versionVista.hidden = true;
        els.versionVista.innerHTML = '';
      });
      cab.appendChild(h);
      cab.appendChild(cerrar);
      els.versionVista.appendChild(cab);
      els.versionVista.appendChild(contenidoNodo);
      els.versionVista.hidden = false;
    }

    function verVersion(v, conDiff) {
      AU.request(urlVersion(v)).then(function (r) {
        var d = r.data;
        if (!conDiff) {
          var pre = doc.createElement('pre');
          pre.className = 'bv-pre';
          pre.textContent = d.markdown;
          mostrarVersion('Versión ' + d.version + ' · ' + d.origen_label + (d.user ? ' · ' + d.user : ''), pre);
          return;
        }
        if (!win.Diff || !win.Diff.diffLines) {
          AU.toast.error('No se cargó la librería de diferencias (jsdiff).');
          return;
        }
        var actual = componerMarkdown(els.yaml ? els.yaml.value : '', els.contenido ? els.contenido.value : cfg.contenido);
        var lineas = lineasDiff(win.Diff.diffLines(d.markdown, actual));
        var res = resumenDiff(lineas);
        var caja = doc.createElement('div');
        caja.className = 'bv-diff-caja';
        caja.innerHTML = diffUnificadoHtml(lineas, 3);
        mostrarVersion('Diferencias: versión ' + d.version + ' → editor actual (+' + res.agregadas + ' / −' + res.quitadas + ')', caja);
      }).catch(function (err) { AU.toast.error(mensajeError(err)); });
    }

    function restaurarVersion(v) {
      var texto = 'Se crea una versión nueva con el contenido de la versión ' + v + '.';
      if (hayCambios()) texto += ' Perderás los cambios que no has guardado.';
      AU.confirm({ title: 'Restaurar versión ' + v, text: texto, confirmText: 'Restaurar', tone: 'warning' }).then(function (res) {
        if (!res.confirmed) return;
        AU.request(urlVersion(v, '/restaurar'), { method: 'POST', body: { version_base: estado.version } }).then(function (r) {
          AU.toast.success(r.message || 'Restaurada');
          estado.guardado = instantanea();
          setTimeout(function () { win.location.reload(); }, 400);
        }).catch(function (err) { AU.toast.error(mensajeError(err)); });
      });
    }

    function cargarVersiones() {
      if (!els.versiones || !cfg.urls.versiones) return;
      AU.request(cfg.urls.versiones).then(function (r) {
        els.versiones.innerHTML = '';
        (r.data || []).forEach(function (v) {
          var li = doc.createElement('li');
          li.className = 'bv-version' + (v.actual ? ' is-actual' : '');
          var info = doc.createElement('div');
          var t = doc.createElement('strong');
          t.textContent = 'v' + v.version + (v.actual ? ' (actual)' : '');
          var meta = doc.createElement('small');
          meta.textContent = [v.origen_label, v.user, v.created_at].filter(Boolean).join(' · ');
          meta.title = 'hash ' + v.hash;
          info.appendChild(t);
          info.appendChild(meta);
          var acciones = doc.createElement('div');
          acciones.className = 'bv-version-acciones';
          var boton = function (txt, fn) {
            var b = doc.createElement('button');
            b.type = 'button';
            b.className = 'au-btn au-btn-sm';
            b.textContent = txt;
            b.addEventListener('click', fn);
            acciones.appendChild(b);
          };
          boton('Ver', function () { verVersion(v.version, false); });
          boton('Diferencias', function () { verVersion(v.version, true); });
          if (editable && !v.actual) boton('Restaurar', function () { restaurarVersion(v.version); });
          li.appendChild(info);
          li.appendChild(acciones);
          els.versiones.appendChild(li);
        });
        if (!els.versiones.children.length) {
          var vacio = doc.createElement('li');
          vacio.className = 'bv-version is-vacia';
          vacio.textContent = 'Sin versiones guardadas.';
          els.versiones.appendChild(vacio);
        }
      }).catch(function () {
        els.versiones.textContent = 'No se pudo cargar el historial.';
      });
    }

    /* ---------- páginas de manuales (texto-manual) ---------- */

    function initPaginas() {
      var caja = $('bv-paginas');
      if (!caja || !cfg.urls.paginas) return;
      var desdeInput = $('bv-pag-desde');
      var info = $('bv-pag-info');
      var cantidad = 5;
      var ultima = 0;

      function cargar(desde) {
        desde = Math.max(1, parseInt(desde, 10) || 1);
        caja.textContent = 'Cargando…';
        AU.request(cfg.urls.paginas + '?desde=' + desde + '&cantidad=' + cantidad).then(function (r) {
          var d = r.data;
          ultima = d.ultima;
          caja.innerHTML = '';
          if (desdeInput) desdeInput.value = desde;
          if (info) info.textContent = d.total + ' páginas en total (última: ' + d.ultima + ')';
          d.paginas.forEach(function (p) {
            var sec = doc.createElement('section');
            sec.className = 'bv-pagina';
            var h = doc.createElement('h4');
            h.textContent = 'Pág. ' + p.numero;
            var pre = doc.createElement('pre');
            pre.className = 'bv-pre';
            pre.textContent = p.texto;
            sec.appendChild(h);
            sec.appendChild(pre);
            caja.appendChild(sec);
          });
          if (!d.paginas.length) caja.textContent = 'No hay páginas desde la ' + desde + '.';
        }).catch(function (err) {
          caja.textContent = mensajeError(err);
        });
      }

      var actual = function () { return parseInt(desdeInput ? desdeInput.value : '1', 10) || 1; };
      var alClic = function (id, fn) {
        var el = $(id);
        if (el) el.addEventListener('click', fn);
      };
      alClic('bv-pag-prev', function () { cargar(Math.max(1, actual() - cantidad)); });
      alClic('bv-pag-next', function () {
        var sig = actual() + cantidad;
        if (!ultima || sig <= ultima) cargar(sig);
      });
      alClic('bv-pag-ir', function () { cargar(actual()); });
      if (desdeInput) {
        desdeInput.addEventListener('keydown', function (e) {
          if (e.key === 'Enter') {
            e.preventDefault();
            cargar(actual());
          }
        });
      }
      cargar(1);
    }

    /* ---------- arranque ---------- */

    if (els.ruta && cfg.ruta) els.ruta.value = cfg.ruta;
    if (els.yaml) els.yaml.value = cfg.frontmatter_yaml || '';
    if (els.contenido) els.contenido.value = cfg.contenido || '';
    camposDesdeYaml();
    marcarGuardado();
    if (els.preview) vista.render(els.contenido ? els.contenido.value : (cfg.contenido || ''), els.preview);
    if (nota) {
      pintarEnlaces(cfg.enlaces || {});
      cargarVersiones();
      initPaginas();
    }
  }

  /* ------------------------------------------------------------------ *
   * Exportación UMD
   * ------------------------------------------------------------------ */

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = pure;
  }

  var win = root && typeof root === 'object' ? root : null;
  if (win && win.document) {
    win.BovedaEditor = pure;
    if (win.AU_BOVEDA_EDITOR) {
      var go = function () { initDom(win, win.document, win.AU_BOVEDA_EDITOR); };
      if (win.document.readyState === 'loading') win.document.addEventListener('DOMContentLoaded', go);
      else go();
    }
  }
})(typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : this));
