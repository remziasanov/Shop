<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Services\Settings\Stage36Functions;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Text;

/**
 * Stage 36 settings pages: a function switch with its state above the fields; a function whose part is not merged yet is
 * disabled with an explanation (NF-173).
 */
trait ShowsStage36Functions
{
    protected function functionToggle(string $name, string $page): Toggle
    {
        $available = app(Stage36Functions::class)->isAvailable($name);

        return Toggle::make($name)
            ->label(__($page.'.settings.'.$name))
            ->disabled(! $available)
            ->helperText($available ? __($page.'.hints.'.$name) : __($page.'.hints.'.$name).' '.__('integrations.unavailable'));
    }

    /**
     * «Функция выключена» / «включена», above the fields of a tab.
     *
     * @param  list<string>  $missing  what else the function lacks
     */
    protected function stateLine(bool $on, array $missing = []): Text
    {
        return Text::make(implode(' ', [__($on ? 'integrations.state.on' : 'integrations.state.off'), ...$missing]))->color($on ? 'success' : 'gray');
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
