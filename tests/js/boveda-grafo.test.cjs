'use strict';
/**
 * Pruebas de las funciones PURAS de public/admin-ui/js/boveda/grafo.js.
 * package.json tiene "type":"module": el archivo se ejecuta con `vm` (sin DOM ni Cytoscape).
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const ROOT = path.resolve(__dirname, '..', '..');
const ARCHIVO = path.join(ROOT, 'public', 'admin-ui', 'js', 'boveda', 'grafo.js');

function cargar() {
  const mod = { exports: {} };
  const sandbox = { module: mod, exports: mod.exports, console };
  vm.createContext(sandbox);
  vm.runInContext(fs.readFileSync(ARCHIVO, 'utf8'), sandbox, { filename: 'grafo.js' });
  return mod.exports;
}

const G = cargar();

/** Los arreglos del sandbox vm son de otro realm: se comparan como JSON. */
const deq = (real, esperado) => assert.deepEqual(JSON.parse(JSON.stringify(real)), esperado);

const DATA = {
  nodos: [
    { id: 1, titulo: 'Quemador DC1010', tipo: 'equipo', carpeta: '10 Equipos', boveda: 'tecnica', grado: 4, sensible: false },
    { id: 2, titulo: 'Quemadores', tipo: 'categoria', carpeta: '20 Categorías', boveda: 'tecnica', grado: 1, sensible: false },
    { id: 3, titulo: 'Contraseñas de equipo', tipo: null, carpeta: null, boveda: 'tecnica', grado: 0, sensible: true },
    { id: 4, titulo: 'Índice técnico', tipo: 'indice', carpeta: null, boveda: 'tecnica', grado: 2, sensible: false }
  ],
  aristas: [
    { origen: 1, destino: 2, tipo: 'nota', peso: 2 },
    { origen: 4, destino: 1, tipo: 'nota', peso: 1 },
    { origen: 1, destino: 99, tipo: 'nota', peso: 1 },
    { origen: 1, destino: 1, tipo: 'nota', peso: 1 }
  ],
  centro: 1
};

test('colorPorTipo: tipos conocidos, sin tipo y tipos nuevos estables', () => {
  assert.equal(G.colorPorTipo('equipo'), G.PALETA_TIPOS.equipo);
  assert.equal(G.colorPorTipo('EQUIPO'), G.PALETA_TIPOS.equipo);
  assert.equal(G.colorPorTipo(null), G.COLOR_SIN_TIPO);
  assert.equal(G.colorPorTipo(''), G.COLOR_SIN_TIPO);
  const nuevo = G.colorPorTipo('procedimiento');
  assert.match(nuevo, /^#[0-9A-F]{6}$/i);
  assert.equal(G.colorPorTipo('procedimiento'), nuevo);
});

test('tamanoPorGrado: entre TAM_MIN y TAM_MAX, monótono', () => {
  assert.equal(G.tamanoPorGrado(0, 10), G.TAM_MIN);
  assert.equal(G.tamanoPorGrado(10, 10), G.TAM_MAX);
  assert.equal(G.tamanoPorGrado(5, 0), G.TAM_MIN);
  assert.equal(G.tamanoPorGrado(50, 10), G.TAM_MAX);
  assert.ok(G.tamanoPorGrado(2, 10) < G.tamanoPorGrado(6, 10));
  assert.equal(G.tamanoPorGrado('x', 10), G.TAM_MIN);
});

test('aElementos: nodos con color/tamaño/clases y aristas válidas', () => {
  const els = G.aElementos(DATA);
  const nodos = els.filter((e) => e.group === 'nodes');
  const aristas = els.filter((e) => e.group === 'edges');
  assert.equal(nodos.length, 4);
  assert.equal(nodos[0].data.id, '1');
  assert.equal(nodos[0].data.color, G.PALETA_TIPOS.equipo);
  assert.equal(nodos[0].data.size, G.TAM_MAX);
  assert.match(nodos[0].classes, /\bcentro\b/);
  assert.match(nodos[2].classes, /\bsensible\b/);
  assert.equal(nodos[2].data.color, G.COLOR_SIN_TIPO);
  // Se descartan la arista a un nodo ausente (99) y el auto-enlace.
  deq(aristas.map((a) => a.data.id), ['e1-2', 'e4-1']);
  assert.equal(aristas[0].data.source, '1');
  assert.equal(aristas[0].data.peso, 2);
});

test('aElementos: junta aristas duplicadas sumando peso y tolera datos vacíos', () => {
  const els = G.aElementos({
    nodos: [{ id: 1, titulo: 'A', grado: 1 }, { id: 2, titulo: 'B', grado: 1 }],
    aristas: [{ origen: 1, destino: 2, peso: 1 }, { origen: 1, destino: 2, peso: 3 }]
  });
  const aristas = els.filter((e) => e.group === 'edges');
  assert.equal(aristas.length, 1);
  assert.equal(aristas[0].data.peso, 4);
  assert.equal(aristas[0].data.tipo, 'nota');
  deq(G.aElementos(null), []);
  deq(G.aElementos({}), []);
});

test('etiqueta: recorta títulos largos', () => {
  assert.equal(G.etiqueta('corto'), 'corto');
  const largo = 'x'.repeat(60);
  const e = G.etiqueta(largo, 20);
  assert.equal(e.length, 20);
  assert.ok(e.endsWith('…'));
  assert.equal(G.etiqueta(null), '');
});

test('leyenda: cuenta por tipo, ordenada, con (sin tipo)', () => {
  const l = G.leyenda([...DATA.nodos, { id: 5, titulo: 'X', tipo: 'equipo' }]);
  assert.equal(l[0].tipo, 'equipo');
  assert.equal(l[0].cantidad, 2);
  assert.ok(l.some((i) => i.tipo === null && i.color === G.COLOR_SIN_TIPO));
  deq(G.leyenda([]), []);
});

test('sugerencias: sin acentos, primero los que empiezan con el texto y luego por grado', () => {
  const s = G.sugerencias(DATA.nodos, 'quem');
  deq(s.map((n) => n.id), [1, 2]);
  deq(G.sugerencias(DATA.nodos, 'indice').map((n) => n.id), [4]);
  deq(G.sugerencias(DATA.nodos, 'equipo').map((n) => n.id), [3]);
  deq(G.sugerencias(DATA.nodos, ''), []);
  assert.equal(G.sugerencias(DATA.nodos, 'e', 2).length, 2);
});

test('construirQuery: omite vacíos, convierte true en 1 y codifica', () => {
  assert.equal(
    G.construirQuery({ boveda: 'tecnica', carpeta: '20 Categorías', tipo: '', centro: 5, profundidad: 2, incluir_manuales: true, max_nodos: 400 }),
    'boveda=tecnica&carpeta=20%20Categor%C3%ADas&centro=5&profundidad=2&incluir_manuales=1&max_nodos=400'
  );
  assert.equal(G.construirQuery({ incluir_manuales: false, centro: null }), '');
  assert.equal(G.construirQuery(null), '');
});

test('urlNota: reemplaza el marcador por el id', () => {
  assert.equal(G.urlNota('http://x/admin/boveda/notas/987654321', '987654321', 42), 'http://x/admin/boveda/notas/42');
});

test('extraerResultadosBusqueda: tolera varias formas de respuesta', () => {
  const item = { id: 7, titulo: 'Nota 7', tipo: 'equipo' };
  deq(G.extraerResultadosBusqueda([item]).map((r) => r.id), [7]);
  deq(G.extraerResultadosBusqueda({ status: 'success', data: [item] }).map((r) => r.id), [7]);
  deq(G.extraerResultadosBusqueda({ data: { data: [item] } }).map((r) => r.id), [7]);
  deq(G.extraerResultadosBusqueda({ resultados: [{ id: '8', title: 'T' }] }), [{ id: 8, titulo: 'T', tipo: null, boveda: null }]);
  deq(G.extraerResultadosBusqueda({ items: [{ id: 0 }, null, { id: 'x' }] }), []);
  deq(G.extraerResultadosBusqueda('<html>'), []);
  deq(G.extraerResultadosBusqueda(null), []);
});

test('layoutPara: cose para grafos chicos, concéntrico sin animación para grandes', () => {
  assert.equal(G.layoutPara(50).name, 'cose');
  assert.equal(G.layoutPara(50).animate, true);
  assert.equal(G.layoutPara(250).animate, false);
  const grande = G.layoutPara(G.UMBRAL_LAYOUT_PESADO + 1);
  assert.equal(grande.name, 'concentric');
  assert.equal(grande.animate, false);
  assert.equal(grande.concentric({ data: () => 7 }), 7);
});

test('vecinosDe: separa salientes y entrantes', () => {
  deq(G.vecinosDe(1, DATA.aristas), { salientes: [2, 99], entrantes: [4] });
  deq(G.vecinosDe('2', DATA.aristas), { salientes: [], entrantes: [1] });
});
