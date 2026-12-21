<?php

namespace App\Support\AdminTable\Queries;

use App\Models\BovedaApiToken;
use App\Support\AdminTable\AdminTableQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Tabla de tokens de la API /api/boveda/* (panel Bóveda → Tokens). Sin exportar: son credenciales. */
class BovedaTokenTableQuery extends AdminTableQuery
{
    public function baseQuery(): Builder
    {
        return BovedaApiToken::query();
    }

    public function columns(): array
    {
        return [
            [
                'key' => 'name',
                'label' => 'Nombre',
                'sortable' => true,
                'searchable' => true,
            ],
            [
                'key' => 'key_id',
                'label' => 'Key ID',
                'type' => 'mono',
                'searchable' => true,
            ],
            [
                'key' => 'scope',
                'label' => 'Permiso',
                'type' => 'badge',
                'sortable' => true,
                'render' => fn (Model $row) => [
                    'label' => BovedaApiToken::scopeLabels()[$row->scope] ?? $row->scope,
                    'tone' => $row->scope === BovedaApiToken::SCOPE_PROPUESTAS ? 'warning' : 'info',
                ],
            ],
            [
                'key' => 'secret_last_four',
                'label' => 'Secreto',
                'type' => 'mono',
                'render' => fn (Model $row) => '••••' . $row->secret_last_four,
            ],
            [
                'key' => 'status',
                'label' => 'Estado',
                'type' => 'badge',
                'sortable' => true,
                'render' => fn (Model $row) => self::estado($row),
            ],
            [
                'key' => 'expires_at',
                'label' => 'Vence',
                'type' => 'date',
                'sortable' => true,
                'render' => fn (Model $row) => $row->expires_at ? $row->expires_at->format('d/m/Y') : 'No vence',
            ],
            [
                'key' => 'last_used_at',
                'label' => 'Último uso',
                'type' => 'date',
                'sortable' => true,
                'render' => fn (Model $row) => $row->last_used_at ? $row->last_used_at->format('d/m/Y H:i') : 'Nunca',
            ],
            [
                'key' => 'created_at',
                'label' => 'Creado',
                'type' => 'date',
                'sortable' => true,
                'render' => fn (Model $row) => $row->created_at ? $row->created_at->format('d/m/Y H:i') : '',
            ],
            [
                'key' => 'action',
                'label' => 'Acciones',
                'type' => 'actions',
            ],
        ];
    }

    /** @return array{label: string, tone: string} */
    public static function estado(Model $row): array
    {
        if (!$row->status) {
            return ['label' => 'Revocado', 'tone' => 'critical'];
        }
        if ($row->expires_at && $row->expires_at->isPast()) {
            return ['label' => 'Vencido', 'tone' => 'warning'];
        }

        return ['label' => 'Activo', 'tone' => 'success'];
    }

    public function filters(): array
    {
        return [
            ['key' => 'todos', 'label' => 'Todos', 'apply' => fn (Builder $q) => $q],
            ['key' => 'activos', 'label' => 'Activos', 'apply' => fn (Builder $q) => $q->where('status', 1)],
            ['key' => 'revocados', 'label' => 'Revocados', 'apply' => fn (Builder $q) => $q->where('status', 0)],
        ];
    }

    public function rowActions(Model $row): array
    {
        $acciones = [];

        if ($row->status) {
            // tokens.js intercepta esta acción para pedir confirmación antes de revocar.
            $acciones[] = [
                'label' => 'Revocar',
                'url' => route('admin.boveda.tokens.revocar', $row->id),
                'method' => 'POST',
            ];
        }

        $acciones[] = [
            'label' => 'Eliminar',
            'url' => route('admin.boveda.tokens.destroy', $row->id),
            'method' => 'DELETE',
            'tone' => 'critical',
            'confirm' => true,
            'summary' => [
                ['label' => 'Nombre', 'value' => $row->name],
                ['label' => 'Key ID', 'value' => $row->key_id],
            ],
        ];

        return $acciones;
    }
}
