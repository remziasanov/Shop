<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Filament\Support\FeatureStatus;
use App\Services\Settings\Stage36Functions;
use Filament\Forms\Components\Toggle;

/**
 * Stage 36 settings pages: a function switch, disabled with an explanation while its part is not merged yet (NF-173). The
 * state line above the fields is {@see FeatureStatus} (HN-06).
 */
trait ShowsStage36Functions
{
    protected function functionToggle(string $name, string $page): Toggle
    {
        $available = app(Stage36Functions::class)->isAvailable($name);

        return Toggle::make($name)
            ->label(__($page.'.settings.'.$name))
            ->disabled(! $available)
            ->helperText($available ? __($page.'.hints.'.$name) : __($page.'.hints.'.$name).' '.__('integrations.hints.unavailable'));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return array_map(fn (mixed $value): mixed => $value instanceof \BackedEnum ? $value->value : $value, $data);
    }
}
