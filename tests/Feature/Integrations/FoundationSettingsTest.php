<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\ContractPriceMode;
use App\Enums\SystemRole;
use App\Filament\Pages\Settings\ManageB2bSettings;
use App\Filament\Pages\Settings\ManageIntegrationSettings;
use App\Models\AdminAuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Services\B2b\B2bSettingsWriter;
use App\Services\Integrations\IntegrationSettingsWriter;
use App\Services\Settings\Stage36Functions;
use App\Services\Users\PermissionRegistry;
use App\Services\Users\PermissionService;
use App\Services\Users\StaffTwoFactor;
use App\Settings\B2bSettings;
use App\Settings\IntegrationSettings;
use App\Settings\OrderDeskSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

const STAGE36_PERMISSIONS = [
    'settings.integrations.view', 'settings.integrations.update', 'settings.b2b.view', 'settings.b2b.update',
    'webhooks.view', 'webhooks.manage', 'api_tokens.view', 'api_tokens.manage', 'exchange.view', 'exchange.manage',
    'automation_rules.view', 'automation_rules.manage', 'tags.manage', 'price_lists.view', 'price_lists.manage', 'price_lists.assign',
    'companies.view', 'companies.update', 'credit.view', 'credit.manage', 'credit.override',
];

it('has every function switched off and the recommended defaults after an update (NF-173, TZ 46.10)', function (): void {
    $integrations = app(IntegrationSettings::class)->toArray();
    $b2b = app(B2bSettings::class)->toArray();

    foreach ([...IntegrationSettingsWriter::SWITCHES, ...B2bSettingsWriter::SWITCHES] as $switch) {
        expect($integrations[$switch] ?? $b2b[$switch])->toBeFalse($switch);
    }

    foreach (['webhooks_seen', 'api_seen', 'exchange_seen', 'automation_seen', 'integrations_policy_ack', 'exchange_orders_contacts'] as $name) {
        expect($integrations[$name])->toBeFalse($name);
    }

    expect($b2b['companies_seen'])->toBeFalse()->and($b2b['quick_order_seen'])->toBeFalse();

    expect(collect($integrations)->only([
        'webhook_disable_after_hours', 'webhook_journal_days', 'api_token_days', 'api_rate_per_minute', 'api_max_price_change_percent', 'api_journal_days',
        'exchange_max_mb', 'exchange_max_unpacked_mb', 'exchange_max_rows', 'exchange_max_error_percent', 'exchange_max_zero_percent', 'exchange_max_price_change_percent',
        'exchange_orders_types', 'exchange_orders_keep', 'exchange_notify_after', 'exchange_journal_days', 'automation_hourly_cap', 'automation_journal_days',
    ])->all())->toEqual([
        'webhook_disable_after_hours' => 36, 'webhook_journal_days' => 30, 'api_token_days' => 365, 'api_rate_per_minute' => 60, 'api_max_price_change_percent' => 0, 'api_journal_days' => 30,
        'exchange_max_mb' => 20, 'exchange_max_unpacked_mb' => 200, 'exchange_max_rows' => 50000, 'exchange_max_error_percent' => 10, 'exchange_max_zero_percent' => 50, 'exchange_max_price_change_percent' => 50,
        'exchange_orders_types' => ['order'], 'exchange_orders_keep' => 10, 'exchange_notify_after' => 3, 'exchange_journal_days' => 90, 'automation_hourly_cap' => 200, 'automation_journal_days' => 30,
    ]);

    $settings = app(IntegrationSettings::class);
    expect($settings->api_journal->value)->toBe('writes')
        ->and($settings->api_ip_mode->value)->toBe('full')
        ->and($settings->exchange_orders_format->value)->toBe('xlsx')
        ->and($settings->exchange_orders_bundles->value)->toBe('bundle')
        ->and($settings->exchange_orders_document_total->value)->toBe('net_of_certificate')
        ->and($settings->exchange_orders_api_cursor)->toBeNull()
        ->and($settings->exchange_orders_api_read_at)->toBeNull()
        ->and($settings->exchange_orders_schedule->value)->toBe('off')
        ->and($settings->exchange_orders_statuses)->not->toContain('new', 'cancelled')->toContain('confirmed', 'completed');

    expect(collect($b2b)->only(['contract_expiry_notice_days', 'companies_per_customer', 'company_members_max', 'company_invites_need_approval', 'company_invites_per_day',
        'credit_block_overdue', 'credit_reminders', 'credit_remind_before_days', 'credit_staff_digest', 'quick_order_groups', 'quick_order_guests', 'quick_order_in_header',
        'quick_order_max_lines', 'quick_order_file_rows', 'quick_order_cart_lines', 'company_order_limit_manual'])->all())->toEqual([
            'contract_expiry_notice_days' => 14, 'companies_per_customer' => 5, 'company_members_max' => 20, 'company_invites_need_approval' => false, 'company_invites_per_day' => 100,
            'credit_block_overdue' => true, 'credit_reminders' => false, 'credit_remind_before_days' => 3, 'credit_staff_digest' => false, 'quick_order_groups' => [], 'quick_order_guests' => false, 'quick_order_in_header' => false,
            'quick_order_max_lines' => 200, 'quick_order_file_rows' => 500, 'quick_order_cart_lines' => 200, 'company_order_limit_manual' => false,
        ]);
    expect(app(B2bSettings::class)->contract_price_mode)->toBe(ContractPriceMode::Fixed)
        ->and(app(B2bSettings::class)->company_group_source->value)->toBe('owner')
        ->and(app(B2bSettings::class)->company_points->value)->toBe('buyer')
        ->and(app(B2bSettings::class)->credit_due_from->value)->toBe('completed');
});

it('grants the stage rights to nobody, the Manager included (NF-174)', function (): void {
    expect(PermissionRegistry::all())->toContain(...STAGE36_PERMISSIONS)
        ->and(array_intersect(STAGE36_PERMISSIONS, PermissionRegistry::managerDefaults()))->toBe([])
        ->and(DB::table('role_permissions')->whereIn('permission', STAGE36_PERMISSIONS)->count())->toBe(0);

    $manager = User::factory()->create(['role_id' => roleId(SystemRole::Manager)]);

    foreach (STAGE36_PERMISSIONS as $permission) {
        expect(app(PermissionService::class)->allows($manager, $permission))->toBeFalse($permission)
            ->and(PermissionRegistry::label($permission))->not->toContain('roles.');
    }

    expect(Role::query()->where('code', SystemRole::Admin->value)->exists())->toBeTrue();
});

it('marks the sensitive rights and counts the outward ones as admin level (NF-174, TF-06)', function (): void {
    $sensitive = ['settings.integrations.update', 'settings.b2b.view', 'webhooks.view', 'webhooks.manage', 'api_tokens.view', 'api_tokens.manage', 'exchange.manage', 'credit.manage', 'credit.override'];

    foreach ($sensitive as $permission) {
        expect(PermissionRegistry::isSensitive($permission))->toBeTrue($permission);
    }

    foreach (['exchange.view', 'credit.view', 'tags.manage', 'price_lists.manage', 'companies.update', 'automation_rules.manage'] as $permission) {
        expect(PermissionRegistry::isSensitive($permission))->toBeFalse($permission);
    }

    expect(StaffTwoFactor::isAdminLevelPermission('api_tokens.manage'))->toBeTrue()
        ->and(StaffTwoFactor::isAdminLevelPermission('webhooks.manage'))->toBeTrue()
        ->and(StaffTwoFactor::isAdminLevelPermission('webhooks.view'))->toBeFalse()
        ->and(StaffTwoFactor::isAdminLevelPermission('api_tokens.view'))->toBeFalse();
});

it('keeps every switch of an unmerged part disabled with an explanation; the merged ones are open (NF-173)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    // Every switch of the integrations is open since stage 36 part 4.
    $integrations = Livewire::test(ManageIntegrationSettings::class)->assertDontSee('Пока недоступно');
    foreach (IntegrationSettingsWriter::SWITCHES as $switch) {
        $integrations->assertFormFieldIsEnabled($switch);
    }

    // Stage 36 parts 5a…5c opened every switch of «B2B».
    $b2b = Livewire::test(ManageB2bSettings::class)->assertDontSee('Пока недоступно');

    foreach (B2bSettingsWriter::SWITCHES as $switch) {
        $b2b->assertFormFieldIsEnabled($switch);
    }
});

it('saves the other settings, journals them and refuses a switch of an unmerged part even from a forged request', function (): void {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    Livewire::test(ManageIntegrationSettings::class)->fillForm(['webhook_journal_days' => 60])->call('save')->assertHasNoFormErrors();
    Livewire::test(ManageB2bSettings::class)->fillForm(['companies_per_customer' => 3, 'contract_price_mode' => 'best'])->call('save')->assertHasNoFormErrors();
    app()->forgetInstance(IntegrationSettings::class);
    app()->forgetInstance(B2bSettings::class);

    expect(app(IntegrationSettings::class)->webhook_journal_days)->toBe(60)
        ->and(app(IntegrationSettings::class)->webhooks_enabled)->toBeFalse()
        ->and(app(B2bSettings::class)->companies_per_customer)->toBe(3)
        ->and(app(B2bSettings::class)->contract_price_mode)->toBe(ContractPriceMode::Best)
        ->and(AdminAuditEntry::query()->pluck('action')->all())->toContain(AuditAction::IntegrationSettingsChanged->value, AuditAction::B2bSettingsChanged->value);

    // A part that is not merged stays closed even to a forged request.
    app(Stage36Functions::class)->makeAvailable([]);
    expect(fn () => app(B2bSettingsWriter::class)->save($admin, ['quick_order_enabled' => true]))->toThrow(ValidationException::class)
        ->and(fn () => app(IntegrationSettingsWriter::class)->save($admin, ['webhook_journal_days' => 0]))->toThrow(ValidationException::class)
        ->and(fn () => app(IntegrationSettingsWriter::class)->save($admin, ['api_token_days' => 31]))->toThrow(ValidationException::class)
        ->and(fn () => app(IntegrationSettingsWriter::class)->save($admin, ['exchange_orders_statuses' => ['nope']]))->toThrow(ValidationException::class)
        ->and(fn () => app(IntegrationSettingsWriter::class)->save($admin, ['exchange_orders_contacts' => true]))->toThrow(ValidationException::class);
});

it('marks a function as seen when it is first switched on and never takes the mark back (NF-173)', function (): void {
    $admin = User::factory()->admin()->create();
    app(Stage36Functions::class)->makeAvailable(['webhooks_enabled', 'credit_enabled']);
    $writer = app(IntegrationSettingsWriter::class);

    $writer->save($admin, ['webhooks_enabled' => true]);
    $writer->save($admin, ['webhooks_enabled' => false]);

    expect(app(IntegrationSettings::class)->webhooks_seen)->toBeTrue()
        ->and(app(IntegrationSettings::class)->api_seen)->toBeFalse();

    // CR-01: deferred payment needs the payment marks.
    expect(fn () => app(B2bSettingsWriter::class)->save($admin, ['credit_enabled' => true]))->toThrow(ValidationException::class);

    $desk = app(OrderDeskSettings::class);
    $desk->payments_enabled = true;
    $desk->save();
    app(B2bSettingsWriter::class)->save($admin, ['credit_enabled' => true]);

    expect(app(B2bSettings::class)->credit_enabled)->toBeTrue();
});

it('opens and saves the pages only with their rights (NF-174)', function (): void {
    $viewer = staffWith(['settings.integrations.view']);
    $this->actingAs($viewer);

    expect(ManageIntegrationSettings::canAccess())->toBeTrue()
        ->and(ManageB2bSettings::canAccess())->toBeFalse()
        ->and(Livewire::test(ManageIntegrationSettings::class)->instance()->canEdit())->toBeFalse()
        ->and(fn () => app(IntegrationSettingsWriter::class)->save($viewer, ['webhook_journal_days' => 5]))->toThrow(AuthorizationException::class);
});
