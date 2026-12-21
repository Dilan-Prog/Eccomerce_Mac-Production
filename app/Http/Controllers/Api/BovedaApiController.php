<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MarketingApiToken;
use App\Models\BovedaNota;
use App\Models\BovedaPagina;
use App\Models\BovedaPropuesta;
use App\Services\Boveda\ContenidoParaAgente;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * API privada de la Bóveda para n8n (/api/boveda/*). Ver docs/boveda/01-diseno.md §5.
 *
 * Middleware del grupo (routes/api.php): throttle:boveda-api → boveda.json → boveda.token.
 * Respuestas `{"status":"success","data":…}` / `{"status":"error","message":…}`, salvo
 * clientesNotas(), que devuelve un arreglo plano (n8n lo separa en items sin nodos extra).
 *
 * La API NUNCA devuelve notas con indexar = false ni estado = archivada.
 * Pensado para ≈1,000 notas y ≈60,000 páginas: se seleccionan solo las columnas necesarias y
 * nunca se carga el texto completo de un manual, solo las filas de página que coincidieron.
 */
class BovedaApiController extends Controller
{
    /** Tipos de la bóveda Clientes que no son contexto para el agente. */
    private const TIPOS_EXCLUIDOS_CLIENTES = ['indice', 'plantilla'];

    /** `orden` que se usa (y con el que se ordena) cuando una nota aún no tiene orden calculado. */
    private const ORDEN_SIN_VALOR = 9999;

    /** Mismo mensaje si la nota no existe o no se puede usar (no revela notas sensibles/archivadas). */
    private const MENSAJE_NOTA_INVALIDA = 'La nota indicada no existe o no está disponible.';

    private const COLUMNAS_FICHA = ['id', 'titulo', 'ruta', 'tipo', 'marca', 'modelo', 'codigo', 'estado_comercial', 'frontmatter'];

    // ------------------------------------------------------------------ clientes

    /**
     * GET /api/boveda/clientes/notas?tipo=&aplica=
     * Arreglo plano, mismo formato que la Data Table "Boveda-Clientes" de n8n.
     */
    public function clientesNotas(Request $request): JsonResponse
    {
        $validacion = $this->validar($request->query(), [
            'tipo' => ['nullable', 'string', 'max:40'],
            'aplica' => ['nullable', 'string', 'max:100'],
        ]);
        if ($validacion) {
            return $validacion;
        }

        $tipo = trim((string) $request->query('tipo', ''));
        $aplica = mb_strtolower(trim((string) $request->query('aplica', '')));

        $notas = BovedaNota::query()
            ->deBoveda(BovedaNota::BOVEDA_CLIENTES)
            ->indexables()
            ->where(fn (Builder $q) => $q->whereNull('tipo')->orWhereNotIn('tipo', self::TIPOS_EXCLUIDOS_CLIENTES))
            ->when($tipo !== '', fn (Builder $q) => $q->where('tipo', $tipo))
            ->orderByRaw('COALESCE(orden, ?) asc', [self::ORDEN_SIN_VALOR])
            ->orderBy('titulo')
            ->get(['id', 'titulo', 'tipo', 'aplica', 'pasar_a_humano', 'orden', 'contenido']);

        $salida = [];
        foreach ($notas as $nota) {
            $lista = $this->listaAplica($nota->aplica);

            // aplica=x: token exacto (sin distinguir mayúsculas) o notas sin `aplica` (valen para todo).
            if ($aplica !== '' && $lista !== [] && !in_array($aplica, array_map('mb_strtolower', $lista), true)) {
                continue;
            }

            $salida[] = [
                'nota' => (string) $nota->titulo,
                'tipo' => (string) ($nota->tipo ?? ''),
                'aplica' => implode(', ', $lista),
                'pasar_a_humano' => $nota->pasar_a_humano ? 'true' : 'false',
                'orden' => (int) ($nota->orden ?? self::ORDEN_SIN_VALOR),
                'contenido' => ContenidoParaAgente::convertir($nota->contenido),
            ];
        }

        return response()->json($salida);
    }

    // ------------------------------------------------------------------ técnica

    /** GET /api/boveda/tecnica/buscar?q=&marca=&modelo=&tipo=&limite= */
    public function tecnicaBuscar(Request $request): JsonResponse
    {
        $validacion = $this->validar($request->query(), [
            'q' => ['nullable', 'string', 'max:200', 'required_without:modelo'],
            'modelo' => ['nullable', 'string', 'max:150', 'required_without:q'],
            'marca' => ['nullable', 'string', 'max:100'],
            'tipo' => ['nullable', 'string', 'max:40'],
            'limite' => ['nullable', 'integer', 'min:1'],
        ], [
            'q.required_without' => 'Indica q (texto) o modelo.',
            'modelo.required_without' => 'Indica q (texto) o modelo.',
        ]);
        if ($validacion) {
            return $validacion;
        }

        $q = $this->limpiarEspacios((string) $request->query('q', ''));
        $modelo = $this->limpiarEspacios((string) $request->query('modelo', ''));
        if ($q === '' && $modelo === '') {
            return $this->error('Indica q (texto) o modelo.', 422, ['q' => ['Indica q (texto) o modelo.']]);
        }

        $max = max(1, (int) config('boveda.api.limite_busqueda_max', 25));
        $limite = (int) $request->query('limite', (int) config('boveda.api.limite_busqueda', 8));
        $limite = max(1, min($limite, $max));
        $longitud = max(100, (int) config('boveda.api.longitud_fragmento', 600));

        $filtros = [
            'marca' => $this->limpiarEspacios((string) $request->query('marca', '')),
            'tipo' => trim((string) $request->query('tipo', '')),
        ];
        $termino = $q !== '' ? $q : $modelo;

        /** @var array<int, array> $resultados nota_id => resultado (en orden de relevancia) */
        $resultados = [];

        // (1) Modelo exacto: modelos_norm LIKE '%,x,%'.
        $tokens = $this->tokensModelo($modelo !== '' ? $modelo : $q, $modelo !== '');
        if ($tokens !== []) {
            $notas = $this->consultaFichas($filtros)
                ->where(function (Builder $w) use ($tokens) {
                    foreach ($tokens as $t) {
                        $w->orWhere('modelos_norm', 'like', '%,' . $this->escaparLike($t) . ',%');
                    }
                })
                ->orderBy('titulo')
                ->limit($limite)
                ->get($this->columnasConExtracto($longitud));

            foreach ($notas as $nota) {
                $this->agregar($resultados, $nota, 'modelo', null, (string) $nota->extracto, [$modelo, $q], $longitud);
            }
        }

        // (2) Título que contiene el término.
        if (count($resultados) < $limite) {
            $notas = $this->consultaFichas($filtros)
                ->whereNotIn('id', array_keys($resultados) ?: [0])
                ->whereRaw("titulo LIKE ? ESCAPE '!'", ['%' . $this->escaparLike($termino) . '%'])
                ->orderByRaw('LENGTH(titulo) asc')
                ->orderBy('titulo')
                ->limit($limite - count($resultados))
                ->get($this->columnasConExtracto($longitud));

            foreach ($notas as $nota) {
                $this->agregar($resultados, $nota, 'titulo', null, (string) $nota->extracto, [$termino], $longitud);
            }
        }

        // (3) Texto: contenido de las notas y páginas de manuales.
        if (count($resultados) < $limite) {
            $this->buscarTexto($resultados, $termino, $filtros, $limite, $longitud);
        }

        return response()->json(['status' => 'success', 'data' => array_values($resultados)]);
    }

    /** Paso (3) de la búsqueda: FULLTEXT en MySQL, LIKE … ESCAPE '!' en otros motores. */
    private function buscarTexto(array &$resultados, string $termino, array $filtros, int $limite, int $longitud): void
    {
        $esMysql = DB::connection()->getDriverName() === 'mysql';
        $palabras = $this->palabras($termino);
        $resaltar = array_merge([$termino], $palabras);
        $booleano = '';

        if ($esMysql) {
            $largas = array_values(array_filter($palabras, fn ($p) => mb_strlen($p) >= 3));
            $hayCortas = count($largas) < count($palabras);

            // Términos de menos de 3 letras no están en el índice FULLTEXT: LIKE sobre título y modelos.
            if ($hayCortas || $largas === []) {
                $this->buscarTituloModelosLike($resultados, $termino, $filtros, $limite, $longitud, $resaltar);
            }
            if ($largas === [] || count($resultados) >= $limite) {
                return;
            }
            $booleano = implode(' ', array_map(fn ($p) => '+' . $p, $largas));
        }

        // (3a) Contenido de las notas (fichas, categorías; en texto-manual solo lo previo a las páginas).
        $consulta = $this->consultaFichas($filtros)->whereNotIn('id', array_keys($resultados) ?: [0]);
        if ($esMysql) {
            $consulta->whereRaw('MATCH(titulo, contenido) AGAINST (? IN BOOLEAN MODE)', [$booleano])
                ->orderByRaw('MATCH(titulo, contenido) AGAINST (? IN BOOLEAN MODE) desc', [$booleano]);
        } else {
            $consulta->whereRaw("contenido LIKE ? ESCAPE '!'", ['%' . $this->escaparLike($termino) . '%'])
                ->orderBy('titulo');
        }
        $notas = $consulta->limit($limite - count($resultados))
            ->get(array_merge(self::COLUMNAS_FICHA, ['contenido as extracto']));
        foreach ($notas as $nota) {
            $this->agregar($resultados, $nota, 'texto', null, (string) $nota->extracto, $resaltar, $longitud);
        }

        if (count($resultados) >= $limite) {
            return;
        }

        // (3b) Páginas de manuales: primero solo (nota_id, numero); el texto se lee después, una fila por nota.
        $paginas = DB::table('boveda_paginas as p')
            ->join('boveda_notas as n', 'n.id', '=', 'p.nota_id')
            ->tap(fn (QueryBuilder $c) => $this->aplicarFiltros($c, $filtros, 'n.'))
            ->whereNotIn('p.nota_id', array_keys($resultados) ?: [0]);

        if ($esMysql) {
            $filas = $paginas
                ->whereRaw('MATCH(p.texto) AGAINST (? IN BOOLEAN MODE)', [$booleano])
                ->orderByRaw('MATCH(p.texto) AGAINST (? IN BOOLEAN MODE) desc', [$booleano])
                ->limit(($limite - count($resultados)) * 20)
                ->get(['p.id', 'p.nota_id', 'p.numero']);
        } else {
            $filas = $paginas
                ->whereRaw("p.texto LIKE ? ESCAPE '!'", ['%' . $this->escaparLike($termino) . '%'])
                ->orderBy('n.titulo')
                ->orderBy('p.numero')
                ->limit(($limite - count($resultados)) * 20)
                ->get(['p.id', 'p.nota_id', 'p.numero']);
        }

        // Mejor página por nota (la primera en el orden de la consulta).
        $mejorPagina = [];
        foreach ($filas as $fila) {
            $mejorPagina[(int) $fila->nota_id] ??= $fila;
            if (count($mejorPagina) >= $limite - count($resultados)) {
                break;
            }
        }
        if ($mejorPagina === []) {
            return;
        }

        $fichas = BovedaNota::query()->whereIn('id', array_keys($mejorPagina))->get(self::COLUMNAS_FICHA)->keyBy('id');
        $textos = BovedaPagina::query()
            ->whereIn('id', array_map(fn ($f) => (int) $f->id, array_values($mejorPagina)))
            ->pluck('texto', 'id');

        foreach ($mejorPagina as $notaId => $fila) {
            $nota = $fichas->get($notaId);
            if ($nota) {
                $this->agregar($resultados, $nota, 'texto', (int) $fila->numero, (string) ($textos[$fila->id] ?? ''), $resaltar, $longitud);
            }
        }
    }

    /** MySQL con términos cortos: LIKE sobre título y modelos (marca/modelo/código/modelos_norm). */
    private function buscarTituloModelosLike(array &$resultados, string $termino, array $filtros, int $limite, int $longitud, array $resaltar): void
    {
        $like = '%' . $this->escaparLike($termino) . '%';
        $likeNorm = '%' . $this->escaparLike(BovedaNota::normalizarModelo($termino)) . '%';

        $notas = $this->consultaFichas($filtros)
            ->whereNotIn('id', array_keys($resultados) ?: [0])
            ->where(function (Builder $w) use ($like, $likeNorm) {
                $w->whereRaw("titulo LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("modelo LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("codigo LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("modelos_norm LIKE ? ESCAPE '!'", [$likeNorm]);
            })
            ->orderBy('titulo')
            ->limit($limite - count($resultados))
            ->get($this->columnasConExtracto($longitud));

        foreach ($notas as $nota) {
            $this->agregar($resultados, $nota, 'texto', null, (string) $nota->extracto, $resaltar, $longitud);
        }
    }

    // ------------------------------------------------------------------ catálogo

    /**
     * GET /api/boveda/catalogo/buscar?q=&limite=
     *
     * ¿Mac del Norte maneja este producto? Busca en los productos del sitio visibles en la tienda
     * (status = 1 e is_approved = 1, el mismo filtro de FrontendProductController). Cada palabra de
     * `q` debe aparecer en nombre, SKU, modelo o marca; la comparación ignora mayúsculas, espacios,
     * guiones, puntos, guiones bajos y diagonales ("CSR-25AA" = "csr25aa" = "CSR 25AA").
     * Orden: SKU/modelo exacto → SKU/modelo que contiene `q` → nombre que contiene `q` → resto.
     *
     * NUNCA devuelve precios ni existencias. `marcas` solo se llena cuando no hubo productos.
     */
    public function catalogoBuscar(Request $request): JsonResponse
    {
        $validacion = $this->validar($request->query(), [
            'q' => ['required', 'string', 'min:2', 'max:120'],
            'limite' => ['nullable', 'integer', 'min:1', 'max:25'],
        ]);
        if ($validacion) {
            return $validacion;
        }

        $q = $this->limpiarEspacios((string) $request->query('q'));
        $limite = (int) $request->query('limite', 10);

        $tokens = [];
        foreach (explode(' ', $q) as $palabra) {
            $norm = $this->normalizarCatalogo($palabra);
            if ($norm !== '' && !in_array($norm, $tokens, true)) {
                $tokens[] = $norm;
            }
        }
        $tokens = array_slice($tokens, 0, 8);
        $completo = $this->normalizarCatalogo($q);

        if ($tokens === []) {
            return response()->json(['status' => 'success', 'data' => [], 'total' => 0, 'marcas' => []]);
        }

        $nombre = $this->sqlNormalizado('p.name');
        $sku = $this->sqlNormalizado('p.sku');
        $modelo = $this->sqlNormalizado('p.productModel');
        $marca = $this->sqlNormalizado('b.name');

        $consulta = DB::table('products as p')
            ->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('subcategories as s', 's.id', '=', 'p.sub_category_id')
            ->where('p.status', 1)
            ->where('p.is_approved', 1);

        foreach ($tokens as $token) {
            $like = '%' . $this->escaparLike($token) . '%';
            $consulta->where(function (QueryBuilder $w) use ($like, $nombre, $sku, $modelo, $marca) {
                foreach ([$nombre, $sku, $modelo, $marca] as $campo) {
                    $w->orWhereRaw("$campo LIKE ? ESCAPE '!'", [$like]);
                }
            });
        }

        $total = (clone $consulta)->count();

        $likeCompleto = '%' . $this->escaparLike($completo) . '%';
        $productos = $consulta
            ->orderByRaw(
                "CASE WHEN $sku = ? OR $modelo = ? THEN 0"
                . " WHEN $sku LIKE ? ESCAPE '!' OR $modelo LIKE ? ESCAPE '!' THEN 1"
                . " WHEN $nombre LIKE ? ESCAPE '!' THEN 2 ELSE 3 END",
                [$completo, $completo, $likeCompleto, $likeCompleto, $likeCompleto]
            )
            ->orderBy('p.name')
            ->orderBy('p.id')
            ->limit($limite)
            // Lista cerrada de columnas: nada de precios (price, offert_price, aspel_*…) ni existencias (qty*).
            ->get([
                'p.id', 'p.name', 'p.slug', 'p.sku', 'p.productModel', 'p.short_description', 'p.url_PDF',
                'b.name as marca', 'c.name as categoria', 's.name as subcategoria',
            ]);

        $data = $productos->map(fn ($p) => [
            'id' => (int) $p->id,
            'nombre' => (string) $p->name,
            'sku' => $p->sku !== null && $p->sku !== '' ? (string) $p->sku : null,
            'modelo' => $p->productModel !== null && $p->productModel !== '' ? (string) $p->productModel : null,
            'marca' => $p->marca,
            'categoria' => $p->categoria,
            'subcategoria' => $p->subcategoria,
            'descripcion_corta' => $this->textoPlano((string) $p->short_description, 300),
            'url' => $p->slug ? route('product-detail', ['slug' => $p->slug]) : null,
            'url_pdf' => trim((string) $p->url_PDF) !== '' ? trim((string) $p->url_PDF) : null,
        ])->values()->all();

        // Sin productos: ¿alguna palabra es una marca activa del sitio? (la marca existe aunque el modelo no esté).
        $marcas = [];
        if ($data === []) {
            $marcas = DB::table('brands as b')
                ->where('b.status', 1)
                ->where(function (QueryBuilder $w) use ($tokens, $marca) {
                    foreach ($tokens as $token) {
                        if (mb_strlen($token) >= 2) {
                            $w->orWhereRaw("$marca LIKE ? ESCAPE '!'", ['%' . $this->escaparLike($token) . '%']);
                        }
                    }
                })
                ->orderBy('b.name')
                ->limit(10)
                ->get(['b.id', 'b.name'])
                ->map(fn ($b) => ['id' => (int) $b->id, 'nombre' => (string) $b->name])
                ->values()
                ->all();
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'total' => $total,
            'marcas' => $marcas,
        ]);
    }

    /** Caracteres que se ignoran al comparar en el catálogo (mismos que quita sqlNormalizado()). */
    private const CATALOGO_SEPARADORES = [' ', '-', '_', '.', '/'];

    /** Minúsculas y sin espacios, guiones, guiones bajos, puntos ni diagonales. */
    private function normalizarCatalogo(string $valor): string
    {
        return str_replace(self::CATALOGO_SEPARADORES, '', mb_strtolower(trim($valor)));
    }

    /** Expresión SQL equivalente a normalizarCatalogo() para una columna (MySQL y SQLite). */
    private function sqlNormalizado(string $columna): string
    {
        $sql = "LOWER(COALESCE($columna, ''))";
        foreach (self::CATALOGO_SEPARADORES as $c) {
            $sql = "REPLACE($sql, '$c', '')";
        }

        return $sql;
    }

    /** HTML → texto plano de una línea, recortado a $max caracteres. */
    private function textoPlano(string $html, int $max): string
    {
        $texto = html_entity_decode(strip_tags(str_ireplace(['<br>', '<br/>', '<br />', '</p>', '</li>'], ' ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $texto = $this->limpiarEspacios(str_replace("\u{00A0}", ' ', $texto));

        return mb_strlen($texto) > $max ? rtrim(mb_substr($texto, 0, $max - 1)) . '…' : $texto;
    }

    // ------------------------------------------------------------------ notas y páginas

    /** GET /api/boveda/notas/{id} */
    public function notaMostrar(string $id): JsonResponse
    {
        $id = (int) $id; // whereNumber() en la ruta; (int) evita desbordes con números enormes
        $nota = BovedaNota::query()->indexables()->whereKey($id)
            ->first(['id', 'boveda', 'ruta', 'titulo', 'tipo', 'frontmatter', 'contenido', 'version']);
        if (!$nota) {
            return $this->error('Nota no encontrada.', 404);
        }

        // Salientes: a notas activas e indexables; los externos (90 Biblioteca/…) y rotos van con destino_id null.
        $salientes = DB::table('boveda_enlaces as e')
            ->leftJoin('boveda_notas as d', 'd.id', '=', 'e.destino_id')
            ->where('e.origen_id', $nota->id)
            ->where(function (QueryBuilder $w) {
                $w->whereNull('e.destino_id')
                    ->orWhere(fn (QueryBuilder $x) => $x->where('d.estado', BovedaNota::ESTADO_ACTIVA)->where('d.indexar', true));
            })
            ->orderBy('e.id')
            ->get(['e.destino_id', 'e.destino_texto', 'e.alias', 'e.tipo', 'd.titulo as destino_titulo'])
            ->map(fn ($e) => [
                'destino_id' => $e->destino_id !== null ? (int) $e->destino_id : null,
                'titulo' => $e->destino_id !== null ? (string) $e->destino_titulo : (string) ($e->alias ?: $e->destino_texto),
                'alias' => $e->alias,
                'tipo' => (string) $e->tipo,
            ])
            ->values();

        // Entrantes: una fila por nota de origen activa e indexable.
        $entrantes = DB::table('boveda_enlaces as e')
            ->join('boveda_notas as o', 'o.id', '=', 'e.origen_id')
            ->where('e.destino_id', $nota->id)
            ->where('o.estado', BovedaNota::ESTADO_ACTIVA)
            ->where('o.indexar', true)
            ->distinct()
            ->orderBy('o.titulo')
            ->get(['o.id as origen_id', 'o.titulo'])
            ->map(fn ($o) => ['origen_id' => (int) $o->origen_id, 'titulo' => (string) $o->titulo])
            ->values();

        return response()->json(['status' => 'success', 'data' => [
            'id' => $nota->id,
            'boveda' => $nota->boveda,
            'ruta' => $nota->ruta,
            'titulo' => $nota->titulo,
            'tipo' => $nota->tipo,
            'frontmatter' => $nota->frontmatter ?: new \stdClass(),
            'contenido' => $nota->contenido,
            'version' => (int) $nota->version,
            'enlaces_salientes' => $salientes,
            'enlaces_entrantes' => $entrantes,
        ]]);
    }

    /** GET /api/boveda/notas/{id}/paginas/{numero} */
    public function paginaMostrar(string $id, string $numero): JsonResponse
    {
        [$id, $numero] = [(int) $id, (int) $numero];
        $existe = BovedaNota::query()->indexables()->whereKey($id)->exists();
        $pagina = $existe
            ? BovedaPagina::query()->where('nota_id', $id)->where('numero', $numero)->first(['nota_id', 'numero', 'texto'])
            : null;

        if (!$pagina) {
            return $this->error('Página no encontrada.', 404);
        }

        return response()->json(['status' => 'success', 'data' => [
            'nota_id' => (int) $pagina->nota_id,
            'numero' => (int) $pagina->numero,
            'texto' => $pagina->texto,
        ]]);
    }

    // ------------------------------------------------------------------ propuestas

    /** POST /api/boveda/propuestas (scope `propuestas`). */
    public function propuestasGuardar(Request $request): JsonResponse
    {
        $datos = $request->all();
        $validator = Validator::make($datos, [
            'boveda' => ['required', 'string', 'in:' . implode(',', BovedaNota::bovedas())],
            'titulo' => ['required', 'string', 'max:255'],
            'contenido' => ['required', 'string', 'max:200000'],
            'nota_id' => ['nullable', 'integer', 'min:1'],
            'ruta_sugerida' => ['nullable', 'string', 'max:600'],
            'frontmatter' => ['nullable', 'array'],
            'motivo' => ['nullable', 'string', 'max:5000'],
            'contexto' => ['nullable', 'array'],
        ]);

        $nota = null;
        $validator->after(function ($v) use ($datos, &$nota) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }
            if (isset($datos['contexto']) && mb_strlen((string) json_encode($datos['contexto'], JSON_UNESCAPED_UNICODE)) > 20000) {
                $v->errors()->add('contexto', 'El contexto no puede pasar de 20,000 caracteres.');
            }
            if (isset($datos['nota_id'])) {
                // Activa, indexable y de la misma bóveda; si no, el mismo mensaje que si no existiera.
                $nota = BovedaNota::query()->indexables()
                    ->deBoveda((string) $datos['boveda'])
                    ->whereKey((int) $datos['nota_id'])
                    ->first(['id', 'version']);
                if (!$nota) {
                    $v->errors()->add('nota_id', self::MENSAJE_NOTA_INVALIDA);
                }
            }
        });

        if ($validator->fails()) {
            return $this->error((string) $validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        /** @var MarketingApiToken|null $token */
        $token = $request->attributes->get('boveda_token');

        $propuesta = BovedaPropuesta::query()->create([
            'nota_id' => $nota?->id,
            'boveda' => $datos['boveda'],
            'titulo' => $datos['titulo'],
            'ruta_sugerida' => $datos['ruta_sugerida'] ?? null,
            'contenido' => $datos['contenido'],
            'frontmatter' => $datos['frontmatter'] ?? null,
            'motivo' => $datos['motivo'] ?? null,
            'contexto' => $datos['contexto'] ?? null,
            'estado' => BovedaPropuesta::ESTADO_PENDIENTE,
            'version_base' => $nota?->version,
            'token_id' => $token?->id,
        ]);

        return response()->json(['status' => 'success', 'data' => [
            'id' => $propuesta->id,
            'estado' => BovedaPropuesta::ESTADO_PENDIENTE,
        ]], 201);
    }

    // ------------------------------------------------------------------ ayudas

    /** Notas de la bóveda técnica que la API puede devolver, con los filtros opcionales marca/tipo. */
    private function consultaFichas(array $filtros): Builder
    {
        $consulta = BovedaNota::query();
        $this->aplicarFiltros($consulta->getQuery(), $filtros, '');

        return $consulta;
    }

    private function aplicarFiltros(QueryBuilder $consulta, array $filtros, string $prefijo): void
    {
        $consulta->where($prefijo . 'boveda', BovedaNota::BOVEDA_TECNICA)
            ->where($prefijo . 'estado', BovedaNota::ESTADO_ACTIVA)
            ->where($prefijo . 'indexar', true);

        if (($filtros['marca'] ?? '') !== '') {
            $consulta->whereRaw($prefijo . "marca LIKE ? ESCAPE '!'", ['%' . $this->escaparLike($filtros['marca']) . '%']);
        }
        if (($filtros['tipo'] ?? '') !== '') {
            $consulta->where($prefijo . 'tipo', $filtros['tipo']);
        }
    }

    /** Columnas de ficha + los primeros caracteres del contenido (para el fragmento), sin leer todo el cuerpo. */
    private function columnasConExtracto(int $longitud): array
    {
        return array_merge(self::COLUMNAS_FICHA, [DB::raw('SUBSTR(contenido, 1, ' . ($longitud * 4) . ') as extracto')]);
    }

    /** Agrega un resultado si la nota no estaba (se conserva la primera coincidencia, que es la mejor). */
    private function agregar(array &$resultados, BovedaNota $nota, string $coincidencia, ?int $pagina, string $texto, array $resaltar, int $longitud): void
    {
        if (isset($resultados[$nota->id])) {
            return;
        }

        $resultados[$nota->id] = [
            'nota_id' => (int) $nota->id,
            'titulo' => $nota->titulo,
            'ruta' => $nota->ruta,
            'tipo' => $nota->tipo,
            'marca' => $nota->marca,
            'modelo' => $nota->modelo,
            'codigo' => $nota->codigo,
            'estado_comercial' => $nota->estado_comercial,
            'reemplazo' => $this->reemplazo($nota->frontmatter),
            'pagina' => $pagina,
            'fragmento' => $this->fragmento($texto, $resaltar, $longitud),
            'coincidencia' => $coincidencia,
        ];
    }

    /** frontmatter.reemplazo sin [[ ]] (lista → "a, b"); null si no hay. */
    private function reemplazo($frontmatter): ?string
    {
        $valor = is_array($frontmatter) ? ($frontmatter['reemplazo'] ?? null) : null;
        if (is_array($valor)) {
            $valor = implode(', ', array_filter(array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $valor), fn ($v) => trim($v) !== ''));
        }
        if (!is_scalar($valor)) {
            return null;
        }

        $texto = trim(ContenidoParaAgente::wikilinks((string) $valor));

        return $texto === '' ? null : $texto;
    }

    /**
     * Hasta $longitud caracteres alrededor de la primera coincidencia (frase completa primero, luego
     * cada palabra, de la más larga a la más corta). Corta en palabras completas cuando se puede.
     */
    private function fragmento(string $texto, array $resaltar, int $longitud): string
    {
        $texto = trim((string) preg_replace('/[ \t]+/u', ' ', str_replace(["\r\n", "\r"], "\n", $texto)));
        $total = mb_strlen($texto);
        if ($total <= $longitud) {
            return $texto;
        }

        $candidatos = array_values(array_unique(array_filter(array_map('trim', $resaltar), fn ($t) => $t !== '')));
        usort($candidatos, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        $inicio = 0;
        foreach ($candidatos as $c) {
            $pos = mb_stripos($texto, $c);
            if ($pos !== false) {
                $inicio = max(0, $pos - intdiv($longitud - min(mb_strlen($c), $longitud), 2));
                break;
            }
        }
        $inicio = min($inicio, $total - $longitud);

        $frag = mb_substr($texto, $inicio, $longitud);
        $margen = 40;

        if ($inicio > 0) {
            // Quitar la palabra cortada del inicio.
            if (preg_match('/^\S{0,' . $margen . '}\s+/u', $frag, $m)) {
                $frag = mb_substr($frag, mb_strlen($m[0]));
            }
            $frag = '…' . ltrim($frag);
        }
        if ($inicio + $longitud < $total) {
            // Quitar la palabra cortada del final.
            if (preg_match('/\s+\S{0,' . $margen . '}$/u', $frag, $m)) {
                $frag = mb_substr($frag, 0, mb_strlen($frag) - mb_strlen($m[0]));
            }
            $frag = rtrim($frag) . '…';
        }

        return $frag;
    }

    /**
     * Modelos normalizados a buscar en modelos_norm. Del texto libre solo valen tokens con dígitos
     * (igual que modelos_norm); si se mandó `modelo` explícito y no tiene dígitos, se usa entero.
     *
     * @return string[]
     */
    private function tokensModelo(string $valor, bool $explicito): array
    {
        $lista = BovedaNota::normalizarModelos($valor);
        $tokens = $lista ? array_values(array_filter(explode(',', $lista), fn ($t) => $t !== '')) : [];

        if ($explicito) {
            $entero = BovedaNota::normalizarModelo($valor);
            if (mb_strlen($entero) >= 2 && !in_array($entero, $tokens, true) && !preg_match('/[,\/;()]/u', $valor)) {
                $tokens[] = $entero;
            }
        }

        return $tokens;
    }

    /** Palabras del término sin operadores de FULLTEXT BOOLEAN (+-<>()~*"@). */
    private function palabras(string $termino): array
    {
        $limpio = preg_replace('/[+\-<>()~*"@]+/u', ' ', $termino) ?? '';

        return array_values(array_unique(array_filter(preg_split('/\s+/u', trim($limpio)) ?: [], fn ($p) => $p !== '')));
    }

    private function limpiarEspacios(string $valor): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $valor));
    }

    /** Escapa %, _ y ! para usar con LIKE … ESCAPE '!'. */
    private function escaparLike(string $valor): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $valor);
    }

    /** @return string[] `aplica` como lista de strings (un string se separa por comas). */
    private function listaAplica($aplica): array
    {
        if (is_string($aplica)) {
            $aplica = explode(',', $aplica);
        }
        if (!is_array($aplica)) {
            return [];
        }

        return array_values(array_filter(
            array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', $aplica),
            fn ($v) => $v !== ''
        ));
    }

    /** Valida y devuelve la respuesta 422 en JSON, o null si todo está bien. */
    private function validar(array $datos, array $reglas, array $mensajes = []): ?JsonResponse
    {
        $validator = Validator::make($datos, $reglas, $mensajes);
        if ($validator->fails()) {
            return $this->error((string) $validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        return null;
    }

    private function error(string $mensaje, int $codigo, ?array $errores = null): JsonResponse
    {
        $cuerpo = ['status' => 'error', 'message' => $mensaje];
        if ($errores !== null) {
            $cuerpo['errors'] = $errores;
        }

        return response()->json($cuerpo, $codigo);
    }
}
