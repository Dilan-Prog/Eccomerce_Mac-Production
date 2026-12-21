<?php

namespace App\Services\Boveda;

use App\Models\BovedaEnlace;
use App\Models\BovedaNota;
use App\Models\BovedaVersion;
use App\Models\User;
use App\Services\Boveda\Excepciones\BovedaException;
use App\Services\Boveda\Excepciones\ConflictoVersionException;
use App\Services\Boveda\Excepciones\NotaSoloLecturaException;
use App\Services\Boveda\Excepciones\RutaInvalidaException;
use Illuminate\Support\Facades\DB;

/**
 * Crea y guarda notas desde el panel (o al aprobar una propuesta de la IA).
 * Ver docs/boveda/01-diseno.md §9.3.
 *
 * Todo pasa por el mismo camino que el importador: se arma el .md completo con RenderizadorNota,
 * se vuelve a leer con NotaParser (tipo, aplica, modelos, enlaces…) y el hash es el del .md.
 * Así, si después se exporta la nota y se reimporta el archivo, queda "sin_cambios".
 *
 * `$datos` (todas opcionales al guardar; en crear `ruta` es obligatoria):
 *   - ruta:         string  ruta relativa sin .md (renombrar = cambiar la ruta)
 *   - contenido:    string  cuerpo sin frontmatter
 *   - frontmatter:  array|null  frontmatter completo (null o [] = sin frontmatter)
 *   - version_base: int|null    versión sobre la que se editó; si no coincide → 409
 */
class EditorNotas
{
    private NotaParser $parser;
    private RenderizadorNota $renderizador;
    private ResolvedorEnlaces $resolvedor;
    private OrdenClientes $orden;
    private ImportadorObsidian $importador;
    private FrontmatterWriter $writer;

    public function __construct(
        ?NotaParser $parser = null,
        ?RenderizadorNota $renderizador = null,
        ?ResolvedorEnlaces $resolvedor = null,
        ?OrdenClientes $orden = null,
        ?ImportadorObsidian $importador = null
    ) {
        $this->parser = $parser ?? new NotaParser();
        $this->renderizador = $renderizador ?? new RenderizadorNota();
        $this->resolvedor = $resolvedor ?? new ResolvedorEnlaces();
        $this->orden = $orden ?? new OrdenClientes();
        $this->importador = $importador ?? new ImportadorObsidian($this->parser);
        $this->writer = new FrontmatterWriter();
    }

    // ---------------------------------------------------------------------------------------
    // Crear / guardar
    // ---------------------------------------------------------------------------------------

    public function crear(string $boveda, array $datos, ?User $user, string $origen = BovedaVersion::ORIGEN_PANEL): BovedaNota
    {
        if (!in_array($boveda, BovedaNota::bovedas(), true)) {
            throw new BovedaException('Bóveda inválida.', 'boveda');
        }

        $ruta = $this->validarRuta($boveda, (string) ($datos['ruta'] ?? ''), null);
        $frontmatter = $this->frontmatterDe($datos, []);
        $contenido = (string) ($datos['contenido'] ?? '');
        $this->validarTipo($frontmatter);

        $md = $this->renderizador->renderizar($frontmatter === [] ? null : $frontmatter, $contenido);
        $p = $this->parser->parse($ruta, $md);
        $hash = $this->renderizador->hash($md);

        return DB::transaction(function () use ($boveda, $ruta, $p, $hash, $user, $origen) {
            // Revisión dentro de la transacción (otra petición pudo crear la misma ruta).
            $this->validarRutaLibre($boveda, $ruta, null);

            $nota = BovedaNota::create($this->atributos($p, $hash) + [
                'boveda' => $boveda,
                'ruta_hash' => BovedaNota::hashRuta($ruta),
                'estado' => BovedaNota::ESTADO_ACTIVA,
                'version' => 1,
            ]);

            $this->guardarVersion($nota, $p, $hash, $origen, $user);
            $this->reemplazarEnlaces($nota->id, $p);
            $this->despuesDeCambiar($boveda);

            return $nota->fresh();
        });
    }

    /**
     * Guarda cambios de una nota existente. Si ni el contenido (hash) ni la ruta cambiaron,
     * no escribe nada ni sube la versión. Si solo cambió la ruta, no sube la versión
     * (§2.1: la versión sube con cada cambio de contenido).
     */
    public function guardar(BovedaNota $nota, array $datos, ?User $user, string $origen = BovedaVersion::ORIGEN_PANEL): BovedaNota
    {
        $this->validarEditable($nota);

        $ruta = array_key_exists('ruta', $datos) && $datos['ruta'] !== null
            ? $this->validarRuta($nota->boveda, (string) $datos['ruta'], $nota->id)
            : $nota->ruta;
        $frontmatter = $this->frontmatterDe($datos, $nota->frontmatter ?? []);
        $contenido = array_key_exists('contenido', $datos) && $datos['contenido'] !== null
            ? (string) $datos['contenido']
            : (string) $nota->contenido;
        $this->validarTipo($frontmatter);

        $md = $this->renderizador->renderizar($frontmatter === [] ? null : $frontmatter, $contenido);
        $p = $this->parser->parse($ruta, $md);
        $hash = $this->renderizador->hash($md);
        $versionBase = isset($datos['version_base']) && $datos['version_base'] !== '' ? (int) $datos['version_base'] : null;

        return DB::transaction(function () use ($nota, $ruta, $p, $hash, $versionBase, $user, $origen) {
            /** @var BovedaNota $actual */
            $actual = BovedaNota::query()->whereKey($nota->id)->lockForUpdate()->firstOrFail();
            $this->validarEditable($actual);

            if ($versionBase !== null && $versionBase !== (int) $actual->version) {
                throw new ConflictoVersionException((int) $actual->version, $versionBase);
            }

            // Se compara lo que significa la nota (cuerpo + frontmatter ya leídos), no el hash: el hash
            // de una nota importada es el del archivo original, cuyo formato YAML puede diferir del que
            // escribe FrontmatterWriter. Así, abrir y guardar sin tocar nada no sube la versión.
            $cambioContenido = $p->contenido !== (string) $actual->contenido
                || ($p->frontmatter === [] ? null : $p->frontmatter) != ($actual->frontmatter ?: null);
            $cambioRuta = $ruta !== $actual->ruta;
            if (!$cambioContenido && !$cambioRuta) {
                return $actual;
            }

            if ($cambioRuta) {
                $this->validarRutaLibre($actual->boveda, $ruta, $actual->id);
                $actual->ruta_hash = BovedaNota::hashRuta($ruta);
            }

            // Solo renombrar: el contenido es el mismo, así que se conserva su hash.
            $actual->fill($this->atributos($p, $cambioContenido ? $hash : (string) $actual->hash_contenido));
            if ($cambioContenido) {
                $actual->version = (int) $actual->version + 1;
            }
            $actual->save();

            if ($cambioContenido) {
                $this->guardarVersion($actual, $p, $hash, $origen, $user);
            }
            $this->reemplazarEnlaces($actual->id, $p);
            if ($cambioRuta) {
                // Los enlaces que llegaban por la ruta o el título viejos se vuelven a resolver.
                BovedaEnlace::query()->where('destino_id', $actual->id)->update(['destino_id' => null, 'updated_at' => now()]);
            }
            $this->despuesDeCambiar($actual->boveda);

            return $actual->fresh();
        });
    }

    /** Archiva la nota (la API deja de devolverla y los enlaces hacia ella se vuelven a resolver). */
    public function archivar(BovedaNota $nota, ?User $user = null): BovedaNota
    {
        return $this->cambiarEstado($nota, BovedaNota::ESTADO_ARCHIVADA, $user);
    }

    public function restaurar(BovedaNota $nota, ?User $user = null): BovedaNota
    {
        return $this->cambiarEstado($nota, BovedaNota::ESTADO_ACTIVA, $user);
    }

    /**
     * Archivar desde el panel deja una versión (origen panel, mismo contenido) para que el importador
     * sepa que la decisión fue de la web y no reactive la nota al reimportar Obsidian (§9.3).
     */
    private function cambiarEstado(BovedaNota $nota, string $estado, ?User $user = null): BovedaNota
    {
        return DB::transaction(function () use ($nota, $estado, $user) {
            $actual = BovedaNota::query()->whereKey($nota->id)->lockForUpdate()->firstOrFail();
            if ($actual->estado === $estado) {
                return $actual;
            }

            $actual->estado = $estado;
            if ($estado === BovedaNota::ESTADO_ARCHIVADA) {
                $actual->version = (int) $actual->version + 1;
                BovedaVersion::create([
                    'nota_id' => $actual->id,
                    'version' => $actual->version,
                    'contenido' => (string) $actual->contenido,
                    'frontmatter' => $actual->frontmatter,
                    'hash_contenido' => (string) $actual->hash_contenido,
                    'origen' => BovedaVersion::ORIGEN_PANEL,
                    'user_id' => $user?->id,
                ]);
            }
            $actual->save();
            $this->despuesDeCambiar($actual->boveda);

            return $actual->fresh();
        });
    }

    // ---------------------------------------------------------------------------------------
    // Validaciones
    // ---------------------------------------------------------------------------------------

    /** Las notas texto-manual solo se leen en el panel; las archivadas se restauran antes de editarlas. */
    public function validarEditable(BovedaNota $nota): void
    {
        if ($nota->tipo === NotaParser::TIPO_TEXTO_MANUAL) {
            throw new NotaSoloLecturaException('Los textos de manuales no se editan desde el panel: solo se leen.');
        }
        if ($nota->estado !== BovedaNota::ESTADO_ACTIVA) {
            throw new NotaSoloLecturaException('La nota está archivada. Restáurala antes de editarla.');
        }
    }

    public function esEditable(BovedaNota $nota): bool
    {
        return $nota->tipo !== NotaParser::TIPO_TEXTO_MANUAL && $nota->estado === BovedaNota::ESTADO_ACTIVA;
    }

    /**
     * Normaliza y valida una ruta: no vacía, sin `.`/`..`, sin caracteres que Obsidian o Windows
     * no aceptan, fuera de las carpetas excluidas y libre en la bóveda. Devuelve la ruta canónica.
     */
    public function validarRuta(string $boveda, string $ruta, ?int $excluirId): string
    {
        $ruta = NotaParser::normalizarRuta(trim($ruta));
        if ($ruta === '') {
            throw new RutaInvalidaException('La ruta es obligatoria (ej. "20 Situaciones/Nueva situación").');
        }
        if (mb_strlen($ruta) > 600) {
            throw new RutaInvalidaException('La ruta no puede pasar de 600 caracteres.');
        }

        $segmentos = explode('/', $ruta);
        foreach ($segmentos as $segmento) {
            if (trim($segmento) === '' || trim($segmento) !== $segmento) {
                throw new RutaInvalidaException('Cada parte de la ruta debe tener texto y no empezar ni terminar con espacios.');
            }
            if ($segmento === '.' || $segmento === '..' || str_starts_with($segmento, '.')) {
                throw new RutaInvalidaException('Las partes de la ruta no pueden empezar con punto.');
            }
            if (preg_match('/[\\\\:*?"<>|\[\]#^\x00-\x1F]/u', $segmento)) {
                throw new RutaInvalidaException('La ruta no puede llevar estos caracteres: \\ : * ? " < > | [ ] # ^');
            }
        }

        $titulo = end($segmentos);
        if (mb_strlen($titulo) > 255) {
            throw new RutaInvalidaException('El nombre de la nota no puede pasar de 255 caracteres.');
        }

        $excluir = array_map(fn ($c) => mb_strtolower((string) $c), (array) config('boveda.excluir_carpetas', []));
        foreach (array_slice($segmentos, 0, -1) as $carpeta) {
            if (in_array(mb_strtolower($carpeta), $excluir, true)) {
                throw new RutaInvalidaException("No se pueden guardar notas en la carpeta \"{$carpeta}\" (el importador la excluye).");
            }
        }

        $this->validarRutaLibre($boveda, $ruta, $excluirId);

        return $ruta;
    }

    private function validarRutaLibre(string $boveda, string $ruta, ?int $excluirId): void
    {
        $existe = BovedaNota::query()
            ->where('boveda', $boveda)
            ->where('ruta_hash', BovedaNota::hashRuta($ruta))
            ->when($excluirId !== null, fn ($q) => $q->where('id', '!=', $excluirId))
            ->exists();

        if ($existe) {
            throw new RutaInvalidaException('Ya existe una nota con esa ruta en la bóveda (puede estar archivada).');
        }
    }

    private function validarTipo(array $frontmatter): void
    {
        $tipo = $frontmatter['tipo'] ?? null;
        if (is_string($tipo) && trim($tipo) === NotaParser::TIPO_TEXTO_MANUAL) {
            throw new BovedaException('El tipo "texto-manual" solo lo crea el importador de manuales.', 'frontmatter');
        }
    }

    // ---------------------------------------------------------------------------------------
    // Frontmatter como YAML (el editor manda el YAML crudo)
    // ---------------------------------------------------------------------------------------

    /** YAML (sin las líneas `---`) → arreglo, con el mismo lector del importador. */
    public static function frontmatterDesdeYaml(?string $yaml): array
    {
        $yaml = FrontmatterParser::normalizarSaltos((string) $yaml);
        if (trim($yaml) === '') {
            return [];
        }
        foreach (explode("\n", $yaml) as $linea) {
            if (rtrim($linea) === '---') {
                throw new BovedaException('El frontmatter no puede llevar líneas "---".', 'frontmatter');
            }
        }

        return (new FrontmatterParser())->parse("---\n" . rtrim($yaml, "\n") . "\n---\n")['frontmatter'];
    }

    /** Arreglo → YAML sin las líneas `---` (lo que se muestra en el textarea del editor). */
    public function yamlDesdeFrontmatter(?array $frontmatter): string
    {
        $yaml = $this->writer->escribir($frontmatter ?? []);
        if ($yaml === '') {
            return '';
        }
        $lineas = explode("\n", rtrim($yaml, "\n"));

        return implode("\n", array_slice($lineas, 1, -1));
    }

    /** `.md` completo (sin páginas) de un frontmatter + contenido: para versiones y diferencias. */
    public function markdown(?array $frontmatter, ?string $contenido): string
    {
        return $this->renderizador->renderizar($frontmatter ?: null, (string) $contenido);
    }

    private function frontmatterDe(array $datos, array $porDefecto): array
    {
        if (array_key_exists('frontmatter_yaml', $datos) && $datos['frontmatter_yaml'] !== null) {
            return self::frontmatterDesdeYaml((string) $datos['frontmatter_yaml']);
        }
        if (array_key_exists('frontmatter', $datos)) {
            return is_array($datos['frontmatter']) ? $datos['frontmatter'] : [];
        }

        return $porDefecto;
    }

    // ---------------------------------------------------------------------------------------
    // Escritura
    // ---------------------------------------------------------------------------------------

    /** Mismos campos derivados que el importador (indexar/sensible incluidos). */
    private function atributos(NotaParseada $p, string $hash): array
    {
        $sensible = $this->importador->esSensible($p);

        return [
            'ruta' => mb_substr($p->ruta, 0, 600),
            'titulo' => mb_substr($p->titulo, 0, 255),
            'carpeta' => $p->carpeta,
            'tipo' => $p->tipo,
            'frontmatter' => $p->frontmatter === [] ? null : $p->frontmatter,
            'contenido' => $p->contenido,
            'aplica' => $p->aplica,
            'pasar_a_humano' => $p->pasarAHumano,
            'marca' => $p->marca,
            'modelo' => $p->modelo,
            'codigo' => $p->codigo,
            'modelos_norm' => $p->modelosNorm,
            'estado_comercial' => $p->estadoComercial,
            'indexar' => !$sensible && !$p->vacia,
            'sensible' => $sensible,
            'hash_contenido' => $hash,
        ];
    }

    private function guardarVersion(BovedaNota $nota, NotaParseada $p, string $hash, string $origen, ?User $user): void
    {
        BovedaVersion::create([
            'nota_id' => $nota->id,
            'version' => (int) $nota->version,
            'contenido' => $p->contenido,
            'frontmatter' => $p->frontmatter === [] ? null : $p->frontmatter,
            'hash_contenido' => $hash,
            'origen' => $origen,
            'user_id' => $user?->id,
        ]);
    }

    /** Igual que el importador: se reemplazan completos y destino_id lo llena ResolvedorEnlaces. */
    private function reemplazarEnlaces(int $notaId, NotaParseada $p): void
    {
        BovedaEnlace::query()->where('origen_id', $notaId)->delete();

        if ($p->enlaces === []) {
            return;
        }

        $ahora = now();
        $filas = [];
        foreach ($p->enlaces as $enlace) {
            $filas[] = [
                'origen_id' => $notaId,
                'destino_id' => null,
                'destino_texto' => mb_substr($enlace['destino'], 0, 600),
                'alias' => $enlace['alias'] === null ? null : mb_substr($enlace['alias'], 0, 255),
                'ancla' => $enlace['ancla'] === null ? null : mb_substr($enlace['ancla'], 0, 255),
                'tipo' => $enlace['tipo'],
                'campo' => $enlace['campo'],
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ];
        }

        foreach (array_chunk($filas, 500) as $lote) {
            DB::table('boveda_enlaces')->insert($lote);
        }
    }

    /** Resuelve los enlaces pendientes de la bóveda y, en clientes, recalcula `orden` (§4.4). */
    private function despuesDeCambiar(string $boveda): void
    {
        $this->resolvedor->resolver($boveda);

        if ($boveda === BovedaNota::BOVEDA_CLIENTES) {
            $this->orden->recalcular($boveda);
        }
    }
}
