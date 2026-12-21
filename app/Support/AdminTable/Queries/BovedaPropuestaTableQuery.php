<?php

namespace App\Support\AdminTable\Queries;

use App\Models\BovedaNota;
use App\Models\BovedaPropuesta;
use App\Support\AdminTable\AdminTableQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Tabla de propuestas de la IA (admin.boveda.propuestas.index). Ver docs/boveda/01-diseno.md §9.
 * Pestaña por defecto: Pendientes. Filtro extra ?boveda= aplicado en baseQuery().
 * No se lee `contenido` (puede pesar hasta 200,000 caracteres).
 */
class BovedaPropuestaTableQuery extends AdminTableQuery
{
    private const TZ_MX = 'America/Mexico_City';

    public function baseQuery(): Builder
    {
        $query = BovedaPropuesta::query()
            ->select(['id', 'nota_id', 'boveda', 'titulo', 'ruta_sugerida', 'motivo', 'estado', 'version_base', 'token_id', 'created_at', 'revisado_at'])
            ->with(['nota:id,titulo,ruta,version', 'token:id,name']);

        $boveda = request()->input('boveda');
        if (is_string($boveda) && in_array($boveda, BovedaNota::bovedas(), true)) {
            $query->where('boveda', $boveda);
        }

        return $query;
    }

    public function columns(): array
    {
        return [
            [
                'key' => 'titulo',
                'label' => 'Propuesta',
                'sortable' => true,
                'render' => fn (Model $row) => [
                    'value' => $row->titulo,
                    'subtext' => $row->motivo ? Str::limit((string) $row->motivo, 90) : null,
                ],
            ],
            [
                'key' => 'boveda',
                'label' => 'Bóveda',
                'type' => 'badge',
                'render' => fn (Model $row) => [
                    'label' => $row->boveda === BovedaNota::BOVEDA_CLIENTES ? 'Clientes' : 'Técnica',
                    'tone' => $row->boveda === BovedaNota::BOVEDA_CLIENTES ? 'info' : 'purple',
                ],
            ],
            [
                'key' => 'nota_id',
                'label' => 'Nota',
                'render' => function (Model $row) {
                    if ($row->nota) {
                        $cambio = $row->version_base !== null && (int) $row->nota->version !== (int) $row->version_base;

                        return [
                            'value' => $row->nota->titulo,
                            'subtext' => $cambio
                                ? "La nota cambió (v{$row->version_base} → v{$row->nota->version})"
                                : $row->nota->ruta,
                        ];
                    }

                    return ['value' => 'Nota nueva', 'subtext' => $row->ruta_sugerida ?: null];
                },
            ],
            ['key' => 'token_id', 'label' => 'Origen', 'render' => fn (Model $row) => $row->token?->name ?? '—'],
            [
                'key' => 'estado',
                'label' => 'Estado',
                'type' => 'badge',
                'sortable' => true,
                'render' => fn (Model $row) => match ($row->estado) {
                    BovedaPropuesta::ESTADO_APROBADA => ['label' => 'Aprobada', 'tone' => 'success'],
                    BovedaPropuesta::ESTADO_RECHAZADA => ['label' => 'Rechazada', 'tone' => 'critical'],
                    default => ['label' => 'Pendiente', 'tone' => 'warning'],
                },
            ],
            [
                'key' => 'created_at',
                'label' => 'Recibida',
                'sortable' => true,
                'render' => fn (Model $row) => $row->created_at
                    ? $row->created_at->copy()->timezone(self::TZ_MX)->format('d/m/Y H:i')
                    : '',
            ],
            ['key' => 'action', 'label' => 'Acciones', 'type' => 'actions'],
        ];
    }

    public function filters(): array
    {
        return [
            ['key' => 'pendientes', 'label' => 'Pendientes', 'apply' => fn (Builder $q) => $q->where('estado', BovedaPropuesta::ESTADO_PENDIENTE)],
            ['key' => 'aprobadas', 'label' => 'Aprobadas', 'apply' => fn (Builder $q) => $q->where('estado', BovedaPropuesta::ESTADO_APROBADA)],
            ['key' => 'rechazadas', 'label' => 'Rechazadas', 'apply' => fn (Builder $q) => $q->where('estado', BovedaPropuesta::ESTADO_RECHAZADA)],
            ['key' => 'todas', 'label' => 'Todas', 'apply' => fn (Builder $q) => $q],
        ];
    }

    /** Título, ruta sugerida o motivo. */
    public function search(Builder $query, string $term): Builder
    {
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($term)) . '%';

        return $query->where(function (Builder $q) use ($like) {
            $q->whereRaw("titulo LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("ruta_sugerida LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("motivo LIKE ? ESCAPE '!'", [$like]);
        });
    }

    public function rowActions(Model $row): array
    {
        return [
            [
                'label' => $row->estado === BovedaPropuesta::ESTADO_PENDIENTE ? 'Revisar' : 'Abrir',
                'url' => route('admin.boveda.propuestas.show', $row->id),
            ],
        ];
    }
}
