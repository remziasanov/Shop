<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stage 36 (CO-02): every existing company gets its owner row (one portable INSERT … SELECT).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('company_members')->insertUsing(
            ['customer_company_id', 'customer_id', 'role', 'status', 'sees_all_orders', 'notify_on_orders', 'joined_at', 'created_at', 'updated_at'],
            DB::table('customer_companies')
                ->whereNotNull('customer_id')
                ->select(['id', 'customer_id', DB::raw("'owner'"), DB::raw("'active'"), DB::raw('0'), DB::raw('0'), 'created_at', 'created_at', 'updated_at']),
        );
    }

    public function down(): void
    {
        // The rows go away with the table of the previous migration.
    }
};
