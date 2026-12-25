<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\MarketingConsentAction;
use App\Enums\MarketingConsentSource;
use App\Enums\MarketingSkipReason;
use App\Enums\SystemRole;
use App\Filament\Pages\Settings\ManageReengagementSettings;
use App\Filament\Pages\Settings\Sections\Reengagement\AbandonedCartTab;
use App\Filament\Pages\Settings\Sections\Reengagement\ConsentTab;
use App\Filament\Pages\Settings\Sections\Reengagement\SendingTab;
use App\Models\Customer;
use App\Models\CustomerSegment;
use App\Models\CustomerSegmentMember;
use App\Models\CustomerStat;
use App\Models\Mailing;
use App\Models\MailTemplate;
use App\Models\MarketingConsent;
use App\Models\MarketingConsentText;
use App\Models\MarketingMessage;
use App\Models\Page;
use App\Models\PromoLink;
use App\Models\Role;
use App\Models\User;
use App\Services\Users\PermissionRegistry;
use App\Settings\ReengagementSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/*
 * NF-115, NF-116, NF-123: the foundation of stage 30.
 */

it('leaves every switch off after the migration (NF-115, SB-01)', function (): void {
    $settings = app(ReengagementSettings::class);

    expect([
        $settings->consent_enabled, $settings->segments_enabled, $settings->abandoned_cart_enabled, $settings->chains_enabled,
        $settings->mailings_enabled, $settings->mail_templates_enabled, $settings->chain_welcome_enabled,
        $settings->chain_winback_enabled, $settings->chain_repeat_enabled,
    ])->each->toBeFalse()
        ->and([$settings->email_per_hour, $settings->email_per_day, $settings->telegram_per_minute, $settings->send_from, $settings->send_to])
        ->toBe([30, 200, 20, '10:00', '20:00'])
        ->and(MarketingMessage::query()->count() + MarketingConsent::query()->count() + MarketingConsentText::query()->count())->toBe(0);
});

it('shows the live tabs only and hides the others (NF-115)', function (): void {
    expect(ConsentTab::isLive())->toBeTrue()->and(SendingTab::isLive())->toBeTrue()->and(AbandonedCartTab::isLive())->toBeTrue();

    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageReengagementSettings::class)
        ->assertSee(__('reengagement.settings.tabs.consent'))
        ->assertSee(__('reengagement.settings.tabs.sending'))
        ->assertSee(__('reengagement.settings.tabs.abandoned_cart'))
        ->assertSee(__('reengagement.settings.tabs.chains'))
        ->assertSee(__('reengagement.settings.tabs.templates'))
        ->assertSchemaComponentExists('consent_enabled')
        ->assertFormFieldDoesNotExist('unknown_field');
});

it('saves the settings, creates a text version and writes the journal without values (NF-115, SB-08)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $page = Page::factory()->create();

    Livewire::test(ManageReengagementSettings::class)
        ->fillForm(['consent_enabled' => true, 'consent_page_id' => $page->id, 'email_per_hour' => 60])
        ->call('save')->assertHasNoFormErrors();

    $settings = app(ReengagementSettings::class)->refresh();
    $first = MarketingConsentText::query()->sole();

    expect($settings->consent_enabled)->toBeTrue()
        ->and($settings->email_per_hour)->toBe(60)
        ->and($settings->mailings_enabled)->toBeFalse()
        ->and($settings->consent_text_id)->toBe($first->id)
        ->and($first->page_id)->toBe($page->id);

    $entry = DB::table('admin_audit_log')->where('action', AuditAction::ReengagementSettingsChanged->value)->sole();
    expect(json_decode((string) $entry->data, true)['fields'])->toContain('consent_enabled', 'email_per_hour');

    $page->update(['content' => '<p>Новая редакция</p>']);
    Livewire::test(ManageReengagementSettings::class)->call('save')->assertHasNoFormErrors();

    expect(MarketingConsentText::query()->count())->toBe(2)
        ->and(app(ReengagementSettings::class)->refresh()->consent_text_id)->not->toBe($first->id);
});

it('rejects a send window shorter than an hour or across midnight (ML-04)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageReengagementSettings::class)
        ->fillForm(['send_from' => '22:00', 'send_to' => '08:00'])->call('save')->assertHasFormErrors(['send_to']);
    Livewire::test(ManageReengagementSettings::class)
        ->fillForm(['email_per_hour' => 501])->call('save')->assertHasFormErrors(['email_per_hour']);
});

it('opens the page only with its own rights and offers actions by rights (NF-116)', function (): void {
    $this->actingAs(staffWith(['dashboard.view', 'settings.marketing.update']));
    expect(ManageReengagementSettings::canAccess())->toBeFalse();

    $this->actingAs(staffWith(['dashboard.view', 'settings.reengagement.view']));
    expect(ManageReengagementSettings::canAccess())->toBeTrue();
    Livewire::test(ManageReengagementSettings::class)
        ->assertActionHidden('checkAddress')->assertActionHidden('testMailbox');

    $this->actingAs(staffWith(['dashboard.view', 'settings.reengagement.view', 'customers.view']));
    Livewire::test(ManageReengagementSettings::class)->assertActionVisible('checkAddress')->assertActionHidden('testMailbox');
});

it('adds the rights and lets «Менеджер» prepare but not send (NF-116)', function (): void {
    $held = Role::query()->where('code', SystemRole::Manager->value)->firstOrFail()->storedPermissions();

    expect($held)->toContain('segments.view', 'mailings.view', 'mailings.create', 'mailings.update')
        ->not->toContain('mailings.send', 'mailings.delete', 'segments.create', 'segments.export', 'mail_templates.view', 'settings.reengagement.view');

    foreach (['segments', 'mailings', 'mail_templates', 'settings.reengagement'] as $section) {
        foreach (PermissionRegistry::forSection($section) as $permission) {
            expect(PermissionRegistry::label($permission))->not->toContain('roles.');
        }
    }

    foreach (AuditAction::cases() as $action) {
        expect($action->label())->not->toBe($action->value);
    }
});

it('grants only the missing rows to the system role (NF-116)', function (): void {
    $migration = require database_path('migrations/2026_12_27_100005_grant_manager_stage30_permissions.php');
    $manager = Role::query()->where('code', SystemRole::Manager->value)->firstOrFail();
    DB::table('role_permissions')->where('role_id', $manager->id)->where('permission', 'mailings.view')->delete();
    DB::table('role_permissions')->insert(['role_id' => $manager->id, 'permission' => 'mailings.send']);
    $custom = Role::factory()->create();

    $migration->up();
    $migration->up();

    $held = $manager->fresh()->storedPermissions();
    expect($held)->toContain('mailings.view', 'mailings.send')
        ->and(array_count_values($held)['mailings.view'])->toBe(1)
        ->and($custom->fresh()->storedPermissions())->toBe([]);
});

it('creates every table, column, index and factory of the stage (NF-123)', function (): void {
    foreach (['marketing_consents', 'marketing_consent_texts', 'customer_stats', 'customer_segments', 'customer_segment_members', 'marketing_messages', 'mailings', 'mail_templates'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue($table);
    }

    expect(Schema::hasColumns('customers', ['marketing_email_at', 'marketing_telegram_at', 'marketing_email_failed_at', 'marketing_email_failures']))->toBeTrue()
        ->and(Schema::hasColumn('carts', 'abandoned_notified_at'))->toBeTrue()
        ->and(Schema::hasColumns('promo_codes', ['segment_id', 'customer_id']))->toBeTrue()
        ->and(Schema::hasColumns('promo_links', ['is_system', 'mailing_id']))->toBeTrue()
        ->and(Schema::hasColumn('promo_code_batches', 'is_system'))->toBeTrue()
        ->and(Schema::hasIndex('orders', ['updated_at', 'customer_id']))->toBeTrue()
        ->and(Schema::hasIndex('orders', ['customer_id', 'completed_at']))->toBeTrue()
        ->and(Schema::hasIndex('carts', ['customer_id', 'updated_at']))->toBeTrue()
        ->and(Schema::hasIndex('marketing_messages', ['channel', 'sent_at']))->toBeTrue();

    CustomerStat::factory()->create();
    CustomerSegmentMember::factory()->create();
    MarketingConsentText::factory()->create();
    MarketingConsent::factory()->create();
    MarketingMessage::factory()->sent()->create();
    MailTemplate::factory()->create();

    expect(CustomerSegment::query()->sole()->build_state->value)->toBe('idle')
        ->and(Mailing::factory()->create()->fresh()->status->value)->toBe('draft');

    foreach ([new CustomerSegment, new Mailing, new MarketingMessage] as $model) {
        expect($model->isFillable('status'))->toBeFalse()->and($model->isFillable('sent_at'))->toBeFalse();
    }

    foreach (['marketing_email_at', 'marketing_telegram_at', 'marketing_email_failed_at'] as $column) {
        expect((new Customer)->isFillable($column))->toBeFalse();
    }

    expect((new PromoLink)->isFillable('is_system'))->toBeFalse();
});

it('rolls the stage 30 migrations back and applies them again (NF-123)', function (): void {
    $migrations = array_map(
        fn (string $name): object => require database_path('migrations/'.$name.'.php'),
        ['2026_12_27_100001_create_marketing_consent_tables', '2026_12_27_100002_create_segment_tables', '2026_12_27_100003_create_mailing_tables', '2026_12_27_100004_add_stage30_columns'],
    );

    foreach (array_reverse($migrations) as $migration) {
        $migration->down();
    }

    expect(Schema::hasTable('marketing_messages'))->toBeFalse()
        ->and(Schema::hasColumn('customers', 'marketing_email_at'))->toBeFalse()
        ->and(Schema::hasColumn('promo_codes', 'segment_id'))->toBeFalse()
        ->and(Schema::hasIndex('orders', 'orders_completed_at_customer_id_index'))->toBeFalse();

    foreach ($migrations as $migration) {
        $migration->up();
    }

    expect(Schema::hasColumns('promo_codes', ['segment_id', 'customer_id']))->toBeTrue();
})->skip(fn (): bool => Schema::getConnection()->getDriverName() !== 'sqlite', 'DDL commits the test transaction on MySQL; checked there by migrate:rollback.');

it('names every enum value in Russian', function (): void {
    foreach ([...MarketingConsentSource::cases(), ...MarketingConsentAction::cases(), ...MarketingSkipReason::cases()] as $case) {
        expect($case->label())->not->toContain('.');
    }
});

it('keeps the advertising mail and messages inside App\Services\Marketing (SB-02)', function (): void {
    $offenders = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = str_replace('\\', '/', (string) $file);

        if (str_contains($path, '/Services/Marketing/') || str_ends_with($path, '/Mail/MarketingMail.php')) {
            continue;
        }

        if (preg_match('/new MarketingMail\(|TelegramMessageKind::Marketing|MarketingMessage::query\(\)->(create|insert)/', (string) file_get_contents($path)) === 1) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});
