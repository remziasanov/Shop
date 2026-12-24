<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * NF-107: the system role «Менеджер» may view the journal and prepare warehouse documents and returns; posting,
 * cancelling, corrections, deletion, journal export and the settings are not granted. Only missing rows are added
 * (whatever the owner changed in that role stays), other roles are not touched. The keys are listed here so the
 * migration does not depend on application classes.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'stock_movements.view',
        'stock_receipts.view', 'stock_receipts.create', 'stock_receipts.update',
        'stocktakes.view', 'stocktakes.create', 'stocktakes.update',
        'returns.view', 'returns.create',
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
