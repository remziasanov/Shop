<?php

declare(strict_types=1);

use App\Filament\Pages\Settings\ManageAppearanceSettings;
use App\Models\User;
use App\Settings\AppearanceSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

require_once __DIR__.'/../../Support/home.php';

/*
 * AX-07, AX-13, AX-14, AX-15: the four visible settings. Off by default, each changes only its own thing.
 */

/** The inline theme CSS of the home page. */
function a11yCss(): string
{
    preg_match('~<style>(.*?)</style>~s', (string) test()->get(route('home'))->assertOk()->getContent(), $match);

    return $match[1];
}

function a11ySet(string $name, bool $value = true): void
{
    $settings = app(AppearanceSettings::class);
    $settings->{$name} = $value;
    $settings->save();
}

it('is off by default and prints nothing (AX-02)', function (): void {
    $settings = app(AppearanceSettings::class);

    expect([$settings->a11y_high_contrast, $settings->a11y_underline_links, $settings->a11y_strong_focus, $settings->a11y_slider_pause])
        ->toBe([false, false, false, false])
        ->and(a11yCss())->not->toContain('::placeholder')->not->toContain('text-decoration-line:underline')->not->toContain('outline:3px solid');
});

it('switches each setting on its own and rebuilds the cached CSS at once (AX-07, AX-14, AX-15)', function (string $name, string $css): void {
    $before = a11yCss();
    a11ySet($name);

    expect(a11yCss())->toContain($css)->not->toBe($before);

    a11ySet($name, false);
    expect(a11yCss())->toBe($before);
})->with([
    ['a11y_high_contrast', '::placeholder{color:var(--shop-muted);opacity:1}'],
    ['a11y_underline_links', 'text-decoration-line:underline'],
    ['a11y_strong_focus', 'outline:3px solid var(--shop-ink)!important'],
]);

it('rings no scripted focus target and no label of a visible field with «Усиленная рамка фокуса» (AX-07, AX-10)', function (): void {
    a11ySet('a11y_strong_focus');

    expect(a11yCss())->toContain(':focus-visible:not([tabindex="-1"]),label:has(input.sr-only:focus-visible){outline:3px solid')
        ->not->toContain('label:has(:focus-visible){');
});

it('shifts the colors of a failing theme with «Повышенный контраст», Telegram included (AX-14)', function (): void {
    a11ySet('a11y_high_contrast');
    $settings = app(AppearanceSettings::class);
    $settings->theme_id = 'pudra';
    $settings->save();
    Cache::flush();

    expect(a11yCss())->toContain('--shop-line-strong: #')->toContain('--shop-surface-3: #')
        ->toContain('html[data-tg]{--shop-muted: color-mix(in srgb, var(--tg-theme-hint-color')->toContain('!important');
});

it('adds the pause button with words to an autoplaying slider only when asked (AX-13)', function (): void {
    storeHomeBlocks([homeBlock('slider', ['autoplay' => true, 'slides' => [
        ['title' => 'Один', 'image' => bannerImage('a')], ['title' => 'Два', 'image' => bannerImage('b')],
    ]])]);

    $this->get('/')->assertOk()->assertDontSee('data-slider-pause', false);

    a11ySet('a11y_slider_pause');
    $this->get('/')->assertOk()->assertSee('data-slider-pause', false)->assertSee('Пауза')
        ->assertDontSee(':aria-label="playing ?', false);
});

it('has no pause button without autoplay (AX-13)', function (): void {
    a11ySet('a11y_slider_pause');
    storeHomeBlocks([homeBlock('slider', ['autoplay' => false, 'slides' => [
        ['title' => 'Один', 'image' => bannerImage('a')], ['title' => 'Два', 'image' => bannerImage('b')],
    ]])]);

    $this->get('/')->assertOk()->assertDontSee('data-slider-pause', false);
});

it('shows the settings with the failing pairs of the theme and saves them (AX-14)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageAppearanceSettings::class)
        ->assertSee(__('themes.a11y.section'))
        ->assertSee(__('themes.admin.contrast_pairs.border_bg'))
        ->fillForm(['a11y_strong_focus' => true, 'a11y_underline_links' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    app()->forgetInstance(AppearanceSettings::class);

    expect(app(AppearanceSettings::class)->a11y_strong_focus)->toBeTrue()
        ->and(app(AppearanceSettings::class)->a11y_underline_links)->toBeTrue()
        ->and(app(AppearanceSettings::class)->a11y_high_contrast)->toBeFalse();
});

it('adds no query for the settings (NF-166)', function (): void {
    $count = function (): int {
        Cache::flush();
        // The first request reads the settings and builds the caches that are shared by both measurements.
        test()->get('/')->assertOk();
        Cache::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->get('/')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $off = $count();

    foreach (['a11y_high_contrast', 'a11y_underline_links', 'a11y_strong_focus', 'a11y_slider_pause'] as $name) {
        a11ySet($name);
    }

    expect($count())->toBe($off);
});
