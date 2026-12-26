<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * NF-149, D-355: the system role «Менеджер» gets four stage 34 rights — only while its set is still exactly the
 * default of the previous version (the owner has not changed it); otherwise nothing is granted and the log says so.
 * The keys are listed here so the migration does not depend on application classes.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['gift_certificates.view', 'gift_certificates.redeem', 'loyalty.view', 'loyalty.spend'];

    private const PREVIOUS_DEFAULTS = [
        'dashboard.view', 'orders.view', 'orders.update', 'orders.export', 'orders.edit_items',
        'orders.create_from_inquiry', 'orders.create', 'orders.payment', 'products.view', 'products.create',
        'products.update', 'products.delete', 'products.bulk', 'price_history.view', 'price_rules.view',
        'categories.view', 'categories.create', 'categories.update', 'categories.delete', 'attributes.view',
        'attributes.create', 'attributes.update', 'attributes.delete', 'option_types.view', 'option_types.create',
        'option_types.update', 'option_types.delete', 'imports.view', 'imports.run', 'exports.view',
        'exports.create', 'home.update', 'pages.view', 'pages.create', 'pages.update',
        'pages.delete', 'menu.view', 'menu.create', 'menu.update', 'menu.delete',
        'customers.view', 'customers.update', 'customers.change_group', 'customers.block', 'wholesale_applications.view',
        'wholesale_applications.decide', 'customer_groups.view', 'promo_codes.view', 'promo_links.view', 'stock_subscriptions.view',
        'stock_subscriptions.delete', 'search_synonyms.view', 'search_synonyms.create', 'search_synonyms.update', 'search_synonyms.delete',
        'search_misses.view', 'search_misses.delete', 'reviews.view', 'reviews.moderate', 'reviews.reply',
        'discount_rules.view', 'blog.view', 'blog.create', 'blog.update', 'blog.delete',
        'blog.publish', 'collections.view', 'collections.create', 'collections.update', 'collections.delete',
        'stock_movements.view', 'stock_receipts.view', 'stock_receipts.create', 'stock_receipts.update', 'stocktakes.view',
        'stocktakes.create', 'stocktakes.update', 'returns.view', 'returns.create', 'segments.view',
        'mailings.view', 'mailings.create', 'mailings.update', 'delivery_zones.view', 'shipments.view',
        'shipments.create', 'pickup_points.view',
    ];

    public function up(): void
    {
        $roleId = $this->managerRoleId();

        if ($roleId === null) {
            return;
        }

        $held = DB::table('role_permissions')->where('role_id', $roleId)->pluck('permission')->all();
        $rest = array_values(array_diff($held, self::PERMISSIONS));

        if (array_diff($rest, self::PREVIOUS_DEFAULTS) !== [] || array_diff(self::PREVIOUS_DEFAULTS, $rest) !== []) {
            Log::warning('Stage 34: the «manager» role was changed by the owner, the new default rights were not granted.', [
                'rights' => self::PERMISSIONS,
            ]);

            return;
        }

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
