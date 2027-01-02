<?php

declare(strict_types=1);

use App\Filament\Pages\Settings\ManageGeneralSettings;
use App\Filament\Pages\SystemStatus;
use App\Filament\Resources\AuditLog\AuditLogResource;
use App\Filament\Resources\Exports\ExportResource;
use App\Filament\Resources\Imports\ImportResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Pages\PageResource;
use App\Filament\Resources\PriceRules\PriceRuleResource;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Users\RoleService;
use App\Settings\GeneralSettings;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;
use PHPUnit\Framework\ExpectationFailedException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Acceptance of stage 8.1: a custom «Контент-менеджер» role opens only its own sections (RB-05, RB-13).
 */
describe('custom role «Контент-менеджер»', function (): void {
    beforeEach(function (): void {
        $this->editor = staffWith([
            'dashboard.view',
            'products.view', 'products.create', 'products.update', 'products.delete',
            'categories.view', 'pages.view', 'pages.create', 'pages.update', 'pages.delete',
            'home.update', 'menu.view', 'menu.create', 'menu.update', 'menu.delete',
        ]);
        $this->actingAs($this->editor);
    });

    it('opens its own sections', function (string $url): void {
        $this->get($url)->assertOk();
    })->with([
        fn () => '/admin',
        fn () => ProductResource::getUrl('index'),
        fn () => PageResource::getUrl('index'),
    ]);

    it('gets 403 on every other section', function (string $url): void {
        $this->get($url)->assertForbidden();
    })->with([
        fn () => OrderResource::getUrl('index'),
        fn () => ImportResource::getUrl('index'),
        fn () => ExportResource::getUrl('index'),
        fn () => PriceRuleResource::getUrl('index'),
        fn () => UserResource::getUrl('index'),
        fn () => RoleResource::getUrl('index'),
        fn () => AuditLogResource::getUrl('index'),
        fn () => SystemStatus::getUrl(),
        fn () => ManageGeneralSettings::getUrl(),
    ]);

    it('has no menu items for the sections it cannot open', function (): void {
        $this->get('/admin')
            ->assertOk()
            ->assertSee(ProductResource::getPluralModelLabel())
            ->assertDontSee(__('admin_orders.plural'))
            ->assertDontSee(__('shop.navigation.settings'))
            // The group «Система» holds only «Справка» for them (HN-10, D-433).
            ->assertDontSee(__('system.title'))
            ->assertDontSee(__('roles.resource.plural'))
            ->assertDontSee(__('roles.audit.title'));
    });

    it('is checked in the Livewire action too, not only by hiding buttons', function (): void {
        $product = Product::factory()->create();

        // Bulk base price change needs prices.bulk: the action is hidden and refused.
        Livewire::test(ListProducts::class)
            ->assertActionHidden(TestAction::make('change_price')->table()->bulk());

        expect($this->editor->can('changePrices', Product::class))->toBeFalse()
            ->and($this->editor->can('bulk', Product::class))->toBeFalse()
            ->and($product->exists)->toBeTrue();
    });
});

describe('panel home without dashboard.view (RB-13)', function (): void {
    it('sends a role without the dashboard to its first section instead of a 403', function (): void {
        $user = staffWith(['orders.view', 'orders.export', 'exports.view', 'exports.create']);

        $response = $this->actingAs($user)->get('/admin');

        $response->assertRedirect();
        $target = $response->headers->get('Location');
        expect($target)->not->toBe(url('/admin'));

        $this->followingRedirects()->get('/admin')->assertOk();
        $this->get((string) $target)->assertOk();
    });

    it('keeps the dashboard for a role that has dashboard.view', function (): void {
        $this->actingAs(staffWith(['dashboard.view', 'orders.view']))->get('/admin')->assertOk();
    });

    it('answers 403 when the role has no accessible section at all', function (): void {
        $this->actingAs(staffWith([]))->get('/admin')->assertForbidden();
    });
});

describe('protected Livewire actions called directly (RB-13)', function (): void {
    it('refuses bulk actions of a user without the permission and leaves the data unchanged', function (): void {
        $viewer = staffWith(['dashboard.view', 'products.view']);
        $product = Product::factory()->create(['is_active' => true, 'base_price' => '100.00']);
        $this->actingAs($viewer);

        $table = Livewire::test(ListProducts::class);

        foreach ([
            ['deactivate', []],
            ['delete', []],
            ['change_price', ['operation' => 'increase_percent', 'value' => '10']],
        ] as [$action, $data]) {
            // Hidden for the role, and a direct call is refused (403 or "action not found"), never executed silently.
            $table->assertTableBulkActionHidden($action);

            $refused = false;

            try {
                $table->callTableBulkAction($action, [$product], $data);
            } catch (AuthorizationException|HttpException|ExpectationFailedException) {
                $refused = true;
            }

            expect($refused)->toBeTrue("Bulk action {$action} was not refused");
        }

        $fresh = Product::withTrashed()->findOrFail($product->id);

        expect($fresh->trashed())->toBeFalse()
            ->and($fresh->is_active)->toBeTrue()
            ->and($fresh->base_price)->toBe('100.00');
    });

    it('refuses the delete action of a role without products.delete on the edit page', function (): void {
        $viewer = staffWith(['dashboard.view', 'products.view', 'products.update']);
        $product = Product::factory()->create();
        $this->actingAs($viewer);

        $page = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->assertActionHidden('delete');
        $refused = false;

        try {
            $page->callAction('delete');
        } catch (AuthorizationException|HttpException|ExpectationFailedException) {
            $refused = true;
        }

        expect($refused)->toBeTrue();

        expect(Product::withTrashed()->findOrFail($product->id)->trashed())->toBeFalse();
    });

    it('lets the same bulk action through for a role that has the permission', function (): void {
        $manager = staffWith(['dashboard.view', 'products.view', 'products.bulk']);
        $product = Product::factory()->create(['is_active' => true]);
        $this->actingAs($manager);

        Livewire::test(ListProducts::class)
            ->assertTableBulkActionVisible('deactivate')
            ->callTableBulkAction('deactivate', [$product]);

        expect($product->fresh()->is_active)->toBeFalse();
    });
});

describe('immediate effect of role changes (RB-10, RB-13)', function (): void {
    it('revokes a section on the next request after the role is changed', function (): void {
        $admin = User::factory()->admin()->create();
        $user = staffWith(['dashboard.view', 'pages.view']);
        $role = Role::query()->findOrFail($user->role_id);

        $this->actingAs($user)->get(PageResource::getUrl('index'))->assertOk();

        app(RoleService::class)->update($role, [], ['dashboard.view'], $admin);

        $this->actingAs($user)->get(PageResource::getUrl('index'))->assertForbidden();
    });

    it('locks out a user deactivated while signed in', function (): void {
        $user = User::factory()->manager()->create();
        $this->actingAs($user)->get('/admin')->assertOk();

        $user->forceFill(['is_active' => false])->save();

        $this->actingAs($user->fresh())->get('/admin')->assertForbidden();
    });
});

describe('settings pages use their own permission keys', function (): void {
    it('is read-only with settings.general.view and writable with settings.general.update', function (): void {
        $viewer = staffWith(['dashboard.view', 'settings.general.view']);
        $this->actingAs($viewer);

        $this->get(ManageGeneralSettings::getUrl())->assertOk();

        Livewire::test(ManageGeneralSettings::class)->fillForm(['shop_name' => 'Взлом'])->call('save');
        expect(app(GeneralSettings::class)->shop_name)->not->toBe('Взлом');

        $writer = staffWith(['dashboard.view', 'settings.general.update']);
        $this->actingAs($writer);

        Livewire::test(ManageGeneralSettings::class)->fillForm(['shop_name' => 'Лавка'])->call('save')->assertHasNoFormErrors();
        expect(app(GeneralSettings::class)->shop_name)->toBe('Лавка');
    });

    it('declares the key from the translation key by default', function (): void {
        expect(ManageGeneralSettings::settingsPermission('update'))->toBe('settings.general.update');
    });
});
