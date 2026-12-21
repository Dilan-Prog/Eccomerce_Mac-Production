/*!
 * Bóveda · propuestas de la IA.
 *  - Tabla (admin-ui/boveda/propuestas/index.blade.php): window.AU_BOVEDA_PROPUESTAS.
 *  - Revisión (admin-ui/boveda/propuestas/show.blade.php): window.AU_BOVEDA_PROPUESTA.
 * La revisión usa las funciones de window.BovedaEditor (editor.js, cargado antes) para las
 * diferencias por línea (jsdiff diff@5.2.0) y la vista previa (marked + DOMPurify).
 */
(function (win, doc) {
  'use strict';

  var AU = win.AU;
  if (!AU) return;

  function mensajeError(err) {
    return (err && err.data && err.data.message) || (err && err.message) || 'Ocurrió un error';
  }

  /* ------------------------------------------------------------------ *
   * Tabla
   * ------------------------------------------------------------------ */

  function initTabla(cfg) {
    var filtroBoveda = doc.getElementById('bv-filtro-boveda');
    var params = new URLSearchParams(win.location.search);
    if (filtroBoveda && params.get('boveda')) filtroBoveda.value = params.get('boveda');

    class TablaPropuestas extends AU.AdminTable {
      buildQuery() {
        var q = super.buildQuery();
        return filtroBoveda && filtroBoveda.value ? q + '&boveda=' + encodeURIComponent(filtroBoveda.value) : q;
      }
    }

    var tabla = new TablaPropuestas({
      el: '#bv-propuestas-tabla',
      endpoint: cfg.tableData,
      rowSelectable: false,
      initialFilter: params.get('filter'),
    });

    if (filtroBoveda) {
      filtroBoveda.addEventListener('change', function () {
        tabla.state.page = 1;
        tabla.fetchData();
      });
    }

    AU.on(doc.querySelector('#bv-propuestas-tabla'), 'click', 'tbody tr[data-row-id]', function (e, tr) {
      if (e.target.closest('.au-col-actions') || e.target.closest('a,button')) return;
      win.location.href = cfg.base + '/' + encodeURIComponent(tr.getAttribute('data-row-id'));
    });
  }

  /* ------------------------------------------------------------------ *
   * Revisión (diferencias, vista previa, aprobar / rechazar)
   * ------------------------------------------------------------------ */

  function initRevision(cfg) {
    var BE = win.BovedaEditor;
    var $ = function (id) { return doc.getElementById(id); };
    var els = {
      ruta: $('bv-prop-ruta'),
      yaml: $('bv-prop-yaml'),
      contenido: $('bv-prop-contenido'),
      diff: $('bv-prop-diff'),
      resumen: $('bv-prop-resumen'),
      preview: $('bv-prop-preview'),
      comentario: $('bv-prop-comentario'),
      aprobar: $('bv-prop-aprobar'),
      rechazar: $('bv-prop-rechazar'),
      restablecer: $('bv-prop-restablecer'),
    };
    var editable = cfg.pendiente && cfg.puedeRevisar && !cfg.notaSoloLectura;
    var modo = 'unificado';
    var enviando = false;

    if (els.yaml) {
      els.yaml.value = cfg.propuesta.frontmatter_yaml || '';
      els.yaml.readOnly = !editable;
    }
    if (els.contenido) {
      els.contenido.value = cfg.propuesta.contenido || '';
      els.contenido.readOnly = !editable;
    }
    if (els.ruta) {
      els.ruta.value = cfg.ruta || '';
      els.ruta.readOnly = !editable;
    }

    var actualMd = cfg.actual ? BE.componerMarkdown(cfg.actual.frontmatter_yaml, cfg.actual.contenido) : '';

    function pintarDiff() {
      if (!els.diff) return;
      if (!win.Diff || !win.Diff.diffLines) {
        els.diff.textContent = 'No se cargó la librería de diferencias (jsdiff).';
        return;
      }
      var propuestoMd = BE.componerMarkdown(els.yaml ? els.yaml.value : '', els.contenido ? els.contenido.value : '');
      var lineas = BE.lineasDiff(win.Diff.diffLines(actualMd, propuestoMd));
      var r = BE.resumenDiff(lineas);
      els.diff.innerHTML = modo === 'lado' ? BE.diffLadoALadoHtml(lineas) : BE.diffUnificadoHtml(lineas, 3);
      if (els.resumen) {
        els.resumen.textContent = cfg.actual
          ? '+' + r.agregadas + ' líneas / −' + r.quitadas + ' líneas respecto a la versión ' + cfg.actual.version
          : 'Nota nueva: ' + r.agregadas + ' líneas';
      }
    }

    var vista = BE.crearVistaPrevia({
      win: win,
      boveda: function () { return cfg.boveda; },
      urlBuscar: cfg.urls.buscar,
      urlVistaPrevia: cfg.urls.vistaPrevia,
      urlNota: function (id) { return cfg.urls.notaBase + '/' + id; },
      carpeta: function () {
        var r = els.ruta ? els.ruta.value : (cfg.ruta || '');
        return r.indexOf('/') === -1 ? '' : r.slice(0, r.indexOf('/'));
      },
      ruta: function () { return els.ruta ? els.ruta.value : cfg.ruta; },
    });

    var actualizar = AU.debounce(function () {
      pintarDiff();
      if (els.preview) vista.render(els.contenido ? els.contenido.value : '', els.preview);
    }, 250);

    [els.yaml, els.contenido].forEach(function (el) {
      if (el) el.addEventListener('input', actualizar);
    });

    AU.qsa('[data-bv-diff-modo]').forEach(function (b) {
      b.addEventListener('click', function () {
        modo = b.getAttribute('data-bv-diff-modo');
        AU.qsa('[data-bv-diff-modo]').forEach(function (o) { o.classList.toggle('is-activo', o === b); });
        pintarDiff();
      });
    });

    if (els.restablecer) {
      els.restablecer.hidden = !editable;
      els.restablecer.addEventListener('click', function () {
        els.yaml.value = cfg.propuesta.frontmatter_yaml || '';
        els.contenido.value = cfg.propuesta.contenido || '';
        if (els.ruta) els.ruta.value = cfg.ruta || '';
        actualizar();
      });
    }

    function enviar(url, cuerpo, ok) {
      if (enviando) return;
      enviando = true;
      [els.aprobar, els.rechazar].forEach(function (b) { if (b) b.disabled = true; });
      AU.request(url, { method: 'POST', body: cuerpo }).then(function (r) {
        AU.toast.success(r.message || 'Listo');
        setTimeout(function () { win.location.href = r.redirect || ok; }, 500);
      }).catch(function (err) {
        AU.toast.error(mensajeError(err));
        enviando = false;
        [els.aprobar, els.rechazar].forEach(function (b) { if (b) b.disabled = false; });
      });
    }

    if (els.aprobar) {
      els.aprobar.addEventListener('click', function () {
        var texto = cfg.notaNueva
          ? 'Se crea la nota en «' + (els.ruta ? els.ruta.value : cfg.ruta) + '».'
          : 'Se guarda como una versión nueva de la nota (origen: propuesta).';
        if (cfg.conflicto) texto += ' Ojo: la nota cambió desde que la IA hizo la propuesta; revisa las diferencias.';
        AU.confirm({ title: 'Aprobar propuesta', text: texto, confirmText: 'Aprobar', tone: 'warning' }).then(function (res) {
          if (!res.confirmed) return;
          var cuerpo = {
            contenido: els.contenido.value,
            frontmatter_yaml: els.yaml.value,
            comentario: els.comentario ? els.comentario.value : '',
          };
          if (cfg.notaNueva && els.ruta) cuerpo.ruta = els.ruta.value;
          enviar(cfg.urls.aprobar, cuerpo, cfg.urls.index);
        });
      });
    }

    if (els.rechazar) {
      els.rechazar.addEventListener('click', function () {
        AU.confirm({
          title: 'Rechazar propuesta',
          text: 'La propuesta queda como rechazada y no cambia ninguna nota.',
          confirmText: 'Rechazar',
          tone: 'critical',
        }).then(function (res) {
          if (!res.confirmed) return;
          enviar(cfg.urls.rechazar, { comentario: els.comentario ? els.comentario.value : '' }, cfg.urls.index);
        });
      });
    }

    pintarDiff();
    if (els.preview) vista.render(els.contenido ? els.contenido.value : '', els.preview);
  }

  function arrancar() {
    if (win.AU_BOVEDA_PROPUESTAS && AU.AdminTable) initTabla(win.AU_BOVEDA_PROPUESTAS);
    if (win.AU_BOVEDA_PROPUESTA && win.BovedaEditor) initRevision(win.AU_BOVEDA_PROPUESTA);
  }

  if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', arrancar);
  else arrancar();
})(window, document);
