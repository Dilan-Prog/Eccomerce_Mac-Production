'use strict';
/**
 * Pruebas de las funciones PURAS de public/admin-ui/js/boveda/editor.js (Bóveda, Fase 2).
 * package.json tiene "type":"module": el archivo se ejecuta con `vm` (sin DOM), igual que lab.js.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const ROOT = path.resolve(__dirname, '..', '..');
const EDITOR = path.join(ROOT, 'public', 'admin-ui', 'js', 'boveda', 'editor.js');

function cargar() {
  const mod = { exports: {} };
  const sandbox = { module: mod, exports: mod.exports, console };
  vm.createContext(sandbox);
  vm.runInContext(fs.readFileSync(EDITOR, 'utf8'), sandbox, { filename: 'editor.js' });
  return mod.exports;
}

const be = cargar();
/** Objetos creados dentro del vm: se comparan como JSON. */
const plano = (x) => JSON.parse(JSON.stringify(x));

// ------------------------------------------------------------------ wikilinks

test('leerWikilink separa destino, ancla y alias', () => {
  assert.deepEqual(plano(be.leerWikilink('Nota')), { destino: 'Nota', ancla: null, alias: null });
  assert.deepEqual(plano(be.leerWikilink('Nota#Sección|ver')), { destino: 'Nota', ancla: 'Sección', alias: 'ver' });
  assert.deepEqual(plano(be.leerWikilink('90 Biblioteca/x.pdf#page=3')), { destino: '90 Biblioteca/x.pdf', ancla: 'page=3', alias: null });
  assert.equal(be.leerWikilink('#solo ancla'), null);
  assert.equal(be.leerWikilink('  '), null);
});

test('extraerDestinos ignora código, externos y repetidos', () => {
  const md = [
    'Ver [[Honeywell DC2800]] y [[honeywell dc2800|otra vez]].',
    '`[[En código]]` y ![[Imagen embebida]]',
    '```',
    '[[Dentro de fence]]',
    '```',
    '~~~~text',
    '[[Dentro de tilde]]',
    '~~~~',
    '[[90 Biblioteca/manual.pdf#page=2|PDF]] [[#ancla]] [[Sub/Nota]]',
  ].join('\n');
  assert.deepEqual(plano(be.extraerDestinos(md)), ['Honeywell DC2800', 'Imagen embebida', 'Sub/Nota']);
});

test('convertirWikilinks: resuelto → enlace markdown; roto, pendiente y externo → span escapado', () => {
  const resolver = (d) => ({ 'existe': { id: 7 }, 'no existe': null }[d.toLowerCase()]);
  const url = (id) => '/admin/boveda/notas/' + id;

  const md = '[[Existe|ir aquí]] [[No existe]] [[Desconocida]] [[90 Biblioteca/a.pdf|PDF]] `[[Existe]]`';
  const out = be.convertirWikilinks(md, resolver, url);

  assert.ok(out.startsWith('[ir aquí](/admin/boveda/notas/7) '));
  assert.match(out, /<span class="bv-wikilink is-roto" title="No existe: No existe">No existe<\/span>/);
  assert.match(out, /<span class="bv-wikilink is-pendiente" title="Desconocida">Desconocida<\/span>/);
  assert.match(out, /<span class="bv-wikilink is-externo" title="90 Biblioteca\/a.pdf">PDF<\/span>/);
  assert.ok(out.endsWith('`[[Existe]]`'), 'el código en línea no se toca');
});

test('convertirWikilinks escapa HTML en alias y destino', () => {
  const out = be.convertirWikilinks('[[<img src=x onerror=alert(1)>|<b>x</b>]]', () => null, () => '#');
  assert.ok(!out.includes('<img'));
  assert.ok(!out.includes('<b>'));
  assert.match(out, /&lt;b&gt;x&lt;\/b&gt;/);

  const enlace = be.convertirWikilinks('[[Ok|<script>]]', () => ({ id: 1 }), () => '/n/1');
  assert.ok(!enlace.includes('<script>'));
  assert.match(enlace, /&lt;script&gt;/);
});

test('convertirWikilinks no toca bloques de código con fence largo', () => {
  const md = '````\n```\n[[Nota]]\n```\n````\n[[Nota]]';
  const out = be.convertirWikilinks(md, () => ({ id: 3 }), (id) => '/n/' + id);
  assert.equal(out, '````\n```\n[[Nota]]\n```\n````\n[Nota](/n/3)');
});

test('elegirDestino: ruta exacta, título, sufijo de carpeta y desempate', () => {
  const r = [
    { id: 1, titulo: 'Nota', ruta: '30 Otra/Nota' },
    { id: 2, titulo: 'Nota', ruta: '20 Situaciones/Nota' },
    { id: 3, titulo: 'Nota', ruta: 'Nota' },
    { id: 4, titulo: 'Otra', ruta: '20 Situaciones/Otra' },
  ];
  assert.equal(be.elegirDestino('20 Situaciones/Nota', r, '').id, 2);
  assert.equal(be.elegirDestino('Situaciones/Nota', r, ''), null);
  assert.equal(be.elegirDestino('nota', r, 'xx').id, 3, 'la ruta exacta gana');
  const sinRaiz = r.filter((n) => n.id !== 3);
  assert.equal(be.elegirDestino('Nota', sinRaiz, '20 Situaciones').id, 2, 'misma carpeta primero');
  assert.equal(be.elegirDestino('Nota', sinRaiz, 'xx').id, 1, 'luego la ruta más corta');
  assert.equal(be.elegirDestino('No hay', r, ''), null);
});

// ------------------------------------------------------------------ autocompletado

test('detectarAutocompletar encuentra [[ abierto antes del cursor', () => {
  const t = 'Hola [[Honey';
  assert.deepEqual(plano(be.detectarAutocompletar(t, t.length)), { inicio: 5, consulta: 'Honey' });
  assert.deepEqual(plano(be.detectarAutocompletar('[[', 2)), { inicio: 0, consulta: '' });
  assert.equal(be.detectarAutocompletar('[[Cerrado]] x', 13), null);
  assert.equal(be.detectarAutocompletar('[[con|alias', 11), null);
  assert.equal(be.detectarAutocompletar('[[otra\nlinea', 12), null);
  assert.equal(be.detectarAutocompletar('sin nada', 8), null);
});

test('insertarWikilink completa y coloca el cursor después de ]]', () => {
  const r = be.insertarWikilink('Ver [[Hon y más', 4, 9, 'Honeywell DC2800');
  assert.equal(r.texto, 'Ver [[Honeywell DC2800]] y más');
  assert.equal(r.cursor, 'Ver [[Honeywell DC2800]]'.length);

  const conCierre = be.insertarWikilink('[[Ho]]', 0, 4, 'Hola');
  assert.equal(conCierre.texto, '[[Hola]]');
  assert.equal(conCierre.cursor, 8);
});

// ------------------------------------------------------------------ YAML

test('parseYaml y leerCampos con listas en línea, en bloque, comillas y booleanos', () => {
  const yaml = [
    'tipo: situacion',
    'aplica: [cotizacion, "soporte, técnico"]',
    'pasar_a_humano: true',
    'reemplazo: "[[Honeywell DC2800]]"',
    'codigo:',
    '  - ABC-1',
    '  - "123"',
    '# comentario',
  ].join('\n');
  const c = plano(be.leerCampos(yaml));
  assert.equal(c.tipo, 'situacion');
  assert.deepEqual(c.aplica, ['cotizacion', 'soporte, técnico']);
  assert.equal(c.pasar_a_humano, true);
  assert.equal(c.codigo, 'ABC-1, 123');

  const entradas = plano(be.parseYaml(yaml));
  assert.deepEqual(entradas.map((e) => e.clave), ['tipo', 'aplica', 'pasar_a_humano', 'reemplazo', 'codigo']);
  assert.equal(entradas.find((e) => e.clave === 'reemplazo').valor, '[[Honeywell DC2800]]');
  assert.deepEqual([entradas[4].desde, entradas[4].hasta], [4, 7]);

  assert.deepEqual(plano(be.leerCampos('aplica: a, b')).aplica, ['a', 'b']);
  assert.equal(be.leerCampos('pasar_a_humano: "sí"').pasar_a_humano, true);
});

test('escalarYaml usa comillas igual que FrontmatterWriter', () => {
  assert.equal(be.escalarYaml('situacion'), 'situacion');
  assert.equal(be.escalarYaml('true'), '"true"');
  assert.equal(be.escalarYaml('123'), '"123"');
  assert.equal(be.escalarYaml('[[Nota]]'), '"[[Nota]]"');
  assert.equal(be.escalarYaml('a: b'), '"a: b"');
  assert.equal(be.escalarYaml('con "comillas"'), 'con "comillas"');
  assert.equal(be.escalarYaml('- guion'), '"- guion"');
  assert.equal(be.escalarYaml('a, b', true), '"a, b"');
  assert.equal(be.escalarYaml('a, b', false), 'a, b');
  assert.equal(be.escalarYaml(true), 'true');
  assert.equal(be.escalarYaml(5), '5');
  assert.equal(be.escalarYaml(''), '""');
});

test('aplicarCampo cambia, agrega y quita claves sin tocar las demás líneas', () => {
  const yaml = 'tipo: regla\naplica:\n  - a\n  - b\nextra: "sin tocar"   \n_otra: [x]';

  const conTipo = be.aplicarCampo(yaml, 'tipo', 'situacion');
  assert.equal(conTipo, 'tipo: situacion\naplica:\n  - a\n  - b\nextra: "sin tocar"   \n_otra: [x]');

  const conAplica = be.aplicarCampo(yaml, 'aplica', ['a', 'b', 'c d']);
  assert.equal(conAplica, 'tipo: regla\naplica: [a, b, c d]\nextra: "sin tocar"   \n_otra: [x]');

  const sinAplica = be.aplicarCampo(yaml, 'aplica', []);
  assert.equal(sinAplica, 'tipo: regla\nextra: "sin tocar"   \n_otra: [x]');

  const nueva = be.aplicarCampo('tipo: regla\n\n', 'pasar_a_humano', true);
  assert.equal(nueva, 'tipo: regla\npasar_a_humano: true');

  assert.equal(be.aplicarCampo('', 'tipo', 'estilo'), 'tipo: estilo');
  assert.equal(be.aplicarCampo('tipo: estilo', 'tipo', ''), '');
  assert.equal(be.aplicarCampo('marca: X', 'pasar_a_humano', false), 'marca: X\npasar_a_humano: false');
  assert.equal(be.tieneClave('marca: X', 'marca'), true);
  assert.equal(be.tieneClave('marca: X', 'modelo'), false);
});

test('lineasCampo pasa a lista en bloque si no cabe en 100 caracteres', () => {
  const larga = Array.from({ length: 12 }, (_, i) => 'valor-largo-' + i);
  const lineas = plano(be.lineasCampo('aplica', larga));
  assert.equal(lineas[0], 'aplica:');
  assert.equal(lineas.length, 13);
  assert.equal(lineas[1], '  - valor-largo-0');
});

test('ida y vuelta: lo que escribe aplicarCampo lo vuelve a leer leerCampos', () => {
  let yaml = '';
  yaml = be.aplicarCampo(yaml, 'tipo', 'situacion');
  yaml = be.aplicarCampo(yaml, 'aplica', ['cotizacion', 'a, b', 'true']);
  yaml = be.aplicarCampo(yaml, 'pasar_a_humano', true);
  yaml = be.aplicarCampo(yaml, 'marca', 'Honeywell: serie "UDC"');
  const c = plano(be.leerCampos(yaml));
  assert.equal(c.tipo, 'situacion');
  assert.deepEqual(c.aplica, ['cotizacion', 'a, b', 'true']);
  assert.equal(c.pasar_a_humano, true);
  assert.equal(c.marca, 'Honeywell: serie "UDC"');
});

test('componerMarkdown arma frontmatter + cuerpo como RenderizadorNota', () => {
  assert.equal(be.componerMarkdown('tipo: regla', 'Hola\r\n'), '---\ntipo: regla\n---\n\nHola\n');
  assert.equal(be.componerMarkdown('', 'Hola'), 'Hola\n');
  assert.equal(be.componerMarkdown('tipo: x', ''), '---\ntipo: x\n---\n\n');
  assert.equal(be.componerMarkdown('', ''), '');
});

// ------------------------------------------------------------------ diferencias

test('lineasDiff numera líneas y diffUnificadoHtml colapsa y escapa', () => {
  // Partes como las de jsdiff.diffLines('a\nb\nc\n', 'a\nB\nc\n<x>\n').
  const partes = [
    { value: 'a\n', count: 1 },
    { value: 'b\n', count: 1, removed: true },
    { value: 'B\n', count: 1, added: true },
    { value: 'c\n', count: 1 },
    { value: '<x>\n', count: 1, added: true },
  ];
  const lineas = plano(be.lineasDiff(partes));
  assert.deepEqual(lineas.map((l) => [l.tipo, l.texto, l.a, l.b]), [
    ['eq', 'a', 1, 1],
    ['del', 'b', 2, null],
    ['add', 'B', null, 2],
    ['eq', 'c', 3, 3],
    ['add', '<x>', null, 4],
  ]);
  assert.deepEqual(plano(be.resumenDiff(lineas)), { agregadas: 2, quitadas: 1 });

  const html = be.diffUnificadoHtml(lineas, 3);
  assert.match(html, /bv-diff-del/);
  assert.match(html, /bv-diff-add/);
  assert.match(html, /&lt;x&gt;/);
  assert.ok(!html.includes('<x>'));

  const muchas = [{ value: Array.from({ length: 20 }, (_, i) => 'l' + i).join('\n') + '\n' }, { value: 'nueva\n', added: true }];
  const colapsado = be.diffUnificadoHtml(be.lineasDiff(muchas), 2);
  assert.match(colapsado, /… 18 líneas sin cambios …/);

  assert.match(be.diffUnificadoHtml(be.lineasDiff([{ value: 'igual\n' }]), 3), /Sin diferencias\./);
});

test('diffLadoALadoHtml empareja quitadas y agregadas', () => {
  const lineas = be.lineasDiff([
    { value: 'a\n' },
    { value: 'b\nb2\n', removed: true },
    { value: 'B\n', added: true },
  ]);
  const html = be.diffLadoALadoHtml(lineas);
  const filas = html.split('<tr>').length - 2; // encabezado + filas
  assert.equal(filas, 3);
  assert.match(html, /bv-diff-vacio/);
  assert.match(html, /Actual.*Propuesto/);
});
