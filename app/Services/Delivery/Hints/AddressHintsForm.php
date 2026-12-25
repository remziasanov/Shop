<?php

declare(strict_types=1);

namespace App\Services\Delivery\Hints;

use App\Enums\HintKind;
use App\Enums\HintPlace;
use App\Http\Middleware\EnsureAddressHints;

/**
 * AH-06: what a storefront field needs to show hints; null while they are off there, so the page stays as it was. Asking
 * also opens the suggestion route for this session.
 */
final class AddressHintsForm
{
    public function __construct(private readonly AddressHints $hints) {}

    /**
     * @param  string  $prefix  the id prefix of the fields of the form
     * @return array<string, mixed>|null
     */
    public function field(HintPlace $place, HintKind $kind, string $prefix, bool $livewire = false): ?array
    {
        if (! $this->hints->shownAt($place)) {
            return null;
        }

        session()->put(EnsureAddressHints::SESSION_KEY, true);
        $account = $place === HintPlace::Account;
        $names = ['region' => $account ? 'region_code' : 'region', 'city' => 'city', 'postal' => $account ? 'postal_code' : 'postal', 'line' => 'address'];
        $targets = [];

        foreach ($names as $target => $name) {
            $targets[$target] = [
                'el' => '#'.$prefix.'-'.$name,
                'model' => ! $livewire ? null : ($target === 'line' ? 'address' : 'destination.'.$target),
            ];
        }

        return [
            'url' => route('address.suggest'),
            'token' => csrf_token(),
            'kind' => $kind->value,
            'input' => $targets[$kind === HintKind::City ? 'city' : 'line']['el'],
            'fields' => $targets,
            'list' => $prefix.'-'.$kind->value.'-hints',
        ];
    }
}
