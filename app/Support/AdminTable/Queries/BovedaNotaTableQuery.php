<?php

namespace App\Support\AdminTable\Queries;

use App\Models\BovedaNota;
use App\Support\AdminTable\AdminTableQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla de notas de la Bóveda (admin.boveda.index). Ver docs/boveda/01-diseno.md §9.
 *
 * Pestañas por estado (Activas / Archivadas / Todas). Los demás filtros llegan en el query
 * string (?boveda=&carpeta=&tipo=&sensible=si|no) y se aplican en baseQuery() para que también
 * cuenten en las pestañas. No se lee `contenido` (longText) para no cargar ≈90 MB de manuales.
 */
class BovedaNotaTableQuery extends AdminTableQuery
{
    private const TZ_MX = 'America/Mexico_City';

    private const COLUMNAS = [
        'id', 'boveda', 'ruta', 'titulo', 'carpeta', 'tipo', 'version', 'estado', 'indexar', 'sensible',
        'updated_at', 'created_at',
    ];

    public function baseQuery(): Builder
    {
        $query = BovedaNota::query()->select(self::COLUMNAS);
        $request = request();

        $boveda = $request->input('boveda');
        if (is_string($boveda) && in_array($boveda, BovedaNota::bovedas(), true)) {
            $query->where('boveda', $boveda);
        }

        $carpeta = $request->input('carpeta');
        if (is_string($carpeta) && $carpeta !== '') {
            $carpeta === '(raiz)' ? $query->whereNull('carpeta') : $query->where('carpeta', $carpeta);
        }

        $tipo = $request->input('tipo');
        if (is_string($tipo) && $tipo !== '') {
            $tipo === '(sin tipo)' ? $query->whereNull('tipo') : $query->where('tipo', $tipo);
        }

        $sensible = $request->input('sensible');
        if ($sensible === 'si') {
            $query->where('sensible', true);
        } elseif ($sensible === 'no') {
            $query->where('sensible', false);
        }

        return $query;
    }

    public function columns(): array
    {
        return [
            [
                'key' => 'titulo',
                'label' => 'Nota',
                'sortable' => true,
                'render' => fn (Model $row) => ['value' => $row->titulo, 'subtext' => $row->ruta],
            ],
            [
                'key' => 'boveda',
                'label' => 'Bóveda',
                'type' => 'badge',
                'sortable' => true,
                'render' => fn (Model $row) => [
                    'label' => $row->boveda === BovedaNota::BOVEDA_CLIENTES ? 'Clientes' : 'Técnica',
                    'tone' => $row->boveda === BovedaNota::BOVEDA_CLIENTES ? 'info' : 'purple',
                ],
            ],
            ['key' => 'carpeta', 'label' => 'Carpeta', 'sortable' => true, 'render' => fn (Model $row) => $row->carpeta ?? '(raíz)'],
            ['key' => 'tipo', 'label' => 'Tipo', 'type' => 'mono', 'sortable' => true, 'render' => fn (Model $row) => $row->tipo ?? '—'],
            ['key' => 'version', 'label' => 'Versión', 'type' => 'mono', 'sortable' => true, 'render' => fn (Model $row) => 'v' . $row->version],
            [
                'key' => 'estado',
                'label' => 'Estado',
                'type' => 'badge',
                'render' => fn (Model $row) => $row->estado === BovedaNota::ESTADO_ACTIVA
                    ? ['label' => 'Activa', 'tone' => 'success']
                    : ['label' => 'Archivada', 'tone' => 'warning'],
            ],
            [
                'key' => 'indexar',
                'label' => 'API',
                'type' => 'badge',
                'render' => fn (Model $row) => $row->sensible
                    ? ['label' => 'Sensible', 'tone' => 'critical']
                    : ($row->indexar ? ['label' => 'Indexable', 'tone' => 'success'] : ['label' => 'No indexable', 'tone' => 'warning']),
            ],
            [
                'key' => 'updated_at',
                'label' => 'Actualizada',
                'sortable' => true,
                'render' => fn (Model $row) => $row->updated_at
                    ? $row->updated_at->copy()->timezone(self::TZ_MX)->format('d/m/Y H:i')
                    : '',
            ],
            ['key' => 'action', 'label' => 'Acciones', 'type' => 'actions'],
        ];
    }

    public function filters(): array
    {
        return [
            ['key' => 'activas', 'label' => 'Activas', 'apply' => fn (Builder $q) => $q->where('estado', BovedaNota::ESTADO_ACTIVA)],
            ['key' => 'archivadas', 'label' => 'Archivadas', 'apply' => fn (Builder $q) => $q->where('estado', BovedaNota::ESTADO_ARCHIVADA)],
            ['key' => 'todas', 'label' => 'Todas', 'apply' => fn (Builder $q) => $q],
        ];
    }

    /** Título o ruta (LIKE con los comodines escapados). */
    public function search(Builder $query, string $term): Builder
    {
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($term)) . '%';

        return $query->where(function (Builder $q) use ($like) {
            $q->whereRaw("titulo LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("ruta LIKE ? ESCAPE '!'", [$like]);
        });
    }

    public function rowActions(Model $row): array
    {
        return [
            ['label' => 'Abrir', 'url' => route('admin.boveda.notas.show', $row->id)],
        ];
    }
}
