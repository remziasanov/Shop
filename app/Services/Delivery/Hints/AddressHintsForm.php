<?php

declare(strict_types=1);

namespace App\Services\Delivery\Hints;

use App\Http\Middleware\EnsureAddressHints;

/**
 * AH-06: what a storefront field needs to show hints; null while they are off there, so the page stays as it was. Asking
 * also opens the suggestion route for this session.
 */
final class AddressHintsForm
{
    public function __construct(private readonly AddressHints $hints) {}

    /**
     * @param  'checkout'|'account'  $place
     * @param  'city'|'street'  $kind
     * @param  string  $prefix  the id prefix of the fields of the form
     * @return array<string, mixed>|null
     */
    public function field(string $place, string $kind, string $prefix, bool $livewire = false): ?array
    {
        if (! $this->hints->shownAt($place)) {
            return null;
        }

        session()->put(EnsureAddressHints::SESSION_KEY, true);
        $account = $place === 'account';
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
            'kind' => $kind,
            'input' => $targets[$kind === 'city' ? 'city' : 'line']['el'],
            'fields' => $targets,
            'list' => $prefix.'-'.$kind.'-hints',
        ];
    }
}
