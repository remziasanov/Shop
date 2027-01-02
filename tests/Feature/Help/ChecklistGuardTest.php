<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Help\SetupChecklist;
use App\Settings\HelpSettings;
use Illuminate\Support\Arr;

/** Step texts that are not asked for by a literal key: `help.steps.<key>.<title|text|text_none>`. */
function helpDynamicKeys(): array
{
    $keys = [];

    foreach (app(SetupChecklist::class)->steps() as $step) {
        $keys[] = 'help.steps.'.$step->key.'.title';
        $keys[] = 'help.steps.'.$step->key.'.text';

        if ($step->manual) {
            $keys[] = 'help.steps.'.$step->key.'.text_none';
        }

        if ($step->key === 'delivery_methods') {
            $keys[] = 'help.steps.delivery_methods.text_hidden';
        }
    }

    return $keys;
}

/** Literal `help.…` keys of the application code and templates. */
function helpUsedKeys(): array
{
    $used = [];

    foreach ([app_path(), resource_path('views')] as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            preg_match_all("/(?:__|trans|@lang)\\(\\s*(?:[^'()]*\\?\\s*)?'(help\\.[a-z0-9_.]+)'(?:\\s*:\\s*'(help\\.[a-z0-9_.]+)')?/", (string) file_get_contents($file->getPathname()), $matches);
            $used = [...$used, ...array_filter([...$matches[1], ...$matches[2]])];
        }
    }

    return array_values(array_unique(array_filter($used, fn (string $key): bool => ! str_ends_with($key, '.'))));
}

it('uses every key of lang/ru/help.php and has every key the code asks for (NF-187)', function (): void {
    $defined = array_map(fn (string $key): string => 'help.'.$key, array_keys(Arr::dot((array) trans('help'))));
    $used = [...helpUsedKeys(), ...helpDynamicKeys()];

    expect(array_values(array_diff($defined, $used)))->toBe([])
        ->and(array_values(array_diff($used, $defined)))->toBe([]);
});

it('keeps addresses out of the help texts (HN-09)', function (): void {
    expect((string) file_get_contents(lang_path('ru/help.php')))->not->toMatch('#https?://|/admin\b#');
});

it('does not let the demo data touch the help settings (NF-188)', function (): void {
    $before = app(HelpSettings::class)->toArray();

    $this->actingAs(User::factory()->admin()->create());
    $this->artisan('shop:demo', ['--no-images' => true, '--limit' => 12])->assertSuccessful();
    app()->forgetInstance(HelpSettings::class);

    expect(app(HelpSettings::class)->toArray())->toBe($before);
});

it('removes the help group when the settings migration is rolled back (NF-188)', function (): void {
    $migration = require database_path('settings/2027_01_27_000001_create_help_settings.php');
    $center = require database_path('settings/2027_01_28_000001_add_help_center_setting.php');
    $count = fn (): int => DB::table('settings')->where('group', 'help')->count();

    $center->down();
    $migration->down();
    expect($count())->toBe(0);

    $migration->up();
    $center->up();
    expect($count())->toBe(5);
});

it('removes only its property when the «Справка» migration is rolled back (NF-188)', function (): void {
    $migration = require database_path('settings/2027_01_28_000001_add_help_center_setting.php');
    $has = fn (): bool => DB::table('settings')->where('group', 'help')->where('name', 'center_enabled')->exists();

    expect($has())->toBeTrue();
    $migration->down();
    expect($has())->toBeFalse();
    $migration->up();
    expect($has())->toBeTrue();
});
