<?php

declare(strict_types=1);

use App\Filament\Pages\HelpCenter;
use App\Models\User;
use App\Services\Help\HelpCronLines;
use App\Settings\HelpSettings;

use function Pest\Laravel\actingAs;

it('shows the two cron lines of the server in the article (HN-15, AD-11)', function (): void {
    actingAs(User::factory()->manager()->create());

    $this->get(route('admin.help.cron'))->assertRedirect(HelpCenter::getUrl(['article' => 'cron']));

    $this->get(HelpCenter::getUrl(['article' => 'cron']))->assertOk()
        ->assertSee(e(HelpCronLines::scheduler()), false)
        ->assertSee(e(HelpCronLines::queue()), false)
        ->assertDontSee('[cron-scheduler]');

    expect(HelpCronLines::queue())->toContain(base_path())->toContain('queue:work --stop-when-empty --max-time=50 --tries=3');
});

it('keeps the old page while the help is off', function (): void {
    actingAs(User::factory()->admin()->create());
    $settings = app(HelpSettings::class);
    $settings->center_enabled = false;
    $settings->save();

    $this->get(route('admin.help.cron'))->assertOk()
        ->assertSee('data-testid="cron-scheduler"', false)
        ->assertSee(e(HelpCronLines::scheduler()), false);
});

it('keeps the rights of the instructions', function (): void {
    actingAs(staffWith(['products.view']));

    $this->get(route('admin.help.cron'))->assertForbidden();
    $this->get(HelpCenter::getUrl(['article' => 'cron']))->assertNotFound();
});
