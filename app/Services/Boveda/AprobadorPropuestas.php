<?php

namespace App\Services\Boveda;

use App\Models\BovedaNota;
use App\Models\BovedaPropuesta;
use App\Models\BovedaVersion;
use App\Models\User;
use App\Services\Boveda\Excepciones\PropuestaRevisadaException;
use Illuminate\Support\Facades\DB;

/**
 * Aprueba o rechaza las propuestas (borradores) que manda la IA por POST /api/boveda/propuestas.
 * Ver docs/boveda/01-diseno.md §9.3.
 *
 * Aprobar aplica la propuesta con EditorNotas (origen `propuesta`): si `nota_id` es null crea la
 * nota en `ruta_sugerida` o en "00 Entrada/{titulo}". Si la nota cambió desde `version_base`
 * la pantalla lo avisa, pero se puede aprobar igual (no se manda version_base al editor).
 */
class AprobadorPropuestas
{
    public const CARPETA_ENTRADA = '00 Entrada';

    private EditorNotas $editor;

    public function __construct(?EditorNotas $editor = null)
    {
        $this->editor = $editor ?? new EditorNotas();
    }

    /**
     * @param string|null $contenidoEditado cuerpo corregido en la pantalla (null = el de la propuesta)
     * @param array{frontmatter?: array|null, frontmatter_yaml?: string|null, ruta?: string|null, comentario?: string|null} $opciones
     */
    public function aprobar(BovedaPropuesta $propuesta, ?User $user, ?string $contenidoEditado = null, array $opciones = []): BovedaNota
    {
        return DB::transaction(function () use ($propuesta, $user, $contenidoEditado, $opciones) {
            $actual = $this->bloquearPendiente($propuesta);

            ['contenido' => $contenido, 'frontmatter' => $frontmatter] = $this->separar($actual);
            if ($contenidoEditado !== null) {
                $contenido = $contenidoEditado;
            }
            if (array_key_exists('frontmatter_yaml', $opciones) && $opciones['frontmatter_yaml'] !== null) {
                $frontmatter = EditorNotas::frontmatterDesdeYaml($opciones['frontmatter_yaml']);
            } elseif (array_key_exists('frontmatter', $opciones)) {
                $frontmatter = is_array($opciones['frontmatter']) ? $opciones['frontmatter'] : [];
            }

            $nota = $actual->nota_id ? BovedaNota::find($actual->nota_id) : null;
            $datos = ['contenido' => $contenido];
            if ($frontmatter !== null) {
                $datos['frontmatter'] = $frontmatter;
            }

            if ($nota !== null) {
                $nota = $this->editor->guardar($nota, $datos, $user, BovedaVersion::ORIGEN_PROPUESTA);
            } else {
                $datos['ruta'] = trim((string) ($opciones['ruta'] ?? '')) !== ''
                    ? (string) $opciones['ruta']
                    : $this->rutaSugerida($actual);
                $nota = $this->editor->crear($actual->boveda, $datos, $user, BovedaVersion::ORIGEN_PROPUESTA);
            }

            $actual->forceFill([
                'estado' => BovedaPropuesta::ESTADO_APROBADA,
                'nota_id' => $nota->id,
                'revisado_por' => $user?->id,
                'revisado_at' => now(),
                'comentario_revision' => $this->comentario($opciones['comentario'] ?? null),
            ])->save();

            return $nota;
        });
    }

    public function rechazar(BovedaPropuesta $propuesta, ?User $user, ?string $comentario = null): BovedaPropuesta
    {
        return DB::transaction(function () use ($propuesta, $user, $comentario) {
            $actual = $this->bloquearPendiente($propuesta);

            $actual->forceFill([
                'estado' => BovedaPropuesta::ESTADO_RECHAZADA,
                'revisado_por' => $user?->id,
                'revisado_at' => now(),
                'comentario_revision' => $this->comentario($comentario),
            ])->save();

            return $actual;
        });
    }

    /** true si la nota ya va en otra versión distinta de la que vio la IA. */
    public function cambioDesdeBase(BovedaPropuesta $propuesta): bool
    {
        $nota = $propuesta->nota;

        return $nota !== null
            && $propuesta->version_base !== null
            && (int) $nota->version !== (int) $propuesta->version_base;
    }

    /**
     * Cuerpo y frontmatter que propone la IA. Si el `contenido` trae su propio bloque `---`
     * se separa (y se mezcla sobre `frontmatter`). frontmatter null = "no lo cambies".
     *
     * @return array{contenido: string, frontmatter: array|null}
     */
    public function separar(BovedaPropuesta $propuesta): array
    {
        $frontmatter = is_array($propuesta->frontmatter) ? $propuesta->frontmatter : null;
        $leido = (new FrontmatterParser())->parse((string) $propuesta->contenido);

        if ($leido['frontmatter'] !== []) {
            return [
                'contenido' => $leido['cuerpo'],
                'frontmatter' => array_merge($frontmatter ?? [], $leido['frontmatter']),
            ];
        }

        return ['contenido' => FrontmatterParser::normalizarSaltos((string) $propuesta->contenido), 'frontmatter' => $frontmatter];
    }

    /** `ruta_sugerida` o "00 Entrada/{titulo}" (el título sin caracteres que no van en un nombre de archivo). */
    public function rutaSugerida(BovedaPropuesta $propuesta): string
    {
        if (trim((string) $propuesta->ruta_sugerida) !== '') {
            return (string) $propuesta->ruta_sugerida;
        }

        $titulo = preg_replace('/[\\\\\/:*?"<>|\[\]#^\x00-\x1F]+/u', '-', (string) $propuesta->titulo) ?? '';
        $titulo = trim(preg_replace('/\s+/u', ' ', $titulo) ?? '', " .-");
        if ($titulo === '') {
            $titulo = 'Propuesta ' . $propuesta->id;
        }

        return self::CARPETA_ENTRADA . '/' . mb_substr($titulo, 0, 200);
    }

    private function bloquearPendiente(BovedaPropuesta $propuesta): BovedaPropuesta
    {
        /** @var BovedaPropuesta $actual */
        $actual = BovedaPropuesta::query()->whereKey($propuesta->id)->lockForUpdate()->firstOrFail();
        if ($actual->estado !== BovedaPropuesta::ESTADO_PENDIENTE) {
            throw new PropuestaRevisadaException($actual->estado);
        }

        return $actual;
    }

    private function comentario(?string $comentario): ?string
    {
        $comentario = trim((string) $comentario);

        return $comentario === '' ? null : mb_substr($comentario, 0, 5000);
    }
}
