<?php

declare(strict_types=1);

use App\Enums\SystemRole;
use App\Models\Customer;
use App\Models\DocumentSequence;
use App\Models\GiftCertificate;
use App\Models\GiftCertificateBatch;
use App\Models\GiftCertificateTransaction;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyLot;
use App\Models\LoyaltyReferral;
use App\Models\LoyaltyTransaction;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use App\Services\Users\PermissionRegistry;
use App\Services\Users\PermissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Finder\Finder;

/** NF-149, NF-155: the schema of the whole stage, the factories, the rights of the Manager and the rollback. */
function stage34Migration(): object
{
    return require base_path('database/migrations/2026_12_30_100005_grant_manager_stage34_permissions.php');
}

it('creates every table and column of the stage and a factory for every model (NF-155)', function (): void {
    foreach (['gift_certificates', 'gift_certificate_transactions', 'gift_certificate_batches', 'loyalty_accounts', 'loyalty_lots', 'loyalty_transactions', 'loyalty_referrals'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue($table);
    }

    expect(Schema::hasColumns('orders', ['gift_certificate_id', 'certificate_amount', 'points_discount', 'points_held', 'points_accrued', 'points_accrued_at']))->toBeTrue()
        ->and(Schema::hasColumns('order_items', ['points_discount']))->toBeTrue()
        ->and(Schema::hasColumns('order_returns', ['certificate_refund', 'points_restored', 'points_revoked']))->toBeTrue()
        ->and(Schema::hasColumns('carts', ['gift_certificate_id', 'points_to_spend']))->toBeTrue()
        ->and(Schema::hasColumns('customers', ['referral_code', 'loyalty_notices']))->toBeTrue()
        ->and(Schema::hasColumns('customer_groups', ['loyalty_multiplier']))->toBeTrue()
        ->and(Schema::hasColumns('report_daily_sales', ['certificate_total', 'points_total']))->toBeTrue()
        ->and(DocumentSequence::query()->where('type', 'gift_certificate')->exists())->toBeTrue();

    foreach ([GiftCertificate::class, GiftCertificateTransaction::class, GiftCertificateBatch::class, LoyaltyAccount::class, LoyaltyLot::class, LoyaltyTransaction::class, LoyaltyReferral::class] as $model) {
        $model::factory()->create();
        expect($model::query()->count())->toBeGreaterThan(0, $model);
    }

    // Existing rows take the defaults.
    $order = Order::factory()->create()->fresh();
    expect([$order->certificate_amount, $order->points_discount, $order->points_held])->toBe(['0.00', '0.00', 0])
        ->and(Customer::factory()->create()->fresh()->loyalty_notices)->toBeTrue()
        ->and($order->isFillable('certificate_amount'))->toBeFalse()->and($order->isFillable('gift_certificate_id'))->toBeFalse()
        ->and((new GiftCertificate)->isFillable('balance'))->toBeFalse()->and((new GiftCertificate)->isFillable('status'))->toBeFalse();
});

it('rolls the stage back and forward (NF-155)', function (): void {
    $this->artisan('migrate:rollback', ['--step' => migrationStepsFrom('2026_12_30_100001'), '--force' => true])->assertSuccessful();

    expect(Schema::hasTable('gift_certificates'))->toBeFalse()->and(Schema::hasTable('loyalty_referrals'))->toBeFalse()
        ->and(Schema::hasColumn('orders', 'certificate_amount'))->toBeFalse()->and(Schema::hasColumn('carts', 'gift_certificate_id'))->toBeFalse()
        ->and(Schema::hasColumn('customers', 'referral_code'))->toBeFalse()->and(DB::table('settings')->where('group', 'loyalty')->count())->toBe(0);

    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    expect(Schema::hasTable('gift_certificates'))->toBeTrue()->and(Schema::hasColumn('orders', 'gift_certificate_id'))->toBeTrue()
        ->and(DB::table('settings')->where('group', 'loyalty')->count())->toBeGreaterThan(30);
});

it('gives the Manager four rights and nothing that creates liabilities (NF-149, D-355)', function (): void {
    $manager = User::factory()->manager()->create();
    $rights = Role::query()->where('code', SystemRole::Manager->value)->firstOrFail()->storedPermissions();

    expect($rights)->toEqualCanonicalizing(PermissionRegistry::managerDefaults())
        ->and(array_values(array_filter($rights, fn (string $right): bool => str_starts_with($right, 'gift_certificates.') || str_contains($right, 'loyalty'))))
        ->toEqualCanonicalizing(['gift_certificates.view', 'gift_certificates.redeem', 'loyalty.view', 'loyalty.spend']);

    foreach (['gift_certificates.create', 'gift_certificates.adjust', 'gift_certificates.reveal', 'loyalty.adjust', 'settings.loyalty.view'] as $right) {
        expect(app(PermissionService::class)->allows($manager, $right))->toBeFalse($right);
    }
});

it('leaves a Manager role the owner has changed alone (NF-149)', function (): void {
    $id = roleId(SystemRole::Manager);
    stage34Migration()->down();
    DB::table('role_permissions')->where('role_id', $id)->where('permission', 'orders.export')->delete();

    stage34Migration()->up();
    expect(DB::table('role_permissions')->where('role_id', $id)->where('permission', 'gift_certificates.view')->exists())->toBeFalse();

    DB::table('role_permissions')->insert(['role_id' => $id, 'permission' => 'orders.export']);
    stage34Migration()->up();
    expect(DB::table('role_permissions')->where('role_id', $id)->where('permission', 'gift_certificates.view')->exists())->toBeTrue();
});

/**
 * Ways PHP code could write the balance of a certificate, in a file that works with certificates at all.
 */
function certificateBalanceWrite(string $source): bool
{
    if (preg_match('/GiftCertificate|gift_certificates/', $source) !== 1) {
        return false;
    }

    foreach ([
        '/->balance\s*(=(?!=)|\+=|-=)/',
        '/\[\s*[\'"]balance[\'"]\s*\]\s*=(?!=)/',
        '/\b(forceFill|fill|update|insert|insertOrIgnore|upsert|create|forceCreate|updateOrCreate|updateOrInsert)\s*\(([^;]|;(?=[^\n]))*?[\'"]balance[\'"]\s*=>/',
        '/\b(increment|decrement|setAttribute)\s*\(\s*[\'"]balance[\'"]/',
    ] as $pattern) {
        if (preg_match($pattern, $source) === 1) {
            return true;
        }
    }

    return false;
}

it('writes balances only through the certificate services (NF-153)', function (): void {
    foreach ([
        '$c = GiftCertificate::find(1); $c->balance = "0";',
        '$certificate = new GiftCertificate; $certificate->forceFill(["balance" => 1])->save();',
        "DB::table('gift_certificates')->where('id', 1)->update(['status' => 'used', 'balance' => 0]);",
        "GiftCertificate::query()->whereKey(1)->increment('balance', 100);",
    ] as $sample) {
        expect(certificateBalanceWrite($sample))->toBeTrue($sample);
    }

    $allowed = ['CertificateLedger.php', 'CertificateIssuing.php'];

    foreach (Finder::create()->files()->name('*.php')->in(app_path()) as $file) {
        if (in_array($file->getFilename(), $allowed, true)) {
            continue;
        }

        expect(certificateBalanceWrite($file->getContents()))->toBeFalse($file->getRelativePathname())
            // The journal has one writer too.
            ->and(preg_match('/GiftCertificateTransaction::(query\(\)->)?(create|insert|update|upsert|delete)/', $file->getContents()))->toBe(0, $file->getRelativePathname());
    }
});
