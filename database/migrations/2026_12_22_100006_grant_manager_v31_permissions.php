<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * NF-65: the system role «Менеджер» gets the rights of the sections added in version 3.1. Only missing rows are added
 * (whatever the owner changed in that role stays), other roles are not touched. `permissions_version` moves on so the
 * cached permission set is read again. The keys are listed here so the migration does not depend on application classes.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'stock_subscriptions.view',
        'stock_subscriptions.delete',
        'search_synonyms.view',
        'search_synonyms.create',
        'search_synonyms.update',
        'search_synonyms.delete',
        'search_misses.view',
        'search_misses.delete',
    ];

    public function up(): void
    {
        $roleId = $this->managerRoleId();

        if ($roleId === null) {
            return;
        }

        $held = DB::table('role_permissions')->where('role_id', $roleId)->whereIn('permission', self::PERMISSIONS)->pluck('permission')->all();
        $missing = array_values(array_diff(self::PERMISSIONS, $held));

        if ($missing === []) {
            return;
        }

        DB::table('role_permissions')->insert(array_map(
            fn (string $permission): array => ['role_id' => $roleId, 'permission' => $permission],
            $missing,
        ));
        DB::table('roles')->where('id', $roleId)->increment('permissions_version');
    }

    public function down(): void
    {
        $roleId = $this->managerRoleId();

        if ($roleId === null) {
            return;
        }

        if (DB::table('role_permissions')->where('role_id', $roleId)->whereIn('permission', self::PERMISSIONS)->delete() > 0) {
            DB::table('roles')->where('id', $roleId)->increment('permissions_version');
        }
    }

    private function managerRoleId(): ?int
    {
        $id = DB::table('roles')->where('code', 'manager')->where('is_system', true)->value('id');

        return $id === null ? null : (int) $id;
    }
};
