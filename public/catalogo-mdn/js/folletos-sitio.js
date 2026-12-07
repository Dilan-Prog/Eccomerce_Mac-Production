/*!
 * folletos-sitio.js — Monta el lector dentro de una página de macdelnorte.com (con su header y footer).
 * En este modo la barra del lector no se queda fija (el header del sitio ya lo hace) y no repite el logo.
 */
(function () {
  'use strict';
  var raiz = document.getElementById('catalogo-mdn');
  if (!raiz || !window.MDNLector) return;
  MDNLector.montar(raiz, { incrustado: true });
})();
