<?php

declare(strict_types=1);

use App\Filament\Pages\Settings\ManageHelpSettings;
use App\Models\AdminAuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Services\Users\PermissionRegistry;
use App\Settings\HelpSettings;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

function helpRole(array $permissions): User
{
    $role = Role::query()->create(['code' => 'help_'.count($permissions), 'name' => 'Роль '.count($permissions)]);

    foreach ($permissions as $permission) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => $permission]);
    }

    return User::factory()->create(['role_id' => $role->id]);
}

it('is not given to the manager (HN-01)', function (): void {
    expect(PermissionRegistry::exists('settings.help.view'))->toBeTrue()
        ->and(PermissionRegistry::managerDefaults())->not->toContain('settings.help.view', 'settings.help.update');

    actingAs(User::factory()->manager()->create());

    $this->get(ManageHelpSettings::getUrl())->assertForbidden();
});

it('saves the two switches and writes the journal', function (): void {
    actingAs(User::factory()->admin()->create());

    Livewire::test(ManageHelpSettings::class)
        ->assertSee('Подсказки на страницах настроек')
        ->assertSee('Чек-лист «Запуск магазина»')
        ->assertSee('Справка')
        ->fillForm(['hints_enabled' => false, 'checklist_enabled' => false, 'center_enabled' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    app()->forgetInstance(HelpSettings::class);
    expect(app(HelpSettings::class)->hints_enabled)->toBeFalse()
        ->and(app(HelpSettings::class)->checklist_enabled)->toBeFalse()
        ->and(app(HelpSettings::class)->center_enabled)->toBeFalse()
        ->and(AdminAuditEntry::query()->where('action', 'help.settings_changed')->count())->toBe(1);
});

it('keeps the marks when the checklist is switched off', function (): void {
    actingAs(User::factory()->admin()->create());
    $help = app(HelpSettings::class);
    $help->checklist_checked = ['delivery_methods'];
    $help->save();

    Livewire::test(ManageHelpSettings::class)->fillForm(['checklist_enabled' => false])->call('save');

    app()->forgetInstance(HelpSettings::class);
    expect(app(HelpSettings::class)->checklist_checked)->toBe(['delivery_methods']);
});

it('shows the ticked steps and removes every mark', function (): void {
    actingAs(User::factory()->admin()->create());
    $help = app(HelpSettings::class);
    $help->checklist_checked = ['delivery_methods'];
    $help->save();

    Livewire::test(ManageHelpSettings::class)
        ->assertSee('Проверьте способы получения')
        ->assertDontSee('Показать чек-лист снова')
        ->callAction(TestAction::make('uncheckAll')->schemaComponent('checklistActions'))
        ->assertSee('Вручную ничего не отмечено');

    expect(app(HelpSettings::class)->checklist_checked)->toBe([]);
});

it('brings a hidden checklist back', function (): void {
    actingAs(User::factory()->admin()->create());
    $help = app(HelpSettings::class);
    $help->checklist_hidden = true;
    $help->save();

    Livewire::test(ManageHelpSettings::class)
        ->assertSee('Чек-лист скрыт')
        ->callAction(TestAction::make('showChecklist')->schemaComponent('checklistActions'));

    expect(app(HelpSettings::class)->checklist_hidden)->toBeFalse();
});

it('is read only with the view right', function (): void {
    actingAs(helpRole(['settings.help.view']));
    $help = app(HelpSettings::class);
    $help->checklist_hidden = true;
    $help->save();

    Livewire::test(ManageHelpSettings::class)
        ->assertOk()
        ->assertDontSee('Показать чек-лист снова')
        ->fillForm(['hints_enabled' => false])
        ->call('save');

    app()->forgetInstance(HelpSettings::class);
    expect(app(HelpSettings::class)->hints_enabled)->toBeTrue();
});
