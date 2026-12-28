<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\BundleChoiceBase;
use App\Models\Product;
use App\Support\Money;
use Closure;

/**
 * BN-61, BN-64: the buyer's choice of a variant per choosable row: its canonical form, the check against the
 * composition and the resolved parts. A choosable row is addressed by the id of its card (D-360).
 */
final class BundleChoice
{
    /** The length of `cart_items.bundle_choice` and `order_items.bundle_choice`. */
    public const MAX_LENGTH = 120;

    public function __construct(
        private readonly BundleFeatures $features,
        private readonly BundleAvailability $availability,
    ) {}

    /**
     * «118:907,240:1311», by ascending card id; empty for no choice.
     *
     * @param  array<int, int>  $choice  variant id by card id
     */
    public static function canonical(array $choice): string
    {
        ksort($choice);
        $pairs = [];

        foreach ($choice as $productId => $variantId) {
            $pairs[] = $productId.':'.$variantId;
        }

        return implode(',', $pairs);
    }

    /**
     * @return array<int, int> variant id by card id; anything that is not the canonical form gives a choice no
     *                         composition accepts
     */
    public static function parse(?string $canonical): array
    {
        if ($canonical === null || $canonical === '') {
            return [];
        }

        $choice = [];

        foreach (explode(',', $canonical) as $pair) {
            if (preg_match('/^([1-9]\d*):([1-9]\d*)$/', $pair, $match) !== 1 || isset($choice[(int) $match[1]])) {
                return [0 => 0];
            }

            $choice[(int) $match[1]] = (int) $match[2];
        }

        return $choice;
    }

    /**
     * A choice from a request or a browser: ids only; a wrong shape gives a choice no composition accepts.
     *
     * @return array<int, int>
     */
    public static function fromInput(mixed $input): array
    {
        if ($input === null || $input === []) {
            return [];
        }

        if (! is_array($input) || count($input) > BundleFeatures::MAX_CHOICE_ROWS_LIMIT) {
            return [0 => 0];
        }

        $choice = [];

        foreach ($input as $productId => $variantId) {
            $variantId = is_int($variantId) || is_string($variantId) ? filter_var($variantId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;

            if (! is_int($productId) || $productId < 1 || $variantId === false) {
                return [0 => 0];
            }

            $choice[$productId] = $variantId;
        }

        return $choice;
    }

    /**
     * @param  list<BundlePart>  $parts
     * @return list<BundlePart> the choosable rows
     */
    public static function open(array $parts): array
    {
        return array_values(array_filter($parts, fn (BundlePart $part): bool => $part->isOpen()));
    }

    /**
     * The composition with every choosable row replaced by the chosen variant; null unless the choice names exactly one
     * allowed variant for every such row and nothing else, and the choice works.
     *
     * @param  list<BundlePart>  $parts
     * @param  array<int, int>  $choice
     * @return list<BundlePart>|null
     */
    public function resolve(array $parts, array $choice): ?array
    {
        $resolved = [];
        $used = 0;

        foreach ($parts as $part) {
            if (! $part->isOpen()) {
                $resolved[] = $part;

                continue;
            }

            $picked = $this->features->choiceAllowed() ? $this->option($part, $choice[$part->productId] ?? 0) : null;

            if ($picked === null) {
                return null;
            }

            $resolved[] = $picked;
            $used++;
        }

        return $used === count($choice) ? $resolved : null;
    }

    /**
     * Why {@see resolve()} refuses a choice, for the buyer.
     *
     * @param  list<BundlePart>  $parts
     * @param  array<int, int>  $choice
     */
    public function refusal(array $parts, array $choice): string
    {
        $open = self::open($parts);

        if ($open !== [] && ! $this->features->choiceAllowed()) {
            return __('bundles.cart.unavailable');
        }

        foreach ($open as $part) {
            if (! isset($choice[$part->productId])) {
                return __('bundles.choice.required', ['name' => $part->product->name ?? '']);
            }
        }

        return __('bundles.choice.unavailable');
    }

    /**
     * NF-161: whether the viewer may choose from every choosable row (a closed card shows no list of its variants).
     *
     * @param  list<BundlePart>  $parts
     * @param  Closure(Product): bool  $visible
     */
    public function isOpenTo(array $parts, Closure $visible): bool
    {
        foreach (self::open($parts) as $part) {
            if ($part->product === null || ! $visible($part->product)) {
                return false;
            }
        }

        return true;
    }

    /**
     * BN-61: every choosable row replaced by its base variant (the cheapest or the dearest at retail); null when a row
     * has no allowed variant.
     *
     * @param  list<BundlePart>  $parts
     * @return list<BundlePart>|null
     */
    public static function base(array $parts, BundleChoiceBase $base): ?array
    {
        $resolved = [];

        foreach ($parts as $part) {
            if (! $part->isOpen()) {
                $resolved[] = $part;

                continue;
            }

            $picked = null;
            $price = 0;

            // Options come by sort order and id: the first of equal prices wins.
            foreach ($part->options as $option) {
                $own = Money::fromRubles((string) $option->unit()?->final_price);

                if ($picked === null || ($base === BundleChoiceBase::Min ? $own < $price : $own > $price)) {
                    $picked = $option;
                    $price = $own;
                }
            }

            if ($picked === null) {
                return null;
            }

            $resolved[] = $picked;
        }

        return $resolved;
    }

    /**
     * A copy of the loaded bundle card carrying the live figures of one resolved composition (BN-60 (b)); the card
     * itself is not changed, two lines of one bundle may choose differently.
     *
     * @param  list<BundlePart>  $resolved
     */
    public function card(Product $bundle, array $resolved): Product
    {
        $card = clone $bundle;
        $this->availability->hydrate($card, $this->availability->evaluate($card, $resolved));

        return $card;
    }

    /**
     * «Футболка: Размер: M, Кепка: Цвет: синий» of the choosable rows, for a request line without a snapshot (BN-65).
     *
     * @param  list<BundlePart>  $parts  the unresolved composition
     * @param  array<int, int>  $choice
     */
    public function label(array $parts, array $choice): string
    {
        $labels = [];

        foreach (self::open($parts) as $part) {
            $picked = $this->option($part, $choice[$part->productId] ?? 0);

            if ($picked !== null) {
                $labels[] = __('bundles.choice.line_label', ['name' => $part->product->name ?? '', 'label' => $picked->label ?? '']);
            }
        }

        return implode(', ', $labels);
    }

    private function option(BundlePart $part, int $variantId): ?BundlePart
    {
        foreach ($part->options as $option) {
            if ($option->variantId === $variantId) {
                return $option;
            }
        }

        return null;
    }
}
