<?php

namespace Tests\Support;

use App\Models\BovedaNota;
use App\Models\Role;
use App\Models\RoleModulePermission;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * Prepara las pruebas del panel de la Bóveda: usuarios + roles + permisos granulares
 * (SQLite en memoria, sin RefreshDatabase) y las tablas boveda_*.
 */
trait PreparaPanelBoveda
{
    use CreatesBovedaTables;
    use InteractsWithAttributionTestMode;

    protected function prepararPanelBoveda(): void
    {
        // Primero usuarios/roles (la tabla users real); CreatesBovedaTables solo crea una mínima si no existe.
        $this->prepareAdminUsersTables();
        if (!Schema::hasColumn('role_module_permissions', 'can_edit')) {
            (require database_path('migrations/2026_08_26_130000_add_granular_actions_to_role_module_permissions_table.php'))->up();
        }
        $this->prepareBovedaTables();
    }

    protected function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'name' => 'Admin Bóveda']);
    }

    /** Admin con rol restringido: $permisos = ['boveda' => ['view' => true, 'edit' => false, …]] o ['dashboard']. */
    protected function adminConRol(array $permisos): User
    {
        $role = Role::create(['name' => 'Rol ' . uniqid(), 'slug' => 'rol-' . uniqid(), 'is_system' => false]);
        foreach ($permisos as $modulo => $acciones) {
            if (is_int($modulo)) {
                $modulo = $acciones;
                $acciones = [];
            }
            $fila = ['role_id' => $role->id, 'module_key' => $modulo, 'can_access' => true];
            foreach (RoleModulePermission::GRANULAR_ACTIONS as $accion) {
                $fila['can_' . $accion] = (bool) ($acciones[$accion] ?? false);
            }
            RoleModulePermission::create($fila);
        }

        return User::factory()->create(['role' => 'admin', 'role_id' => $role->id]);
    }

    /** Nota de clientes con frontmatter y contenido dados (hash coherente con RenderizadorNota). */
    protected function notaClientes(string $ruta, array $frontmatter = ['tipo' => 'situacion'], string $contenido = 'Texto', array $extra = []): BovedaNota
    {
        $pos = strrpos($ruta, '/');

        return BovedaNota::factory()->create(array_merge([
            'boveda' => BovedaNota::BOVEDA_CLIENTES,
            'ruta' => $ruta,
            'ruta_hash' => BovedaNota::hashRuta($ruta),
            'titulo' => $pos === false ? $ruta : substr($ruta, $pos + 1),
            'carpeta' => $pos === false ? null : substr($ruta, 0, (int) strpos($ruta, '/')),
            'tipo' => $frontmatter['tipo'] ?? null,
            'frontmatter' => $frontmatter ?: null,
            'contenido' => $contenido,
            'hash_contenido' => hash('sha256', 'x' . $ruta),
        ], $extra));
    }
}
