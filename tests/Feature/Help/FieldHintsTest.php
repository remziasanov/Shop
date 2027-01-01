<?php

declare(strict_types=1);

use App\Models\User;
use App\Settings\ReengagementSettings;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Livewire\Livewire;

/**
 * HN-08 / NF-187: every function switch and every select, radio and toggle-buttons field of the settings pages has a
 * helper text. Fields inside hidden tabs, sections and repeater rows are walked from the schema definition too.
 */
const FIELD_HINT_EXCEPTIONS = [];

/** Fields with a non-obvious effect that HN-08 names explicitly; they need a hint whatever their type. */
const MANDATORY_HINTS = [
    'ManageSalesSettings.default_mode',
    'ManageSalesSettings.stock_tracking',
    'ManageSalesSettings.allow_backorder',
    'ManageGeneralSettings.shop_open',
    'ManagePricingSettings.rounding_step',
    'ManagePricingSettings.rounding_direction',
    'ManagePricingSettings.rounding_scope',
    'ManagePricingSettings.psychological_price',
    'ManageLegalSettings.cookie_mode',
    'ManageLegalSettings.cookie_journal_enabled',
    'ManageSeoSettings.product_title_template',
    'ManageSeoSettings.category_title_template',
    'ManageSeoSettings.head_code',
    'ManageSeoSettings.body_code',
];

/** @return list<class-string<SettingsPage>> */
function settingsFormPageClasses(): array
{
    return array_values(array_map(
        fn (string $file): string => 'App\\Filament\\Pages\\Settings\\'.basename($file, '.php'),
        glob(app_path('Filament/Pages/Settings/Manage*.php')),
    ));
}

/**
 * @param  array<int|string, mixed>  $components
 * @param  array<string, bool>  $fields  name => has a helper text
 */
function walkFields(array $components, string $prefix, array &$fields): void
{
    foreach ($components as $component) {
        if (! $component instanceof Component) {
            continue;
        }

        if ($component instanceof Field) {
            $name = $prefix.$component->getName();
            $below = $component->getChildSchema(Field::BELOW_CONTENT_SCHEMA_KEY);
            $hinted = false;

            foreach ($below?->getComponents(withHidden: true) ?? [] as $content) {
                $hinted = $hinted || ($content instanceof Text && filled($content->getContent()));
            }

            if (needsHint($component, $name) || $hinted) {
                // The same name in two places (repeater rows) needs the hint in every one of them.
                $fields[$name] = ($fields[$name] ?? true) && $hinted;
            }
        }

        // A repeater without rows has no item schemas, so its definition is walked instead.
        if ($component instanceof Repeater || $component instanceof Builder) {
            $row = Schema::make($component->getLivewire())
                ->parentComponent($component)
                ->components($component->getDefaultChildComponents());
            walkFields($row->getComponents(withActions: false, withHidden: true), $prefix.$component->getName().'.', $fields);

            continue;
        }

        foreach ($component->getChildSchemas(withHidden: true) as $key => $schema) {
            if ($key !== Field::BELOW_CONTENT_SCHEMA_KEY) {
                walkFields($schema->getComponents(withActions: false, withHidden: true), $prefix, $fields);
            }
        }
    }
}

function needsHint(Field $field, string $name): bool
{
    if ($field instanceof Select || $field instanceof Radio || $field instanceof ToggleButtons) {
        return true;
    }

    $last = substr($name, (int) strrpos('.'.$name, '.'));

    return $field instanceof Toggle && ($last === 'enabled' || str_ends_with($last, '_enabled'));
}

/** @return array<string, bool> «Page.field» => has a helper text */
function settingsFieldHints(): array
{
    $result = [];

    foreach (settingsFormPageClasses() as $page) {
        $fields = [];
        $form = Livewire::test($page)->instance()->getSchema('form');
        walkFields($form->getComponents(withActions: false, withHidden: true), '', $fields);

        foreach (MANDATORY_HINTS as $mandatory) {
            [$class, $field] = explode('.', $mandatory, 2);

            if ($class === class_basename($page) && ! array_key_exists($field, $fields)) {
                $component = $form->getFlatFields(withHidden: true)[$field] ?? null;
                $below = $component?->getChildSchema(Field::BELOW_CONTENT_SCHEMA_KEY)?->getComponents() ?? [];
                $fields[$field] = $below !== [];
            }
        }

        foreach ($fields as $name => $hinted) {
            $result[class_basename($page).'.'.$name] = $hinted;
        }
    }

    return $result;
}

beforeEach(function (): void {
    $this->actingAs(User::factory()->admin()->create());
});

it('has a helper text under every function switch and list of the settings pages (HN-08)', function (): void {
    $fields = settingsFieldHints();
    $missing = array_keys(array_filter($fields, fn (bool $hinted): bool => ! $hinted));

    expect(array_values(array_diff($missing, array_keys(FIELD_HINT_EXCEPTIONS))))->toBe([])
        // The walker sees fields of hidden tabs and repeater rows, not only what is on the screen.
        ->and($fields)->toHaveKeys(['ManageSalesSettings.delivery_methods.kind', 'ManageDeliverySettings.carriers_enabled', ...MANDATORY_HINTS]);
});

it('keeps the list of exceptions short and real (NF-187)', function (): void {
    $fields = settingsFieldHints();

    expect(FIELD_HINT_EXCEPTIONS)->toHaveCount(0);

    foreach (FIELD_HINT_EXCEPTIONS as $name => $reason) {
        expect($reason)->not->toBe('')->and($fields)->toHaveKey($name)->and($fields[$name])->toBeFalse();
    }
});

it('takes every hint of a settings page from the translations', function (): void {
    foreach (settingsFormPageClasses() as $page) {
        $html = Livewire::test($page)->html();

        expect($html)->not->toMatch('/\b[a-z_]+\.hints\.[a-z_.]+/');
    }
});

it('keeps a hint under the switches whose text depends on another setting (HN-08)', function (): void {
    $settings = app(ReengagementSettings::class);
    $settings->consent_enabled = true;
    $settings->save();

    $fields = settingsFieldHints();

    expect($fields['ManageReengagementSettings.abandoned_cart_enabled'])->toBeTrue()
        ->and($fields['ManageReengagementSettings.chains_enabled'])->toBeTrue();
});

it('says the same about the Mini App and the referral in the hints and in the function catalog', function (): void {
    expect(__('telegram.admin.hints.miniapp_enabled'))->toContain('токен бота')->not->toContain('подключённый бот')
        ->and(__('loyalty.settings.hints.referral_enabled'))->toContain(__('help_features.needs.phone_for_referral'));
});
