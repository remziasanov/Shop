<?php

declare(strict_types=1);

use App\Services\Media\AppIconGenerator;
use App\Settings\AppearanceSettings;
use Illuminate\Support\Facades\Storage;

/**
 * A square PNG of the given side (GD only).
 */
function pwaPng(int $side = 600, string $color = '#2563eb'): string
{
    $image = imagecreatetruecolor($side, $side);
    [$r, $g, $b] = sscanf($color, '#%02x%02x%02x');
    imagefill($image, 0, 0, (int) imagecolorallocate($image, $r, $g, $b));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/**
 * Stores an icon and switches the app on, generating the icon set like the admin page does.
 *
 * @param  array<string, mixed>  $values
 */
function enablePwa(array $values = []): AppearanceSettings
{
    Storage::fake('public');
    Storage::disk('public')->put('settings/icon.png', pwaPng());

    $settings = app(AppearanceSettings::class);
    $settings->pwa_enabled = true;
    $settings->pwa_icon = 'settings/icon.png';

    foreach ($values as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();
    app(AppIconGenerator::class)->sync($settings);

    return $settings;
}
