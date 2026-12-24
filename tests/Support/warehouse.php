<?php

declare(strict_types=1);

use App\Settings\WarehouseSettings;

/**
 * @param  array<string, mixed>  $values
 */
function warehouse(array $values): WarehouseSettings
{
    $settings = app(WarehouseSettings::class);

    foreach ($values as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();

    return $settings;
}
