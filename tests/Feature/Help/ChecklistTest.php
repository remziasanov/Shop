<?php

declare(strict_types=1);

use App\Enums\CheckStatus;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Settings\ManageNotificationSettings;
use App\Filament\Pages\SystemStatus;
use App\Filament\Widgets\SetupChecklistWidget;
use App\Models\AdminAuditEntry;
use App\Models\Page;
use App\Models\Role;
use App\Models\User;
use App\Services\Content\DefaultPageTemplates;
use App\Services\Help\SetupChecklist;
use App\Services\System\EnvironmentChecker;
use App\Services\System\Heartbeat;
use App\Services\Users\PermissionRegistry;
use App\Settings\GeneralSettings;
use App\Settings\HelpSettings;
use App\Settings\NotificationSettings;
use App\Settings\TelegramSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

require_once __DIR__.'/../../Support/help.php';
require_once __DIR__.'/../../Support/sales.php';
require_once __DIR__.'/../../Support/delivery.php';

beforeEach(function (): void {
    Cache::flush();
    @unlink(app(Heartbeat::class)->path());
});

afterEach(fn () => @unlink(app(Heartbeat::class)->path()));

function checklistAdmin(): User
{
    return User::factory()->admin()->create();
}

function checklistKeys(User $user): array
{
    return array_map(fn ($step): string => $step->key, app(SetupChecklist::class)->visibleSteps($user));
}

function checklistDone(string $key, User $user): bool
{
    foreach (app(SetupChecklist::class)->state($user)?->steps ?? [] as $row) {
        if ($row['step']->key === $key) {
            return $row['done'];
        }
    }

    throw new RuntimeException('Step not shown: '.$key);
}

it('lists eleven steps with order notifications first, and shows them to an administrator', function (): void {
    actingAs($admin = checklistAdmin());

    expect(checklistKeys($admin))->toHaveCount(11)
        ->and(checklistKeys($admin)[0])->toBe('order_notifications');

    $this->get(Dashboard::getUrl())->assertOk()
        ->assertSee('Запуск магазина — выполнено')
        ->assertSee('Укажите, куда присылать уведомления о заказах')
        ->assertSee(ManageNotificationSettings::getUrl())
        ->assertSee('Не выполнено');
});

it('gives every step texts, existing rights and a link that resolves', function (): void {
    actingAs($admin = checklistAdmin());

    foreach (app(SetupChecklist::class)->steps() as $step) {
        expect($step->title())->not->toStartWith('help.')
            ->and($step->text())->not->toStartWith('help.')
            ->and($step->rights)->not->toBeEmpty();

        foreach ($step->rights as $right) {
            expect(PermissionRegistry::exists($right))->toBeTrue($right);
        }

        $path = (string) parse_url($step->url(), PHP_URL_PATH);
        expect(Route::getRoutes()->match(request()->create($path)))->not->toBeNull();
        // The cron step leads to its help article (HN-15).
        $this->actingAs($admin)->followingRedirects()->get($step->url())->assertOk();
    }
});

it('evaluates every condition on a fresh install and after the work is done', function (): void {
    actingAs($admin = checklistAdmin());

    foreach (['order_notifications', 'shop_contacts', 'seller_details', 'legal_pages', 'info_pages', 'categories', 'products', 'delivery_methods', 'payment_methods', 'scheduler'] as $key) {
        expect(checklistDone($key, $admin))->toBeFalse($key);
    }
    expect(checklistDone('mail', $admin))->toBeTrue();

    completeShop();
    Cache::flush();
    app()->forgetInstance(HelpSettings::class);

    expect(app(SetupChecklist::class)->state($admin))->toBeNull();
    $this->get(Dashboard::getUrl())->assertDontSee('Запуск магазина');
});

it('counts a shop with the default name as unfinished', function (): void {
    actingAs($admin = checklistAdmin());
    completeShop();
    $general = app(GeneralSettings::class);
    $general->shop_name = SetupChecklist::DEFAULT_SHOP_NAME;
    $general->save();

    expect(checklistDone('shop_contacts', $admin))->toBeFalse();
});

it('wants the three information pages published without the template text', function (): void {
    actingAs($admin = checklistAdmin());
    completeShop();
    Page::query()->where('slug', 'kontakty')->update(['is_active' => false]);
    Cache::flush();

    expect(checklistDone('info_pages', $admin))->toBeFalse();

    Page::query()->where('slug', 'kontakty')->update(['is_active' => true, 'content' => '<p>'.DefaultPageTemplates::MARKER.'</p>']);

    expect(checklistDone('info_pages', $admin))->toBeFalse();
});

it('does not count an information page with no text as published', function (?string $content): void {
    actingAs($admin = checklistAdmin());
    completeShop();
    Page::query()->where('slug', 'kontakty')->update(['content' => $content]);
    Cache::flush();

    expect(checklistDone('info_pages', $admin))->toBeFalse();
})->with([null, '', '<p></p>', "<p>&nbsp;</p>\n<p><br></p>"]);

it('counts an information page that is only a picture', function (): void {
    actingAs($admin = checklistAdmin());
    completeShop();
    Page::query()->where('slug', 'kontakty')->update(['content' => '<p><img src="/map.png" alt="Схема"></p>']);
    Cache::flush();
    app()->forgetInstance(HelpSettings::class);

    expect(app(SetupChecklist::class)->state($admin))->toBeNull();
});

it('fails the mail step when the mail rows of the system check fail', function (): void {
    actingAs($admin = checklistAdmin());
    config(['mail.from.address' => '']);

    expect(checklistDone('mail', $admin))->toBeFalse();
});

it('says what is switched on in the delivery and payment steps', function (): void {
    actingAs($admin = checklistAdmin());
    $texts = [];

    foreach (app(SetupChecklist::class)->state($admin)->steps as $row) {
        $texts[$row['step']->key] = $row['step']->text();
    }

    expect($texts['delivery_methods'])->toContain('«Самовывоз» — бесплатно')
        ->toContain('«Курьерская доставка» — 300')
        ->toContain('бесплатно от 5')
        ->and($texts['payment_methods'])->toContain('«Наличными при получении»');
});

it('names how zones and carrier methods are priced instead of calling them free', function (): void {
    actingAs($admin = checklistAdmin());
    connectedCarriers(['zones_enabled' => true]);
    sales(['delivery_methods' => [
        ['code' => 'fix', 'name' => 'Курьер', 'price' => 30000, 'free_from' => 500000, 'is_active' => true],
        ['code' => 'zones', 'name' => 'По зонам', 'kind' => 'zones', 'price' => 0, 'free_from' => 300000, 'is_active' => true],
        carrierRow('door', 'СДЭК', 'courier'),
    ]]);

    $text = collect(app(SetupChecklist::class)->state($admin)->steps)
        ->firstWhere(fn (array $row): bool => $row['step']->key === 'delivery_methods')['step']->text();

    expect($text)->toContain('«Курьер» — 300')
        ->toContain('«По зонам» — по зонам доставки, бесплатно от 3')
        ->toContain('«СДЭК» — по расчёту службы доставки.')
        ->not->toContain('СДЭК» — бесплатно')
        ->not->toContain('По зонам» — бесплатно');
});

it('lists only the methods the checkout offers, not a zones row whose function is off (DL-06)', function (): void {
    actingAs($admin = checklistAdmin());
    sales(['delivery_methods' => [
        ['code' => 'fix', 'name' => 'Курьер', 'price' => 30000, 'free_from' => 500000, 'is_active' => true],
        ['code' => 'zones', 'name' => 'По зонам', 'kind' => 'zones', 'price' => 0, 'free_from' => null, 'is_active' => true],
    ]]);
    $text = fn (): string => collect(app(SetupChecklist::class)->state($admin)->steps)
        ->firstWhere(fn (array $row): bool => $row['step']->key === 'delivery_methods')['step']->text();

    expect($text())->toContain('«Курьер»')->not->toContain('По зонам');

    deliverySettings(['zones_enabled' => true]);

    expect($text())->toContain('«По зонам» — по зонам доставки');
});

it('says the active methods are hidden when the checkout offers none of them (DL-06)', function (): void {
    actingAs($admin = checklistAdmin());
    sales(['delivery_methods' => [
        ['code' => 'zones', 'name' => 'По зонам', 'kind' => 'zones', 'price' => 0, 'free_from' => null, 'is_active' => true],
    ]]);

    $text = collect(app(SetupChecklist::class)->state($admin)->steps)
        ->firstWhere(fn (array $row): bool => $row['step']->key === 'delivery_methods')['step']->text();

    expect($text)->toBe(__('help.steps.delivery_methods.text_hidden'))->not->toContain('не включён ни один');
});

it('lets nobody tick a step that is not among their own', function (): void {
    actingAs(staffWith(['dashboard.view', 'settings.help.update', 'settings.general.update']));

    Livewire::test(SetupChecklistWidget::class)->call('check', 'delivery_methods')->assertForbidden();
    expect(app(HelpSettings::class)->checklist_checked)->toBe([]);

    $help = app(HelpSettings::class);
    $help->checklist_checked = ['delivery_methods'];
    $help->save();

    Livewire::test(SetupChecklistWidget::class)->call('uncheck', 'delivery_methods')->assertForbidden();
    expect(app(HelpSettings::class)->checklist_checked)->toBe(['delivery_methods']);
});

it('names the step in the tick buttons for screen readers', function (): void {
    actingAs(checklistAdmin());
    $hidden = fn (string $key): string => '<span class="sr-only">: '.__('help.steps.'.$key.'.title').'</span>';

    $html = Livewire::test(SetupChecklistWidget::class)->html();
    preg_match_all('/<button[^>]*wire:click="check\(\'(\w+)\'\)".*?<\/button>/s', $html, $buttons, PREG_SET_ORDER);
    expect($buttons)->toHaveCount(2);
    foreach ($buttons as $button) {
        expect($button[0])->toContain($hidden($button[1]));
    }

    $html = Livewire::test(SetupChecklistWidget::class)->call('check', 'delivery_methods')->html();
    preg_match('/<button[^>]*wire:click="uncheck\(\'delivery_methods\'\)".*?<\/button>/s', $html, $button);
    expect($button[0] ?? '')->toContain($hidden('delivery_methods'));
});

it('shows nothing to a manager and to roles without settings rights', function (): void {
    actingAs($manager = User::factory()->manager()->create());

    expect(app(SetupChecklist::class)->visibleSteps($manager))->toBe([]);
    $this->get(Dashboard::getUrl())->assertOk()->assertDontSee('Запуск магазина');
    expect($manager->can('settings.help.update'))->toBeFalse();
});

it('shows a custom role only the steps it may carry out', function (): void {
    $role = Role::query()->create(['code' => 'checklist_test', 'name' => 'Продажи']);
    foreach (['dashboard.view', 'settings.sales.update', 'products.view', 'products.create'] as $permission) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => $permission]);
    }
    actingAs($user = User::factory()->create(['role_id' => $role->id]));

    expect(checklistKeys($user))->toBe(['products', 'delivery_methods', 'payment_methods']);

    // Without settings.help.update there are no buttons, and a forged call is refused.
    Livewire::test(SetupChecklistWidget::class)
        ->assertDontSee('wire:click="check(', false)
        ->assertDontSee('Скрыть чек-лист')
        ->call('check', 'delivery_methods')
        ->assertForbidden();

    expect(app(HelpSettings::class)->checklist_checked)->toBe([]);
});

it('is not shown when switched off or hidden', function (string $property, bool $value): void {
    actingAs($admin = checklistAdmin());
    $help = app(HelpSettings::class);
    $help->{$property} = $value;
    $help->save();

    expect(app(SetupChecklist::class)->state($admin))->toBeNull()
        ->and(SetupChecklistWidget::canView())->toBeFalse();
})->with([['checklist_enabled', false], ['checklist_hidden', true]]);

it('ticks, unticks and hides, and writes each change to the journal (HN-03)', function (): void {
    actingAs(checklistAdmin());
    $entries = fn () => AdminAuditEntry::query()->where('action', 'help.settings_changed')->count();

    Livewire::test(SetupChecklistWidget::class)
        ->assertSee('выполнено 1 из 11')
        ->call('check', 'delivery_methods')
        ->assertSee('выполнено 2 из 11')
        ->assertSee('Снять отметку');
    expect(app(HelpSettings::class)->checklist_checked)->toBe(['delivery_methods'])->and($entries())->toBe(1);

    Livewire::test(SetupChecklistWidget::class)->call('uncheck', 'delivery_methods')->assertSee('выполнено 1 из 11');
    expect(app(HelpSettings::class)->checklist_checked)->toBe([])->and($entries())->toBe(2);

    Livewire::test(SetupChecklistWidget::class)->call('hide')->assertDontSee('Запуск магазина');
    expect(app(HelpSettings::class)->checklist_hidden)->toBeTrue()->and($entries())->toBe(3);
});

it('refuses to tick a step that has a condition', function (): void {
    actingAs(checklistAdmin());

    Livewire::test(SetupChecklistWidget::class)->call('check', 'products');
})->throws(InvalidArgumentException::class);

it('returns the checklist when a setting it relies on is cleared after completion', function (): void {
    actingAs($admin = checklistAdmin());
    completeShop();
    expect(app(SetupChecklist::class)->state($admin))->toBeNull();

    notificationsTo([]);

    expect(checklistDone('order_notifications', $admin))->toBeFalse();
});

describe('order notifications (HN-04)', function (): void {
    $row = fn () => collect(app(EnvironmentChecker::class)->run())->firstWhere('key', 'order_notifications');

    it('warns while nobody is told about a new order', function () use ($row): void {
        expect($row()->status)->toBe(CheckStatus::Warning)
            ->and($row()->hint)->toContain('Настройки → Уведомления');

        $this->artisan('shop:doctor')->expectsOutputToContain('Уведомления о заказах');

        actingAs(checklistAdmin());
        $this->get(SystemStatus::getUrl())->assertSee('никому не приходят')->assertSee('Открыть настройки уведомлений');
        expect(checklistDone('order_notifications', checklistAdmin()))->toBeFalse();
    });

    it('is satisfied by a shop e-mail that is switched on', function () use ($row): void {
        notificationsTo(['shop@example.test']);
        expect($row()->status)->toBe(CheckStatus::Ok);

        $settings = app(NotificationSettings::class);
        $settings->notify_shop_email = false;
        $settings->save();
        expect($row()->status)->toBe(CheckStatus::Warning);
    });

    it('is satisfied by the Telegram work chat only while it works and is switched on', function () use ($row): void {
        $telegram = app(TelegramSettings::class);
        $telegram->enabled = true;
        $telegram->bot_token = 'dummy-token';
        $telegram->work_chat_id = '-100';
        $telegram->save();
        expect($row()->status)->toBe(CheckStatus::Ok);

        $settings = app(NotificationSettings::class);
        $settings->notify_shop_telegram = false;
        $settings->save();
        expect($row()->status)->toBe(CheckStatus::Warning);
    });
});
