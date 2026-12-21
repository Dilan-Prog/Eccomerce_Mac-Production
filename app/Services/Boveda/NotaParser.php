<?php

namespace App\Services\Boveda;

use App\Models\BovedaEnlace;
use App\Models\BovedaNota;
use Normalizer;

/**
 * Convierte el texto de una nota .md de Obsidian en un NotaParseada (puro, sin BD).
 * Ver docs/boveda/01-diseno.md §4.2.
 *
 * Se procesa línea por línea con estado de fence (```` ``` ```` y `~~~~`): nada de regex `/s`
 * sobre el archivo completo, porque hay archivos de 6.7 MB que rebasan `pcre.backtrack_limit`.
 */
class NotaParser
{
    public const TIPO_TEXTO_MANUAL = 'texto-manual';

    /** Destinos que apuntan a la biblioteca de PDFs (fuera de la bóveda). */
    public const PREFIJO_EXTERNO = '90 Biblioteca/';

    /** Encabezado de página: `## Pág. N` + opcional ` · [[…|abrir aquí]]` o ` · [abrir aquí](file:///…)`. */
    private const REGEX_PAGINA = '/^## Pág\. (\d+)(\s·.*)?$/u';

    private const REGEX_WIKILINK = '/(!?)\[\[([^\[\]]+)\]\]/u';

    private FrontmatterParser $frontmatterParser;

    public function __construct(?FrontmatterParser $frontmatterParser = null)
    {
        $this->frontmatterParser = $frontmatterParser ?? new FrontmatterParser();
    }

    /**
     * Ruta relativa canónica: `/` como separador, sin `./` ni `/` inicial, sin `.md` y en NFC
     * (macOS guarda los nombres en NFD; así el hash de la ruta es el mismo en cualquier equipo).
     */
    public static function normalizarRuta(string $ruta): string
    {
        $ruta = str_replace('\\', '/', $ruta);
        $ruta = preg_replace('#/+#', '/', $ruta) ?? $ruta;
        while (strncmp($ruta, './', 2) === 0) {
            $ruta = substr($ruta, 2);
        }
        $ruta = trim($ruta, '/');

        if (strcasecmp(substr($ruta, -3), '.md') === 0) {
            $ruta = substr($ruta, 0, -3);
        }

        return self::nfc($ruta);
    }

    /** NFC si la extensión intl está disponible; si no, el texto tal cual. */
    public static function nfc(string $texto): string
    {
        if (class_exists(Normalizer::class)) {
            $n = Normalizer::normalize($texto, Normalizer::FORM_C);
            if (is_string($n)) {
                return $n;
            }
        }

        return $texto;
    }

    public function parse(string $rutaRelativa, string $raw): NotaParseada
    {
        $nota = new NotaParseada();

        $nota->ruta = self::normalizarRuta($rutaRelativa);
        $pos = strrpos($nota->ruta, '/');
        $nota->titulo = $pos === false ? $nota->ruta : substr($nota->ruta, $pos + 1);
        $nota->carpeta = $pos === false ? null : mb_substr(substr($nota->ruta, 0, (int) strpos($nota->ruta, '/')), 0, 255);

        $texto = FrontmatterParser::normalizarSaltos($raw);
        $nota->hash = hash('sha256', $texto);
        $nota->vacia = trim($texto) === '';

        // MySQL (utf8mb4 estricto) rechaza bytes inválidos: se reemplazan después de calcular el hash.
        if (!mb_check_encoding($texto, 'UTF-8')) {
            $texto = mb_convert_encoding($texto, 'UTF-8', 'UTF-8');
        }

        ['frontmatter' => $frontmatter, 'cuerpo' => $cuerpo] = $this->frontmatterParser->parse($texto);
        unset($texto);

        $nota->frontmatter = $frontmatter;
        $nota->tipo = $this->aTexto($frontmatter['tipo'] ?? null, 40);

        $this->procesarCuerpo($nota, $cuerpo, $nota->tipo === self::TIPO_TEXTO_MANUAL);
        $this->enlacesDeFrontmatter($nota);
        $this->camposDerivados($nota);

        return $nota;
    }

    /** Recorre el cuerpo línea por línea: contenido, páginas y enlaces. */
    private function procesarCuerpo(NotaParseada $nota, string $cuerpo, bool $esManual): void
    {
        $contenido = [];
        $paginas = [];          // numero => string[] líneas
        $paginaActual = null;   // numero de la página abierta
        $fence = null;          // [caracter, longitud] del fence abierto
        $enComentario = false;  // dentro de %% … %% de varias líneas
        $enlaces = [];

        $inicio = 0;
        $largo = strlen($cuerpo);
        while ($inicio <= $largo) {
            $fin = strpos($cuerpo, "\n", $inicio);
            $linea = $fin === false ? substr($cuerpo, $inicio) : substr($cuerpo, $inicio, $fin - $inicio);
            $inicio = $fin === false ? $largo + 1 : $fin + 1;

            $marca = $this->marcaFence($linea);

            if ($fence !== null) {
                // Cierre: mismo carácter y misma longitud, sin nada más en la línea.
                $esCierre = $marca !== null && $marca[0] === $fence[0] && $marca[1] === $fence[1] && trim($marca[2]) === '';
                if ($esCierre) {
                    $fence = null;
                }
                if ($paginaActual === null) {
                    $contenido[] = $linea;
                } elseif (!$esCierre) {
                    $paginas[$paginaActual][] = $linea;
                }
                continue;
            }

            if ($marca !== null) {
                // Apertura. En fences de backticks la info no puede llevar backticks (CommonMark).
                if (!($marca[0] === '`' && strpos($marca[2], '`') !== false)) {
                    $fence = [$marca[0], $marca[1]];
                    if ($paginaActual === null) {
                        $contenido[] = $linea;
                    }
                    continue;
                }
            }

            if ($esManual && strncmp($linea, '## Pág.', 8) === 0 && preg_match(self::REGEX_PAGINA, $linea, $m)) {
                $paginaActual = (int) $m[1];
                if (!isset($paginas[$paginaActual])) {
                    $paginas[$paginaActual] = [];
                } else {
                    $paginas[$paginaActual][] = '';
                }
                // Los enlaces de los encabezados de página no se guardan (§2.3).
                continue;
            }

            $this->extraerEnlacesDeLinea($linea, $enComentario, $enlaces);

            if ($paginaActual === null) {
                $contenido[] = $linea;
            } else {
                $paginas[$paginaActual][] = $linea;
            }
        }

        $nota->contenido = trim(implode("\n", $contenido));

        foreach ($paginas as $numero => $lineas) {
            $nota->paginas[$numero] = $this->recortarLineasVacias($lineas);
        }

        $nota->enlaces = array_values($enlaces);
    }

    /**
     * Si la línea es un delimitador de fence (hasta 3 espacios + ``` o ~~~ o más), devuelve
     * [caracter, longitud, resto]; si no, null.
     *
     * @return array{0: string, 1: int, 2: string}|null
     */
    private function marcaFence(string $linea): ?array
    {
        $sinEspacios = ltrim($linea, ' ');
        if ($sinEspacios === '' || strlen($linea) - strlen($sinEspacios) > 3) {
            return null;
        }

        $c = $sinEspacios[0];
        if ($c !== '`' && $c !== '~') {
            return null;
        }

        $n = strspn($sinEspacios, $c);
        if ($n < 3) {
            return null;
        }

        return [$c, $n, (string) substr($sinEspacios, $n)];
    }

    /** @param string[] $lineas */
    private function recortarLineasVacias(array $lineas): string
    {
        while ($lineas !== [] && trim($lineas[0]) === '') {
            array_shift($lineas);
        }
        while ($lineas !== [] && trim($lineas[count($lineas) - 1]) === '') {
            array_pop($lineas);
        }

        return implode("\n", $lineas);
    }

    /**
     * Extrae los wikilinks visibles de una línea (fuera de código en línea y de comentarios %% %%).
     *
     * @param array<string, array<string, mixed>> $enlaces se acumulan aquí (clave = deduplicación)
     */
    private function extraerEnlacesDeLinea(string $linea, bool &$enComentario, array &$enlaces): void
    {
        if (strpos($linea, '`') !== false) {
            $linea = preg_replace('/(`+).+?\1/u', ' ', $linea) ?? $linea;
        }

        if (strpos($linea, '%%') !== false) {
            $visible = '';
            foreach (explode('%%', $linea) as $i => $parte) {
                if ($i > 0) {
                    $enComentario = !$enComentario;
                }
                if (!$enComentario) {
                    $visible .= $parte . ' ';
                }
            }
            $linea = $visible;
        } elseif ($enComentario) {
            return;
        }

        if (strpos($linea, '[[') === false) {
            return;
        }

        $this->agregarWikilinks($linea, BovedaEnlace::TIPO_NOTA, null, $enlaces);
    }

    /** Wikilinks dentro de valores del frontmatter (ej. `reemplazo: "[[Honeywell DC2800]]"`). */
    private function enlacesDeFrontmatter(NotaParseada $nota): void
    {
        $enlaces = [];
        foreach ($nota->frontmatter as $campo => $valor) {
            if ($campo === FrontmatterParser::CLAVE_CRUDO) {
                continue;
            }
            $valores = is_array($valor) ? $valor : [$valor];
            foreach ($valores as $v) {
                if (is_string($v) && strpos($v, '[[') !== false) {
                    $this->agregarWikilinks($v, BovedaEnlace::TIPO_FRONTMATTER, mb_substr((string) $campo, 0, 60), $enlaces);
                }
            }
        }

        foreach ($enlaces as $enlace) {
            $nota->enlaces[] = $enlace;
        }
    }

    /** @param array<string, array<string, mixed>> $enlaces */
    private function agregarWikilinks(string $texto, string $tipo, ?string $campo, array &$enlaces): void
    {
        if (!preg_match_all(self::REGEX_WIKILINK, $texto, $coincidencias, PREG_SET_ORDER)) {
            return;
        }

        foreach ($coincidencias as $m) {
            $interior = $m[2];
            $alias = null;
            $ancla = null;

            $p = strpos($interior, '|');
            if ($p !== false) {
                $alias = trim(substr($interior, $p + 1));
                $interior = substr($interior, 0, $p);
                // En tablas de Obsidian el separador se escribe "\|".
                if (substr($interior, -1) === '\\') {
                    $interior = substr($interior, 0, -1);
                }
            }

            $h = strpos($interior, '#');
            if ($h !== false) {
                $ancla = trim(substr($interior, $h + 1));
                $interior = substr($interior, 0, $h);
            }

            $destino = trim($interior);
            if (strcasecmp(substr($destino, -3), '.md') === 0) {
                $destino = substr($destino, 0, -3);
            }
            if ($destino === '') {
                continue; // [[#ancla]]: enlace dentro de la misma nota
            }

            $destino = mb_substr($destino, 0, 600);
            $alias = $alias === null || $alias === '' ? null : mb_substr($alias, 0, 255);
            $ancla = $ancla === null || $ancla === '' ? null : mb_substr($ancla, 0, 255);
            $tipoFinal = strncmp($destino, self::PREFIJO_EXTERNO, strlen(self::PREFIJO_EXTERNO)) === 0
                ? BovedaEnlace::TIPO_EXTERNO
                : $tipo;

            $clave = implode("\x1F", [mb_strtolower($destino), $alias, $ancla, $tipoFinal, $campo]);
            $enlaces[$clave] = [
                'destino' => $destino,
                'alias' => $alias,
                'ancla' => $ancla,
                'tipo' => $tipoFinal,
                'campo' => $tipoFinal === BovedaEnlace::TIPO_NOTA ? null : $campo,
            ];
        }
    }

    /** marca/modelo/codigo/estado_comercial (técnica) y aplica/pasar_a_humano (clientes). */
    private function camposDerivados(NotaParseada $nota): void
    {
        $fm = $nota->frontmatter;

        $nota->marca = $this->aTexto($fm['marca'] ?? null, 100);
        $nota->modelo = $this->aTexto($fm['modelo'] ?? null, 150);
        $nota->codigo = $this->aTexto($fm['codigo'] ?? null, 150);
        $nota->estadoComercial = $this->aTexto($fm['estado_comercial'] ?? null, 255);
        $nota->modelosNorm = BovedaNota::normalizarModelos(
            $this->aTexto($fm['modelo'] ?? null, null),
            $this->aTexto($fm['codigo'] ?? null, null)
        );

        $aplica = $fm['aplica'] ?? null;
        if (is_string($aplica)) {
            $aplica = explode(',', $aplica);
        }
        if (is_array($aplica)) {
            $lista = [];
            foreach ($aplica as $item) {
                if (is_scalar($item)) {
                    $item = trim((string) $item);
                    if ($item !== '') {
                        $lista[] = $item;
                    }
                }
            }
            $nota->aplica = $lista === [] ? null : $lista;
        }

        $pasar = $fm['pasar_a_humano'] ?? false;
        if (is_string($pasar)) {
            $pasar = in_array(mb_strtolower(trim($pasar)), ['true', 'sí', 'si', 'yes', '1'], true);
        }
        $nota->pasarAHumano = (bool) $pasar;
    }

    /** Valor del frontmatter como texto: listas unidas con ", "; vacío → null. */
    private function aTexto($valor, ?int $max): ?string
    {
        if ($valor === null) {
            return null;
        }

        if (is_array($valor)) {
            $partes = [];
            foreach ($valor as $v) {
                if (is_scalar($v) && trim((string) $v) !== '') {
                    $partes[] = trim(is_bool($v) ? ($v ? 'true' : 'false') : (string) $v);
                }
            }
            $texto = implode(', ', $partes);
        } elseif (is_bool($valor)) {
            $texto = $valor ? 'true' : 'false';
        } elseif (is_scalar($valor)) {
            $texto = trim((string) $valor);
        } else {
            return null;
        }

        if ($texto === '') {
            return null;
        }

        return $max === null ? $texto : mb_substr($texto, 0, $max);
    }
}
