/*!
 * lector.js — Lector a doble página del Catálogo General 2026 (Mac del Norte)
 * Sin dependencias. Requiere, en este orden: catalog-data.js, mdn-paginas.js, lector.js
 *
 *   MDNLector.montar(document.getElementById('catalogo-mdn'), {
 *     pagina: 1,                 // página inicial (opcional, también ?pag=5 en la URL)
 *     logo: '/img/logo.webp',    // opcional, por defecto el de catalog-data.js
 *     whatsapp: 'https://wa.me/528135825559',
 *     incrustado: true          // dentro del layout del sitio: oculta el logo propio del lector
 *   });
 *
 * Escritorio (> 900 px): dos páginas abiertas + panel de productos a la derecha.
 * Móvil (≤ 900 px): una página que se pasa deslizando; el panel va debajo.
 * "Descargar PDF" abre un diálogo (completo · marca · pliego abierto) y usa
 * la impresión del navegador → "Guardar como PDF".
 */
(function (global) {
  'use strict';

  var ICO = {
    izq: '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>',
    der: '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>',
    menos: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5M8 11h6"/></svg>',
    mas: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5M8 11h6M11 8v6"/></svg>',
    pantalla: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg>',
    bajar: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12m0 0-5-5m5 5 5-5M4 20h16"/></svg>',
    cerrar: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>'
  };
  var TIPO = { cover: 'Portada', index: 'Índice', back: 'Contraportada', divider: 'Separador' };
  var ZOOMS = [1, 1.25, 1.5, 2];

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function corto(n) { return n === 'CNTD Electric Technology' ? 'CNTD' : n; }
  function slug(s) { return String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, ''); }
  function rango(a, b) { var r = []; for (var i = a; i <= b; i++) r.push(i); return r; }

  function Lector(raiz, op) {
    var D = global.MDN;
    if (!D || !D.pages) throw new Error('MDNLector: falta catalog-data.js');
    if (!global.MDNPaginas) throw new Error('MDNLector: falta mdn-paginas.js');
    this.D = D;
    this.op = op || {};
    this.raiz = raiz;
    this.total = D.pages.length;
    var q = Number(new URLSearchParams(location.search).get('pag'));
    this.pag = Math.max(1, Math.min(this.total, q || this.op.pagina || 1));
    this.zoom = 0;
    this.modo = 'all';
    this.cache = {};
    this.mq = global.matchMedia('(max-width: 900px)');
    this.construir();
    this.actualizar();
  }

  Lector.prototype.movil = function () { return this.mq.matches; };

  Lector.prototype.pliego = function (n) {
    n = n || this.pag;
    if (this.movil()) return [n];
    if (n <= 1) return [1];
    var L = n % 2 === 0 ? n : n - 1;
    return L + 1 <= this.total ? [L, L + 1] : [L];
  };

  Lector.prototype.irA = function (n) {
    var antes = this.pliego()[0];
    this.pag = Math.max(1, Math.min(this.total, n));
    var despues = this.pliego()[0];
    // Sentido del giro de hoja: 1 = adelante, -1 = atrás, 0 = sin animación
    this._giro = despues > antes ? 1 : despues < antes ? -1 : 0;
    this.visor.scrollTop = 0; this.visor.scrollLeft = 0;
    this.actualizar();
    if (this.op.alCambiar) this.op.alCambiar(this.pag);
  };
  Lector.prototype.paso = function (d) {
    var v = this.pliego();
    this.irA(d > 0 ? v[v.length - 1] + 1 : v[0] - 1);
  };

  // ---------------------------------------------------------------- estructura
  Lector.prototype.construir = function () {
    var D = this.D, self = this;
    var logo = this.op.logo || D.logo;
    var wa = this.op.whatsapp || D.wa;
    this.raiz.classList.add('mdn-lector');
    // Dentro de una página del sitio (con su header y footer): sin logo propio en la barra del lector
    if (this.op.incrustado) this.raiz.classList.add('mdn-incrustado');
    this.raiz.innerHTML =
      '<div class="mdn-cabecera">' +   /* div y no <header>: el CSS del sitio pinta de blanco todos los <header> */
        '<div class="mdn-barra">' +
          '<div class="mdn-marca">' +
            '<a class="mdn-logo" href="https://macdelnorte.com" aria-label="Mac del Norte, inicio"><img src="' + esc(logo) + '" alt="Mac del Norte"></a>' +
            '<div class="mdn-titulo"><b>Catálogo General 2026</b><span><i class="mdn-punto"></i>' + D.total + ' productos · Actualizado al ' + esc(D.updated) + '</span></div>' +
          '</div>' +
          '<button type="button" class="mdn-btn-pdf" data-acc="pdf">' + ICO.bajar + 'Descargar PDF</button>' +
        '</div>' +
        '<nav class="mdn-pestanas mdn-scroll" aria-label="Secciones del catálogo"></nav>' +
      '</div>' +
      '<div class="mdn-cuerpo">' +
        '<main class="mdn-principal">' +
          '<div class="mdn-herramientas" role="toolbar" aria-label="Controles del lector">' +
            '<div class="mdn-seccion"><b data-ref="titulo"></b><span data-ref="sub"></span></div>' +
            '<span class="mdn-contador" aria-live="polite" data-ref="contador"></span>' +
            '<div class="mdn-zoom">' +
              '<button type="button" class="mdn-icono" data-acc="alejar" aria-label="Alejar">' + ICO.menos + '</button>' +
              '<output data-ref="zoom">100%</output>' +
              '<button type="button" class="mdn-icono" data-acc="acercar" aria-label="Acercar">' + ICO.mas + '</button>' +
              '<span class="mdn-sep"></span>' +
              '<button type="button" class="mdn-icono" data-acc="pantalla" aria-label="Pantalla completa">' + ICO.pantalla + '</button>' +
            '</div>' +
          '</div>' +
          '<div class="mdn-escenario">' +
            '<button type="button" class="mdn-flecha" data-acc="ant" aria-label="Pliego anterior">' + ICO.izq + '</button>' +
            '<div class="mdn-visor mdn-scroll" tabindex="-1"><div class="mdn-pliego"></div></div>' +
            '<button type="button" class="mdn-flecha" data-acc="sig" aria-label="Pliego siguiente">' + ICO.der + '</button>' +
          '</div>' +
          '<div class="mdn-controles-movil mdn-solo-movil" role="toolbar" aria-label="Controles del lector">' +
            '<button type="button" class="mdn-icono" data-acc="ant" aria-label="Página anterior">' + ICO.izq + '</button>' +
            '<output aria-live="polite" data-ref="contador-m"></output>' +
            '<button type="button" class="mdn-icono" data-acc="sig" aria-label="Página siguiente">' + ICO.der + '</button>' +
            '<span class="mdn-sep"></span>' +
            '<button type="button" class="mdn-icono" data-acc="zoom-m" aria-label="Acercar">' + ICO.mas + '</button>' +
            '<button type="button" class="mdn-icono" data-acc="pantalla" aria-label="Pantalla completa">' + ICO.pantalla + '</button>' +
          '</div>' +
          '<span class="mdn-pista mdn-solo-movil">Desliza la página para avanzar o regresar</span>' +
        '</main>' +
        '<aside class="mdn-panel mdn-scroll" aria-label="Productos en estas páginas">' +
          '<div><h2 data-ref="panel-tit">En estas páginas</h2><span class="mdn-panel-sub" data-ref="panel-sub"></span></div>' +
          '<div data-ref="panel" style="display:flex;flex-direction:column;gap:14px"></div>' +
          '<div class="mdn-ayuda"><b>¿No encuentras un modelo?</b>Escríbenos y un ingeniero te ayuda. Lun a vie, 8:30 a 18:00.<a href="' + esc(wa) + '" target="_blank" rel="noopener">WhatsApp 81 3582 5559</a></div>' +
        '</aside>' +
      '</div>';

    var $ = function (s) { return self.raiz.querySelector(s); };
    this.el = {
      pestanas: $('.mdn-pestanas'), titulo: $('[data-ref="titulo"]'), sub: $('[data-ref="sub"]'),
      contador: $('[data-ref="contador"]'), contadorM: $('[data-ref="contador-m"]'), zoom: $('[data-ref="zoom"]'),
      pliego: $('.mdn-pliego'), tira: $('.mdn-tira'), panel: $('[data-ref="panel"]'), panelTit: $('[data-ref="panel-tit"]'), panelSub: $('[data-ref="panel-sub"]'),
      principal: $('.mdn-principal')
    };
    this.visor = $('.mdn-visor');

    // Pestañas (fijas)
    var tabs = [{ etiqueta: 'Inicio', rango: 'portada e índice', a: 1, b: 2 }].concat(D.brands.map(function (b) {
      return { etiqueta: corto(b.name), rango: b.start === b.end ? 'pág. ' + b.start : 'págs. ' + b.start + '–' + b.end, a: b.start, b: b.end };
    }));
    this.tabs = tabs;
    this.el.pestanas.innerHTML = tabs.map(function (t, i) {
      return '<button type="button" class="mdn-pestana" data-acc="tab" data-i="' + i + '"><b>' + esc(t.etiqueta) + '</b><small>' + esc(t.rango) + '</small></button>';
    }).join('');

    // Eventos
    this.raiz.addEventListener('click', function (e) {
      var b = e.target.closest('[data-acc]'); if (!b || !self.raiz.contains(b) || b.disabled) return;
      var a = b.getAttribute('data-acc');
      if (a === 'ant') self.paso(-1);
      else if (a === 'sig') self.paso(1);
      else if (a === 'tab') self.irA(self.tabs[+b.getAttribute('data-i')].a);
      else if (a === 'ir') self.irA(+b.getAttribute('data-n'));
      else if (a === 'acercar') { self.zoom = Math.min(ZOOMS.length - 1, self.zoom + 1); self.dibujarPliego(); }
      else if (a === 'alejar') { self.zoom = Math.max(0, self.zoom - 1); self.dibujarPliego(); }
      else if (a === 'zoom-m') { self.zoom = self.zoom === 0 ? 2 : 0; self.dibujarPliego(); }
      else if (a === 'pantalla') self.pantallaCompleta();
      else if (a === 'pdf') self.abrirPDF(b);
    });
    this.alTeclado = function (e) {
      var t = e.target && e.target.tagName;
      if (t === 'INPUT' || t === 'TEXTAREA' || t === 'SELECT' || e.target.isContentEditable) return;
      if (self.modal && !self.modal.hidden) return;
      if (e.key === 'ArrowRight' || e.key === 'PageDown') { e.preventDefault(); self.paso(1); }
      else if (e.key === 'ArrowLeft' || e.key === 'PageUp') { e.preventDefault(); self.paso(-1); }
      else if (e.key === 'Home') { e.preventDefault(); self.irA(1); }
      else if (e.key === 'End') { e.preventDefault(); self.irA(self.total); }
    };
    document.addEventListener('keydown', this.alTeclado);
    // Deslizar (móvil, sin zoom)
    var x0 = null;
    this.visor.addEventListener('pointerdown', function (e) { x0 = e.clientX; });
    this.visor.addEventListener('pointerup', function (e) {
      if (x0 == null || self.zoom !== 0) return;
      var dx = e.clientX - x0; x0 = null;
      if (Math.abs(dx) > 50) self.paso(dx < 0 ? 1 : -1);
    });
    var cambio = function () { self.actualizar(); };
    if (this.mq.addEventListener) this.mq.addEventListener('change', cambio); else this.mq.addListener(cambio);
    global.addEventListener('resize', function () { clearTimeout(self._rz); self._rz = setTimeout(function () { self.dibujarPliego(); }, 120); });
    document.addEventListener('fullscreenchange', function () { setTimeout(function () { self.dibujarPliego(); }, 60); });
  };

  // ---------------------------------------------------------------- render
  Lector.prototype.paginaWeb = function (n) {
    var self = this;
    if (!this.cache[n]) this.cache[n] = MDNPaginas.pagina(n, { medio: 'web', conId: false, alIrA: function (p) { self.irA(p); } });
    return this.cache[n];
  };

  Lector.prototype.escalaBase = function (n) {
    var movil = this.movil();
    var ancho = this.visor.clientWidth || 800;
    if (movil) return Math.min(0.9, (ancho) / 816);
    var fs = document.fullscreenElement === this.el.principal;
    var alto = fs ? global.innerHeight - 200 : Math.max(520, Math.min(global.innerHeight - 300, 900));
    this.visor.style.setProperty('--mdn-alto-visor', alto + 'px');
    this.visor.style.height = alto + 'px';
    return Math.min((alto - 8) / 1056, (ancho - 8) / (816 * n));
  };

  Lector.prototype.dibujarPliego = function () {
    var v = this.pliego(), self = this;
    if (!this.movil()) this.visor.style.height = '';
    var s = this.escalaBase(v.length) * ZOOMS[this.zoom];
    if (this.movil()) this.visor.style.height = '';
    var w = Math.round(816 * s), h = Math.round(1056 * s);
    var pl = this.el.pliego;
    var giro = this._giro; this._giro = 0;
    this.terminarGiro();
    var viejas = giro ? Array.prototype.slice.call(pl.querySelectorAll(':scope > .mdn-hoja')) : [];
    pl.classList.toggle('es-doble', v.length > 1);
    pl.textContent = '';
    v.forEach(function (n) {
      var hoja = document.createElement('div');
      hoja.className = 'mdn-hoja';
      hoja.style.width = w + 'px'; hoja.style.height = h + 'px';
      var esc_ = document.createElement('div');
      esc_.className = 'mdn-escala';
      esc_.style.transform = 'scale(' + s + ')';
      esc_.appendChild(self.paginaWeb(n));
      hoja.appendChild(esc_);
      pl.appendChild(hoja);
    });
    if (giro && viejas.length) this.animarGiro(giro, viejas, Array.prototype.slice.call(pl.children), w, h);
    this.el.zoom.textContent = Math.round(ZOOMS[this.zoom] * 100) + '%';
    this.raiz.querySelector('[data-acc="acercar"]').disabled = this.zoom >= ZOOMS.length - 1;
    this.raiz.querySelector('[data-acc="alejar"]').disabled = this.zoom <= 0;
    var zm = this.raiz.querySelector('[data-acc="zoom-m"]');
    zm.setAttribute('aria-label', this.zoom === 0 ? 'Acercar' : 'Ajustar a pantalla');
  };

  // ---------------------------------------------------------------- giro de hoja
  var reducirMovimiento = global.matchMedia ? global.matchMedia('(prefers-reduced-motion: reduce)') : { matches: false };

  Lector.prototype.terminarGiro = function () {
    if (this._finGiro) this._finGiro();
  };

  /**
   * Anima el paso de hoja. viejas/nuevas: las .mdn-hoja del pliego anterior y del nuevo (ya dibujado).
   * Pliego doble → doble: la hoja gira sobre el lomo y en su reverso trae la página nueva.
   * Una sola página (celular): la hoja se levanta desde el borde izquierdo.
   * Portada o contraportada en escritorio (cambia el ancho del pliego): entrada corta de lado.
   */
  Lector.prototype.animarGiro = function (dir, viejas, nuevas, w, h) {
    var pl = this.el.pliego, visor = this.visor, self = this;
    if (reducirMovimiento.matches || this.zoom !== 0 || !pl.animate) return;
    var DUR = 700, CURVA = 'cubic-bezier(.4, .1, .3, 1)';
    var anims = [];

    if (viejas.length !== nuevas.length) {
      anims.push(pl.animate([{ opacity: 0, transform: 'translateX(' + (dir * 40) + 'px)' }, { opacity: 1, transform: 'none' }], { duration: 380, easing: 'ease-out' }));
    } else {
      var capa = document.createElement('div'); capa.className = 'mdn-giro';
      var colocar = function (el, x) { el.style.left = x + 'px'; capa.appendChild(el); return el; };
      var cara = function (hojaEl, dorso) {
        var c = document.createElement('div'); c.className = 'mdn-giro-cara' + (dorso ? ' mdn-giro-dorso' : '');
        c.appendChild(hojaEl);
        var s = document.createElement('div'); s.className = 'mdn-giro-sombra' + (dorso ? ' es-dorso' : '');
        c.appendChild(s);
        return c;
      };
      var hoja = document.createElement('div'); hoja.className = 'mdn-giro-hoja';
      hoja.style.width = w + 'px'; hoja.style.height = h + 'px';
      var frente, dorso, angulo, sombraF, sombraD;

      if (viejas.length === 2) {
        // Adelante: la hoja derecha gira hacia la izquierda; la mitad izquierda conserva la página vieja hasta que cae la hoja
        var adelante = dir > 0;
        colocar(adelante ? viejas[0] : viejas[1], adelante ? 0 : w);
        hoja.style.left = (adelante ? w : 0) + 'px';
        hoja.style.transformOrigin = adelante ? 'left center' : 'right center';
        frente = cara(adelante ? viejas[1] : viejas[0], false);
        dorso = cara((adelante ? nuevas[0] : nuevas[1]).cloneNode(true), true);
        hoja.appendChild(frente); hoja.appendChild(dorso);
        hoja.classList.add(adelante ? 'va-izq' : 'va-der');
        angulo = adelante ? -180 : 180;
        capa.appendChild(hoja);
        pl.appendChild(capa);
        anims.push(hoja.animate([{ transform: 'rotateY(0deg)' }, { transform: 'rotateY(' + angulo + 'deg)' }], { duration: DUR, easing: CURVA }));
        sombraF = frente.lastChild; sombraD = dorso.lastChild;
        anims.push(sombraF.animate([{ opacity: 0 }, { opacity: .55, offset: .5 }, { opacity: .55 }], { duration: DUR, easing: CURVA }));
        anims.push(sombraD.animate([{ opacity: .55 }, { opacity: .55, offset: .5 }, { opacity: 0 }], { duration: DUR, easing: CURVA }));
      } else {
        // Una sola página: adelante la vieja se levanta y se va; atrás la nueva baja sobre la vieja
        hoja.style.left = '0px'; hoja.style.transformOrigin = 'left center';
        if (dir > 0) {
          frente = cara(viejas[0], false);
        } else {
          colocar(viejas[0], 0);
          frente = cara(nuevas[0].cloneNode(true), false);
        }
        hoja.appendChild(frente); capa.appendChild(hoja); pl.appendChild(capa);
        var fuera = [{ transform: 'rotateY(0deg)', opacity: 1 }, { transform: 'rotateY(-80deg)', opacity: 1, offset: .75 }, { transform: 'rotateY(-100deg)', opacity: 0 }];
        anims.push(hoja.animate(dir > 0 ? fuera : fuera.slice().reverse().map(function (k, i) { return Object.assign({}, k, { offset: i === 1 ? .25 : undefined }); }), { duration: DUR - 120, easing: CURVA }));
        sombraF = frente.lastChild;
        anims.push(sombraF.animate(dir > 0 ? [{ opacity: 0 }, { opacity: .5 }] : [{ opacity: .5 }, { opacity: 0 }], { duration: DUR - 120, easing: CURVA }));
      }
      visor.classList.add('girando');
    }

    var listo = false;
    this._finGiro = function () {
      if (listo) return; listo = true;
      self._finGiro = null;
      anims.forEach(function (a) { try { a.cancel(); } catch (e) {} });
      if (capa && capa.parentNode) capa.parentNode.removeChild(capa);
      visor.classList.remove('girando');
    };
    anims[0].onfinish = this._finGiro;
    // Respaldo: si la pestaña está en segundo plano las animaciones se detienen; la capa no debe quedarse
    setTimeout(this._finGiro, DUR + 500);
  };

  Lector.prototype.actualizar = function () {
    var D = this.D, self = this, v = this.pliego();
    if (this.movil() && v.length === 1 && this.pag !== v[0]) this.pag = v[0];
    var pags = v.map(function (n) { return D.pages[n - 1]; });

    // Título de sección
    var conMarca = pags.filter(function (p) { return p.brand; })[0];
    var familias = [];
    pags.forEach(function (p) { (p.families || []).forEach(function (f) { if (familias.indexOf(f) < 0) familias.push(f); }); });
    var marca = conMarca ? D.brands.filter(function (b) { return b.name === conMarca.brand; })[0] : null;
    var cats = [];
    pags.forEach(function (p) { (p.cats || []).forEach(function (c) { if (cats.indexOf(c) < 0) cats.push(c); }); });
    this.el.titulo.textContent = conMarca ? corto(conMarca.brand) + (familias.length ? ' · ' + familias.join(' + ') : '') : pags.map(function (p) { return TIPO[p.kind]; }).join(' · ');
    this.el.sub.textContent = marca ? (cats.length ? cats.join(' · ') + '  —  ' : '') + 'págs. ' + marca.start + '–' + marca.end + ' de la marca' : 'Catálogo General 2026 · ' + D.brands.length + ' marcas';
    this.marcaActual = marca || D.brands[0];
    var etiqueta = (v.length > 1 ? 'Págs. ' + v.join('–') : 'Pág. ' + v[0]) + ' / ' + this.total;
    this.el.contador.textContent = etiqueta;
    this.el.contadorM.textContent = etiqueta;

    // Flechas
    this.raiz.querySelectorAll('[data-acc="ant"]').forEach(function (b) { b.disabled = v[0] <= 1; });
    this.raiz.querySelectorAll('[data-acc="sig"]').forEach(function (b) { b.disabled = v[v.length - 1] >= self.total; });
    var mov = this.movil();
    this.raiz.querySelectorAll('.mdn-flecha')[0].setAttribute('aria-label', mov ? 'Página anterior' : 'Pliego anterior');
    this.raiz.querySelectorAll('.mdn-flecha')[1].setAttribute('aria-label', mov ? 'Página siguiente' : 'Pliego siguiente');

    // Pestañas
    this.el.pestanas.querySelectorAll('.mdn-pestana').forEach(function (b, i) {
      var t = self.tabs[i]; var on = v.some(function (n) { return n >= t.a && n <= t.b; });
      if (on) b.setAttribute('aria-current', 'true'); else b.removeAttribute('aria-current');
    });

    // Tira de miniaturas (se quitó del lector; solo se pinta si existe)
    if (this.el.tira) {
    var grupos = mov ? rango(1, this.total).map(function (n) { return [n]; }) : [[1]];
    if (!mov) for (var n = 2; n <= this.total; n += 2) grupos.push(n + 1 <= this.total ? [n, n + 1] : [n]);
    this.el.tira.innerHTML = grupos.map(function (g) {
      var on = g.some(function (n) { return v.indexOf(n) >= 0; });
      return '<button type="button" class="mdn-mini" data-acc="ir" data-n="' + g[0] + '"' + (on ? ' aria-current="page" data-activo="1"' : '') +
        ' aria-label="Ir a ' + (g.length > 1 ? 'las páginas ' + g.join(' y ') : 'la página ' + g[0]) + '"><span>' +
        g.map(function (n) { var k = D.pages[n - 1].kind; return '<span class="mdn-mp k-' + k + '"><i></i>' + (k === 'family' || k === 'index' ? '<em></em>' : '') + '</span>'; }).join('') +
        '</span><small>' + g.join('–') + '</small></button>';
    }).join('');
    var act = this.el.tira.querySelector('[data-activo]');
    if (act) this.el.tira.scrollTo({ left: act.offsetLeft - this.el.tira.clientWidth / 2 + act.offsetWidth / 2, behavior: 'smooth' });
    }

    // Panel de productos
    var grupos2 = [];
    pags.forEach(function (pg) {
      (pg.blocks || []).forEach(function (b) {
        var f = D.famById[b.fid];
        var items = f.products.slice(b.from, b.to);
        grupos2.push({ titulo: (f.kickerTitle || f.title) + (b.cont ? ' (cont.)' : ''), sub: items.length + (items.length === 1 ? ' modelo' : ' modelos') + ' · pág. ' + pg.n, items: items });
      });
    });
    var nProd = grupos2.reduce(function (a, g) { return a + g.items.length; }, 0);
    this.el.panelTit.textContent = mov ? 'En esta página' : 'En estas páginas';
    this.el.panelSub.textContent = nProd ? nProd + ' productos · toca uno para ver su detalle' : etiqueta;
    if (grupos2.length) {
      this.el.panel.innerHTML = grupos2.map(function (g) {
        return '<div class="mdn-grupo"><div class="mdn-grupo-tit"><b>' + esc(g.titulo) + '</b><small>' + esc(g.sub) + '</small></div>' +
          g.items.map(function (p) {
            return '<a class="mdn-prod" href="' + esc(p.storeUrl) + '" target="_blank" rel="noopener">' +
              '<span class="mdn-prod-img">' + (p.img ? '<img src="' + esc(p.img) + '" alt="" loading="lazy">' : '<span>' + esc(p.model.split('-')[0]) + '</span>') + '</span>' +
              '<span class="mdn-prod-txt"><b>' + esc(p.model) + '</b><span>' + esc(p.desc) + '</span></span></a>';
          }).join('') + '</div>';
      }).join('');
    } else {
      var sig = D.pages.filter(function (p) { return p.kind === 'family' && p.n > v[v.length - 1]; })[0];
      this.el.panel.innerHTML = '<div class="mdn-vacio"><p>Estás en ' + pags.map(function (p) { return (TIPO[p.kind] || 'productos').toLowerCase(); }).join(' y ') +
        '. Aquí no hay productos.</p><button type="button" class="mdn-btn-sec" data-acc="ir" data-n="' + (sig ? sig.n : 4) + '">' + (sig ? 'Ir a los siguientes productos' : 'Volver al inicio de productos') + '</button></div>';
    }

    this.dibujarPliego();
  };

  Lector.prototype.pantallaCompleta = function () {
    var el = this.el.principal;
    if (document.fullscreenElement) document.exitFullscreen();
    else if (el.requestFullscreen) el.requestFullscreen();
  };

  // ---------------------------------------------------------------- PDF
  Lector.prototype.opcionesPDF = function () {
    var D = this.D, v = this.pliego(), b = this.marcaActual, t = this.total;
    var tituloPliego = this.el.titulo.textContent;
    return [
      { id: 'all', etiqueta: 'Catálogo completo', sub: 'Todas las marcas, de la portada a la contraportada', paginas: rango(1, t), archivo: 'completo' },
      { id: 'brand', etiqueta: 'Solo ' + corto(b.name), sub: 'Portada + págs. ' + b.start + '–' + b.end + ' + contraportada', paginas: [1].concat(rango(b.start, b.end), [t]), archivo: slug(corto(b.name)) },
      { id: 'spread', etiqueta: v.length > 1 ? 'Pliego abierto' : 'Página abierta', sub: (v.length > 1 ? 'Págs. ' + v.join(' y ') : 'Pág. ' + v[0]) + ' · ' + tituloPliego, paginas: v.slice(), archivo: 'pags-' + v.join('-') }
    ];
  };

  Lector.prototype.abrirPDF = function (origen) {
    var self = this;
    this.origenFoco = origen || document.activeElement;
    if (!this.modal) {
      this.modal = document.createElement('div');
      this.modal.className = 'mdn-modal';
      this.modal.hidden = true;
      this.modal.innerHTML =
        '<button type="button" class="mdn-modal-fondo" data-x="cerrar" aria-label="Cerrar" tabindex="-1"></button>' +
        '<section class="mdn-dialogo" role="dialog" aria-modal="true" aria-labelledby="mdn-dlg-t">' +
          '<div class="mdn-dlg-cab"><div><h2 id="mdn-dlg-t">Descargar PDF</h2><p>Las páginas del PDF son las mismas que ves en el lector, tamaño carta y con enlaces activos.</p></div>' +
          '<button type="button" class="mdn-cerrar" data-x="cerrar" aria-label="Cerrar">' + ICO.cerrar + '</button></div>' +
          '<fieldset class="mdn-opciones"><legend class="mdn-sr">Qué incluir en el PDF</legend></fieldset>' +
          '<div class="mdn-previa"><span>Vista previa</span><div class="mdn-previa-hojas"></div>' +
            '<dl class="mdn-ficha"><dt>Archivo</dt><dd class="mono" data-x="archivo"></dd><dt>Páginas</dt><dd data-x="cuenta"></dd><dt>Tamaño</dt><dd>Carta (8.5 × 11 in), vertical</dd><dt>Enlaces</dt><dd>Índice y WhatsApp activos · QR en cada pie de página</dd></dl>' +
          '</div>' +
          '<div class="mdn-dlg-pie"><button type="button" class="mdn-generar" data-x="generar"></button><small>Se abre el diálogo de impresión: elige «Guardar como PDF» como destino.</small></div>' +
        '</section>';
      document.body.appendChild(this.modal);
      this.modal.addEventListener('click', function (e) {
        var b = e.target.closest('[data-x]'); if (!b) return;
        var x = b.getAttribute('data-x');
        if (x === 'cerrar') self.cerrarPDF();
        else if (x === 'generar') self.generarPDF();
      });
      this.modal.addEventListener('change', function (e) {
        if (e.target.name === 'mdn-pdf') { self.modo = e.target.value; self.pintarPrevia(); }
      });
      this.modal.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { e.preventDefault(); self.cerrarPDF(); }
        if (e.key === 'Tab') {
          var f = self.modal.querySelectorAll('.mdn-dialogo button, .mdn-dialogo input');
          f = Array.prototype.filter.call(f, function (x) { return !x.disabled && x.offsetParent !== null && (x.type !== 'radio' || x.checked); });
          if (!f.length) return;
          if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
          else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
        }
      });
    }
    var ops = this.opcionesPDF();
    if (!ops.some(function (o) { return o.id === self.modo; })) this.modo = 'all';
    this.modal.querySelector('.mdn-opciones').innerHTML = '<legend class="mdn-sr">Qué incluir en el PDF</legend>' + ops.map(function (o) {
      var n = o.paginas.length;
      return '<label class="mdn-opcion"><input type="radio" name="mdn-pdf" value="' + o.id + '"' + (o.id === self.modo ? ' checked' : '') + '>' +
        '<span><b>' + esc(o.etiqueta) + '</b><small>' + esc(o.sub) + '</small></span><output>' + n + (n === 1 ? ' pág.' : ' págs.') + '</output></label>';
    }).join('');
    this.pintarPrevia();
    this.modal.hidden = false;
    var r = this.modal.querySelector('input:checked'); if (r) r.focus();
  };

  Lector.prototype.seleccionPDF = function () {
    var self = this;
    return this.opcionesPDF().filter(function (o) { return o.id === self.modo; })[0] || this.opcionesPDF()[0];
  };

  Lector.prototype.pintarPrevia = function () {
    var sel = this.seleccionPDF(), cont = this.modal.querySelector('.mdn-previa-hojas');
    cont.textContent = '';
    sel.paginas.slice(0, 4).forEach(function (n) {
      var fig = document.createElement('figure');
      var hoja = document.createElement('div'); hoja.className = 'mdn-previa-hoja';
      var inner = document.createElement('div'); inner.appendChild(MDNPaginas.pagina(n, { medio: 'print', conId: false }));
      inner.setAttribute('aria-hidden', 'true');
      inner.querySelectorAll('a,button').forEach(function (a) { a.setAttribute('tabindex', '-1'); });
      hoja.appendChild(inner); fig.appendChild(hoja);
      var cap = document.createElement('figcaption'); cap.textContent = 'pág. ' + n; fig.appendChild(cap);
      cont.appendChild(fig);
    });
    if (sel.paginas.length > 4) { var m = document.createElement('span'); m.className = 'mdn-previa-mas'; m.textContent = '+' + (sel.paginas.length - 4) + ' más'; cont.appendChild(m); }
    var n = sel.paginas.length;
    this.modal.querySelector('[data-x="archivo"]').textContent = 'MacDelNorte-Catalogo2026-' + sel.archivo + '.pdf';
    this.modal.querySelector('[data-x="cuenta"]').textContent = n + (n === 1 ? ' página' : ' páginas');
    this.modal.querySelector('[data-x="generar"]').textContent = 'Generar PDF · ' + n + (n === 1 ? ' página' : ' páginas');
  };

  Lector.prototype.cerrarPDF = function () {
    if (!this.modal) return;
    this.modal.hidden = true;
    if (this.origenFoco && this.origenFoco.focus) this.origenFoco.focus();
  };

  Lector.prototype.generarPDF = function () {
    var sel = this.seleccionPDF();
    this.cerrarPDF();
    MDNLector.imprimir(sel.paginas, { titulo: 'MacDelNorte-Catalogo2026-' + sel.archivo });
  };

  // ---------------------------------------------------------------- API pública
  var MDNLector = {
    montar: function (raiz, op) { return new Lector(raiz, op); },
    /**
     * Imprime (o guarda como PDF) las páginas indicadas usando el diálogo del navegador.
     * paginas: array de números de página. op.titulo: nombre sugerido del archivo.
     */
    imprimir: function (paginas, op) {
      op = op || {};
      var aviso = document.querySelector('.mdn-aviso');
      if (!aviso) { aviso = document.createElement('div'); aviso.className = 'mdn-aviso'; aviso.setAttribute('role', 'status'); document.body.appendChild(aviso); }
      aviso.textContent = 'Preparando ' + paginas.length + (paginas.length === 1 ? ' página' : ' páginas') + ' para PDF…';
      aviso.hidden = false;
      var raiz = document.querySelector('.mdn-impresion');
      if (!raiz) { raiz = document.createElement('div'); raiz.className = 'mdn-impresion'; document.body.appendChild(raiz); }
      raiz.textContent = '';
      paginas.forEach(function (n) {
        var h = document.createElement('div'); h.className = 'mdn-hoja-print';
        h.appendChild(MDNPaginas.pagina(n, { medio: 'print' }));
        raiz.appendChild(h);
      });
      var tituloAnt = document.title;
      if (op.titulo) document.title = op.titulo;
      // Espera a que carguen imágenes y fuentes antes de imprimir
      var imgs = Array.prototype.slice.call(raiz.querySelectorAll('img'));
      var listas = imgs.map(function (im) { return im.complete ? Promise.resolve() : new Promise(function (r) { im.onload = im.onerror = r; }); });
      var fuentes = document.fonts && document.fonts.ready ? document.fonts.ready : Promise.resolve();
      var tope = new Promise(function (r) { setTimeout(r, 6000); });
      Promise.race([Promise.all(listas.concat([fuentes])), tope]).then(function () {
        aviso.hidden = true;
        document.body.classList.add('mdn-imprimiendo');
        var fin = function () {
          document.body.classList.remove('mdn-imprimiendo');
          raiz.textContent = '';
          document.title = tituloAnt;
          global.removeEventListener('afterprint', fin);
        };
        global.addEventListener('afterprint', fin);
        setTimeout(function () { global.print(); }, 50);
      });
    }
  };
  global.MDNLector = MDNLector;
})(window);
