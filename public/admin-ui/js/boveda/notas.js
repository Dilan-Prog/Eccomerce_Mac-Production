/*!
 * Bóveda · tabla de notas (admin-ui/boveda/notas/index.blade.php).
 * Usa AU.AdminTable (js/table/admin-table.js) y agrega los filtros de bóveda, carpeta, tipo y
 * sensibles al query string sin tocar el motor compartido (igual que web-leads).
 * Configuración: window.AU_BOVEDA_NOTAS = {tableData, notaBase, crear, carpetas: {boveda: [...]}}.
 */
(function (win, doc) {
  'use strict';

  var cfg = win.AU_BOVEDA_NOTAS;
  if (!cfg || !win.AU || !win.AU.AdminTable) return;
  var AU = win.AU;

  var filtros = {
    boveda: doc.getElementById('bv-filtro-boveda'),
    carpeta: doc.getElementById('bv-filtro-carpeta'),
    tipo: doc.getElementById('bv-filtro-tipo'),
    sensible: doc.getElementById('bv-filtro-sensible'),
  };
  var nuevaNota = doc.getElementById('bv-nueva-nota');

  // Recuerda los filtros en la URL (?boveda=…) para que "Atrás" desde el editor los conserve.
  var params = new URLSearchParams(win.location.search);
  Object.keys(filtros).forEach(function (k) {
    if (filtros[k] && params.get(k) !== null) filtros[k].value = params.get(k);
  });

  function pintarCarpetas() {
    var sel = filtros.carpeta;
    if (!sel) return;
    var elegida = sel.value;
    var boveda = filtros.boveda ? filtros.boveda.value : '';
    var lista = [];
    Object.keys(cfg.carpetas || {}).forEach(function (b) {
      if (!boveda || b === boveda) lista = lista.concat(cfg.carpetas[b]);
    });
    lista = lista.filter(function (c, i) { return lista.indexOf(c) === i; }).sort();
    sel.innerHTML = '';
    var todas = doc.createElement('option');
    todas.value = '';
    todas.textContent = 'Todas las carpetas';
    sel.appendChild(todas);
    lista.forEach(function (c) {
      var o = doc.createElement('option');
      o.value = c;
      o.textContent = c === '(raiz)' ? '(raíz)' : c;
      sel.appendChild(o);
    });
    sel.value = lista.indexOf(elegida) !== -1 ? elegida : '';
  }

  pintarCarpetas();

  function filtrosQuery() {
    var q = '';
    Object.keys(filtros).forEach(function (k) {
      if (filtros[k] && filtros[k].value) q += '&' + k + '=' + encodeURIComponent(filtros[k].value);
    });
    return q;
  }

  // Subclase para que hasta la primera petición (la hace el constructor) lleve los filtros.
  class TablaNotas extends AU.AdminTable {
    buildQuery() {
      return super.buildQuery() + filtrosQuery();
    }
  }

  var tabla = new TablaNotas({
    el: '#bv-notas-tabla',
    endpoint: cfg.tableData,
    rowSelectable: false,
    initialFilter: params.get('filter'),
  });

  function actualizarUrl() {
    var p = new URLSearchParams();
    Object.keys(filtros).forEach(function (k) {
      if (filtros[k] && filtros[k].value) p.set(k, filtros[k].value);
    });
    var qs = p.toString();
    win.history.replaceState(null, '', win.location.pathname + (qs ? '?' + qs : ''));
    if (nuevaNota) {
      var n = new URLSearchParams();
      if (filtros.boveda && filtros.boveda.value) n.set('boveda', filtros.boveda.value);
      if (filtros.carpeta && filtros.carpeta.value) n.set('carpeta', filtros.carpeta.value);
      nuevaNota.href = cfg.crear + (n.toString() ? '?' + n.toString() : '');
    }
  }

  Object.keys(filtros).forEach(function (k) {
    if (!filtros[k]) return;
    filtros[k].addEventListener('change', function () {
      if (k === 'boveda') pintarCarpetas();
      actualizarUrl();
      tabla.state.page = 1;
      tabla.fetchData();
    });
  });
  actualizarUrl();

  // Clic en la fila (fuera de Acciones) abre el editor de la nota.
  AU.on(doc.querySelector('#bv-notas-tabla'), 'click', 'tbody tr[data-row-id]', function (e, tr) {
    if (e.target.closest('.au-col-actions') || e.target.closest('a,button')) return;
    var url = cfg.notaBase + '/' + encodeURIComponent(tr.getAttribute('data-row-id'));
    if (e.ctrlKey || e.metaKey) win.open(url, '_blank');
    else win.location.href = url;
  });
})(window, document);
