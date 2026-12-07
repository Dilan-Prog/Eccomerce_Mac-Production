/*!
 * catalog-data.js — Arma window.MDN (marcas, familias, productos y plan de páginas)
 * a partir de los productos REALES activos (window.MDN_FUENTE, viene de la base de datos)
 * y de las reglas de presentación (window.MDN_CONFIG, js/familias.js).
 *
 * Orden de carga:  catalogo-fuente.js (o /catalogo/fuente.js) → familias.js → catalog-data.js → mdn-paginas.js → lector.js
 * Nada de aquí se edita para actualizar el inventario: si se activa o desactiva un producto en el sitio, cambia el catálogo.
 */
(function () {
  'use strict';
  var FUENTE = window.MDN_FUENTE, CFG = window.MDN_CONFIG;
  if (!FUENTE || !CFG) { console.error('Catálogo: falta MDN_FUENTE o MDN_CONFIG'); return; }

  var SITIO = CFG.sitio.replace(/\/$/, '');
  // Carpeta del paquete, para rutas relativas como img/qr-tienda.svg (funciona desde /catalogo y desde /catalogo-mdn/)
  var BASE = (typeof document !== 'undefined' && document.currentScript && document.currentScript.src || '').replace(/js\/[^/]*$/, '');
  function local(r) { return !r || /^(https?:|data:|\/)/.test(r) ? r : BASE + r; }
  var WA = CFG.whatsapp;
  var CAP = CFG.capacidad || { L: 44, M: 20 };
  var TEMAS = ['navy', 'light', 'deep', 'steel'];
  var MESES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

  // ---------- Utilidades de texto ----------
  function limpia(s) { return String(s || '').replace(/\s+/g, ' ').trim(); }
  function sinAcentos(s) { return s.normalize('NFD').replace(/[̀-ͯ]/g, ''); }
  function slugify(s) { return sinAcentos(s).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, ''); }
  function url(u) { if (!u) return null; try { return encodeURI(decodeURI(u)); } catch (e) { return u; } }
  function catNombre(c) { return (CFG.categorias && CFG.categorias[c]) || c; }
  function esMayusculas(s) { var l = s.replace(/[^A-Za-zÁÉÍÓÚÑáéíóúñ]/g, ''); return l.length > 3 && l === l.toUpperCase(); }
  function fraseCase(s) { s = s.toLowerCase(); return s.charAt(0).toUpperCase() + s.slice(1); }
  function corta(s, n) { if (s.length <= n) return s; var c = s.slice(0, n); var i = c.lastIndexOf(' '); return (i > n * 0.6 ? c.slice(0, i) : c).replace(/[\s,;:·\-–|/(]+$/, '') + '…'; }
  function escRe(s) { return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }

  // Modelo: el campo de la BD si es usable; si no, el primer código con dígitos del nombre
  function modeloDe(p) {
    var m = limpia(p.modelo);
    m = m.replace(/\s*-\s*/g, '-');
    if (/^[A-Z][A-Z0-9]{2,}\s+\d[\d-]+$/.test(m)) m = m.replace(/\s+/g, '-');   // "TVEZGR   60-000-…" → "TVEZGR-60-000-…"
    if (m && !/^https?:/i.test(m) && m.length <= 34 && /\d/.test(m) && /[A-Z]/i.test(m)) return m;
    var cod = limpia(p.nombre).match(/[A-Z0-9][A-Z0-9.]*[-/.][A-Z0-9][A-Z0-9\-/.]*/i);
    if (cod && /\d/.test(cod[0]) && /[A-Z]/i.test(cod[0]) && cod[0].length >= 4) return cod[0].replace(/[-/.]+$/, '');
    return m && m.length <= 34 && !/^https?:/i.test(m) ? m : corta(limpia(p.nombre), 26);
  }
  // Descripción corta: el nombre sin el modelo, sin ruido, en minúsculas si viene todo en mayúsculas
  function descDe(p, modelo, base) {
    var d = limpia(p.nombre);
    if (modelo) d = d.replace(new RegExp(escRe(modelo).replace(/-/g, '\\s*-\\s*'), 'ig'), ' ');
    d = limpia(d.replace(/\(\s*\)|\)\s*>\s*0/g, ' ')).replace(/^[\s,;:·\-–|]+|[\s,;:·\-–|]+$/g, '');
    if (d.length < 3) d = base || '';
    return corta(d, 54);
  }
  function fecha(iso) { var p = (iso || '').split('-'); return p.length === 3 ? (+p[2]) + ' de ' + MESES[+p[1] - 1] + ' de ' + p[0] : iso; }

  // ---------- Marcas ----------
  var cfgMarca = {}; (CFG.marcas || []).forEach(function (m) { cfgMarca[m.bd] = m; });
  var ordenMarcas = (CFG.marcas || []).map(function (m) { return m.bd; });
  (FUENTE.marcas || []).forEach(function (m) { if (ordenMarcas.indexOf(m.nombre) < 0) ordenMarcas.push(m.nombre); });
  var logoBD = {}; (FUENTE.marcas || []).forEach(function (m) { logoBD[m.nombre] = m.logo; });
  function nombreMarca(bd) { return (cfgMarca[bd] && cfgMarca[bd].nombre) || bd; }

  // ---------- Reglas → familias ----------
  var reglas = (CFG.familias || []).map(function (r) {
    return Object.assign({}, r, { re: r.si && r.si.nombre ? new RegExp(r.si.nombre, 'i') : null });
  });
  // Varias reglas pueden compartir id (otra forma de reconocer la misma familia): título, colores y orden salen de la primera
  var base = {};
  reglas.forEach(function (r) { if (!base[r.id]) base[r.id] = r; });
  function coincide(r, p) {
    var s = r.si || {};
    if (s.marca && s.marca !== p.marca) return false;
    if (s.categoria && s.categoria.indexOf(p.categoria) < 0) return false;
    if (s.subcategoria && s.subcategoria.indexOf(p.subcategoria) < 0) return false;
    if (s.familia && s.familia.indexOf(p.familia) < 0) return false;
    if (r.re && !r.re.test(p.nombre + ' ' + p.modelo)) return false;
    return true;
  }

  var F = [], famById = {}, auto = 0;
  function familiaPara(p) {
    for (var i = 0; i < reglas.length; i++) if (coincide(reglas[i], p)) return crear(reglas[i].id, base[reglas[i].id], p);
    var clave = 'auto-' + slugify(p.marca + '-' + p.categoria + '-' + (p.subcategoria || ''));
    return crear(clave, { titulo: p.subcategoria || catNombre(p.categoria) || 'Otros productos', frase: '', tema: TEMAS[auto++ % 4], textura: 'grid' }, p);
  }
  function crear(id, r, p) {
    if (famById[id]) return famById[id];
    var f = {
      id: id, brand: nombreMarca(p.marca), brandBD: p.marca, cat: catNombre(p.categoria),
      title: r.titulo, tab: r.pestana || r.titulo, kickerTitle: r.kicker || undefined, base: '',
      phrase: r.frase || '', theme: r.tema || 'navy', tex: r.textura || 'grid', layout: r.mosaico ? 'mosaic' : undefined,
      products: [], orden: reglas.indexOf(r), heroeRe: r.heroe ? new RegExp(r.heroe, 'i') : null
    };
    famById[id] = f; F.push(f); return f;
  }

  // ---------- Productos ----------
  var P = [];
  FUENTE.productos.forEach(function (raw) {
    var f = familiaPara(raw);
    var model = modeloDe(raw);
    var name = limpia(raw.nombre);
    var sku = raw.sku && raw.sku.length > 3 && !/^sku$/i.test(raw.sku) ? raw.sku : null;
    var sub = raw.subcategoria || catNombre(raw.categoria);
    var p = {
      id: 'p' + raw.id, dbId: raw.id, fam: f.id, brand: f.brand, cat: f.cat, sub: sub,
      model: model, desc: descDe(raw, model, sub), name: name, sku: sku,
      img: url(raw.img), slug: raw.slug || slugify(name),
      fichaUrl: raw.ficha ? url(raw.ficha) : null
    };
    p.ficha = !!p.fichaUrl;
    p.storeUrl = SITIO + '/product-detail/' + encodeURIComponent(p.slug);
    p.meta = ['Modelo ' + p.model, p.sku && 'SKU ' + p.sku].filter(Boolean).join(' · ');
    p.waUrl = 'https://wa.me/' + WA + '?text=' + encodeURIComponent('Hola, quiero cotizar: ' + name + (sku ? ' (SKU ' + sku + ')' : '') + '. Lo vi en el Catálogo General ' + FUENTE.actualizado.slice(0, 4) + '.');
    p.hasImg = !!p.img; p.noImg = !p.img; p.phLabel = p.model;
    f.products.push(p); P.push(p);
  });

  // Orden dentro de cada familia: primero con foto (para el producto héroe), luego por modelo
  var cmp = new Intl.Collator('es', { numeric: true, sensitivity: 'base' }).compare;
  F.forEach(function (f) {
    f.products.sort(function (a, b) { return (b.hasImg - a.hasImg) || cmp(a.model, b.model); });
    // El primero con foto va al frente; el resto en orden de modelo para que la tabla sea legible
    var heroe = (f.heroeRe && f.products.filter(function (p) { return p.hasImg && f.heroeRe.test(p.model + ' ' + p.name); })[0]) || f.products[0];
    f.products = [heroe].concat(f.products.filter(function (p) { return p !== heroe; }).sort(function (a, b) { return cmp(a.model, b.model); }));
    f.count = f.products.length;
    f.seal = f.count >= 4 ? 'models' : 'stock';
    f.waUrl = 'https://wa.me/' + WA + '?text=' + encodeURIComponent('Hola, quiero cotizar productos ' + f.brand + ' ' + (f.kickerTitle || f.title) + ' del Catálogo General.');
  });

  // Orden de familias: por marca (según la configuración), luego CFG.ordenFamilias y luego el orden de las reglas
  var ordenF = CFG.ordenFamilias || [];
  function pos(f) { var i = ordenF.indexOf(f.id); return i >= 0 ? i : 500 + (f.orden < 0 ? 499 : f.orden); }
  F.sort(function (a, b) {
    return (ordenMarcas.indexOf(a.brandBD) - ordenMarcas.indexOf(b.brandBD)) || (pos(a) - pos(b)) || cmp(a.title, b.title);
  });

  // ---------- Plan de páginas ----------
  // Cada familia ocupa: hoja completa (> M modelos), media hoja (7–M) o tercio de hoja (≤ 6).
  // Una página lleva 1 bloque (L), 2 bloques (M) o 3 bloques (S); el tamaño sale de cuántos bloques caben.
  function piezas(f) {
    var n = f.count, out = [];
    if (n > CAP.M) {
      // Si no cabe en una hoja se reparte parejo (63 → 32 + 31) para que ninguna hoja quede casi vacía
      var hojas = Math.ceil(n / CAP.L), paso = Math.ceil(n / hojas);
      for (var i = 0; i < n; i += paso) out.push({ fid: f.id, from: i, to: Math.min(n, i + paso), cont: i > 0, w: 'full' });
    } else out.push({ fid: f.id, from: 0, to: n, cont: false, w: n > 6 ? 'half' : 'third' });
    return out;
  }
  var plan = [{ kind: 'cover' }, { kind: 'index' }];
  var cur = [];
  function cerrar() {
    if (!cur.length) return;
    var size = cur.length === 1 ? 'L' : cur.length === 2 ? 'M' : 'S';
    plan.push({ kind: 'family', blocks: cur.map(function (b) { return { fid: b.fid, size: size, from: b.from, to: b.to, cont: b.cont }; }) });
    cur = [];
  }
  function valido(lista) {
    var h = lista.filter(function (b) { return b.w === 'half'; }).length, t = lista.length - h;
    return (h === 2 && t === 0) || (h === 1 && t <= 1) || (h === 0 && t <= 3);
  }
  // Las marcas con separador empiezan y terminan en hoja propia. Las marcas chicas (sin separador) que van
  // seguidas pueden compartir hoja, para que una marca de 1 o 2 productos no deje una hoja casi vacía.
  var sepAnterior = true;
  ordenMarcas.forEach(function (bd) {
    var fams = F.filter(function (f) { return f.brandBD === bd; });
    if (!fams.length) return;
    var total = fams.reduce(function (a, f) { return a + f.count; }, 0);
    var conSep = total >= (CFG.minimoSeparador || 20);
    if (conSep || sepAnterior) cerrar();
    if (conSep) plan.push({ kind: 'divider', brand: nombreMarca(bd) });
    fams.forEach(function (f) {
      piezas(f).forEach(function (b) {
        if (b.w === 'full') { cerrar(); cur = [b]; cerrar(); return; }
        if (!valido(cur.concat([b]))) cerrar();
        cur.push(b);
        var h = cur.filter(function (x) { return x.w === 'half'; }).length;
        if (h === 2 || cur.length === 3 || (h === 1 && cur.length === 2)) cerrar();
      });
    });
    if (conSep) cerrar();
    sepAnterior = conSep;
  });
  cerrar();
  plan.push({ kind: 'back' });

  var pages = plan.map(function (p, i) {
    var pg = Object.assign({ n: i + 1 }, p);
    if (p.blocks) {
      var fams = p.blocks.map(function (b) { return famById[b.fid]; });
      pg.brand = fams[0].brand;
      pg.cats = fams.map(function (f) { return f.cat; }).filter(function (c, k, a) { return a.indexOf(c) === k; });
      pg.families = fams.map(function (f) { return f.title; });
      pg.items = [].concat.apply([], p.blocks.map(function (b) { return famById[b.fid].products.slice(b.from, b.to); })).slice(0, 9);
      fams.forEach(function (f) { if (!f.page) f.page = pg.n; });
    }
    if (p.kind === 'divider') { pg.cats = []; pg.items = []; }
    return pg;
  });

  // ---------- Marcas (portadas, separadores, índice) ----------
  var BR = ordenMarcas.map(function (bd) {
    var fams = F.filter(function (f) { return f.brandBD === bd; });
    if (!fams.length) return null;
    var c = cfgMarca[bd] || {};
    var b = { name: nombreMarca(bd), theme: c.tema, phrase: c.frase || '', logo: url(c.logo || logoBD[bd]), families: fams };
    b.total = fams.reduce(function (a, f) { return a + f.count; }, 0);
    // Páginas de la marca: su separador y toda hoja donde salga alguna de sus familias (las marcas chicas comparten hoja)
    var pgs = pages.filter(function (p) {
      return (p.kind === 'divider' && p.brand === b.name) || (p.blocks || []).some(function (x) { return famById[x.fid].brandBD === bd; });
    }).map(function (p) { return p.n; });
    b.start = Math.min.apply(null, pgs); b.end = Math.max.apply(null, pgs);
    var catsU = fams.map(function (f) { return f.cat; }).filter(function (x, k, a) { return a.indexOf(x) === k; });
    b.cats = catsU.map(function (cat) {
      var fs = fams.filter(function (f) { return f.cat === cat; });
      return { cat: cat, count: fs.reduce(function (a, f) { return a + f.count; }, 0), page: Math.min.apply(null, fs.map(function (f) { return f.page; })) };
    });
    b.catRows = b.cats;
    var todos = [].concat.apply([], fams.map(function (f) { return f.products; }));
    var conImg = todos.filter(function (p, k, a) { return p.img && a.findIndex(function (q) { return q.img === p.img; }) === k; });
    b.mosaicItems = (conImg.length >= 4 ? conImg : conImg.concat(todos.filter(function (p) { return !p.img; }))).slice(0, 4);
    var estrella = famById[c.estrella] || fams.slice().sort(function (x, y) { return y.count - x.count; })[0];
    b.star = estrella.id;
    b.starProduct = estrella.products[0];
    return b;
  }).filter(Boolean);
  pages.forEach(function (p) { if (p.kind === 'divider') p.brandObj = BR.filter(function (b) { return b.name === p.brand; })[0]; });

  // Portada: primero las familias de CFG.portada, luego un producto con foto de las familias más grandes
  var porTamano = F.slice().sort(function (a, b) { return b.count - a.count; });
  var preferidas = (CFG.portada || []).map(function (id) { return famById[id]; }).filter(Boolean);
  var portada = preferidas.concat(porTamano.filter(function (f) { return preferidas.indexOf(f) < 0; }))
    .map(function (f) { return f.products[0]; }).filter(function (p) { return p.img; });
  while (portada.length < 8) portada.push(portada[portada.length % Math.max(1, portada.length)] || P[0]);

  var catsTodas = F.map(function (f) { return f.cat; }).filter(function (x, k, a) { return a.indexOf(x) === k; });
  var LOGOS = {}; BR.forEach(function (b) { LOGOS[b.name] = b.logo; });

  window.MDN = {
    products: P, byId: Object.fromEntries(P.map(function (p) { return [p.id, p]; })), families: F, famById: famById, brands: BR, pages: pages,
    total: P.length,
    categories: catsTodas,
    cover: portada.slice(0, 8),
    updated: fecha(FUENTE.actualizado),
    logo: CFG.logo,
    logos: LOGOS,
    wa: 'https://wa.me/' + WA,
    qrStore: local(CFG.qrTienda),
    qrWa: local(CFG.qrWhatsapp)
  };

  // Foto que no existe en el servidor (404): se cambia por un marcador neutro en vez del icono roto
  var MARCADOR = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 150"><rect width="200" height="150" fill="#F1F5F9"/><g fill="none" stroke="#94A3B8" stroke-width="5" stroke-linejoin="round"><rect x="70" y="52" width="60" height="44" rx="6"/><circle cx="100" cy="74" r="12"/><path d="M86 52l6-9h16l6 9"/></g></svg>');
  if (typeof document !== 'undefined') document.addEventListener('error', function (e) {
    var im = e.target;
    if (im && im.tagName === 'IMG' && !im.dataset.mdnSinFoto) { im.dataset.mdnSinFoto = '1'; im.src = MARCADOR; }
  }, true);
})();
