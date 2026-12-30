<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\StorefrontSection;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Access\ViewerContext;
use App\Services\Age\AgeGate;
use App\Services\Analytics\EcommercePayload;
use App\Services\Analytics\MetrikaConfig;
use App\Services\Bundles\BundleAvailability;
use App\Services\Bundles\BundleFeatures;
use App\Services\Bundles\BundleShowcase;
use App\Services\Bundles\BundleUpsell;
use App\Services\Catalog\Breadcrumbs;
use App\Services\Catalog\ProductPresenter;
use App\Services\Catalog\RelatedProducts;
use App\Services\Catalog\SpecLinker;
use App\Services\Discounts\ProductDiscountHints;
use App\Services\Discounts\TogetherOffers;
use App\Services\Loyalty\LoyaltyHints;
use App\Services\Seo\SeoBuilder;
use App\Services\Variants\VariantPicker;
use App\Settings\CatalogSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    /**
     * SF-30…SF-32, SF-34…SF-36. Inactive or soft-deleted products and products of invisible
     * categories are 404 (SF-16); the redirect handler may still turn that into a 301 (SF-80).
     */
    public function show(string $slug, Request $request, VariantPicker $variants, ProductPresenter $presenter, Breadcrumbs $breadcrumbs, SeoBuilder $seo, AgeGate $ageGate, ViewerContext $viewer, SpecLinker $specLinks, RelatedProducts $related, CatalogSettings $catalog, ProductDiscountHints $discountHints, BundleAvailability $availability, BundleShowcase $showcase, BundleFeatures $bundles, TogetherOffers $together, BundleUpsell $upsell, LoyaltyHints $points): View
    {
        $viewer->requireSection(StorefrontSection::Catalog);

        // CG-13: a product of a category hidden from the group is a plain 404.
        $product = Product::query()
            ->storefront()
            ->where('slug', $slug)
            ->with(['images', 'category'])
            ->firstOrFail();

        // VR-09, VR-10: a card with variants opens on the requested (`?variant=`) or the first available variant. The
        // canonical URL below is always the card itself; the sitemap lists no `?variant=` URLs (VR-10).
        $requested = $request->query('variant');
        $picker = $product->has_variants ? $variants->build($product, is_string($requested) && ctype_digit($requested) ? (int) $requested : null) : null;
        // BN-12: a bundle is shown with what can be assembled now.
        $quote = $availability->forView($product);
        $parts = $quote === null ? [] : $quote->parts;
        // RL-01, NF-67: the group prices of the product and of the cards of both blocks are loaded at once.
        $blocks = $related->forProduct($product);
        $blockProducts = [...$blocks['bought_together'], ...$blocks['similar']];
        $partUnits = [];

        foreach ($parts as $part) {
            // A choosable row is priced through its allowed variants.
            foreach ($part->isOpen() ? $part->options : [$part] as $option) {
                $partUnits[] = $option->unit();
            }
        }

        $partUnits = array_values(array_filter($partUnits));
        // BT-04, BN-26: the companions and the bundles of the product join the page's one price load.
        $companions = $together->companions($product, $request);
        // The variant the page opens with is among those looked up, whatever its place.
        $inBundles = $upsell->find($product, $picker === null ? null : array_values(array_unique([$picker->selectedId, ...array_column($picker->variants, 'id')])));
        $book = $presenter->priceBook([$product, ...$blockProducts, ...$partUnits, ...$companions['products'], ...array_merge([], ...array_values($companions['variants'])), ...$together->units($companions['parts']), ...$inBundles['products']]);
        // 0: a bundle whose sum may not be told shows no struck price (NF-143), whatever its card caches.
        $partsSum = $quote === null ? null : ($showcase->sum($product, $parts, $book) ?? 0);
        $view = $presenter->present($product, true, $picker?->selected, null, $book, partsSum: $partsSum, onPage: true);
        $bundle = null;

        if ($quote !== null && $bundles->showParts()) {
            $showcase->loadImages($parts);
            $bundle = $showcase->view($product, $parts, $view->unitKopecks, $book);
        }

        $gallery = $presenter->gallery($product);

        // AN-05: the product object of the `detail` event, from data that is already calculated.
        $ecDetail = null;

        if (app(MetrikaConfig::class)->tracksEcommerce()) {
            $events = app(EcommercePayload::class);
            $ecDetail = EcommercePayload::encode($events->detail($events->product(
                $product,
                $picker?->selectedId,
                $picker !== null ? EcommercePayload::pickerLabel($picker) : null,
                $events->eventPrice($view->unitKopecks, $picker->selected ?? $product),
                1,
            )));
        }

        // AG-04: the overlay of the «restricted» mode asks for the effective level of this product.
        $ageGate->setPageLevel($view->age);
        $trail = $breadcrumbs->forCategory($product->category_id, $product->name);
        $cards = $presenter->many($blockProducts, book: $book);
        $offers = $together->block($product, $view, $companions, $book, $picker, $parts);
        $boughtTogether = array_slice($cards, 0, count($blocks['bought_together']));

        // BT-04: a product of the «Вместе дешевле» block is not repeated in «С этим покупают». Of a card with variants it
        // is offered for some of them: then the page hides it while one of those is chosen.
        $hiddenFor = [];

        if ($offers !== null && $picker === null) {
            $shown = array_column($offers['offers'], 'id');
            $boughtTogether = array_values(array_filter($boughtTogether, fn ($card): bool => ! in_array((int) $card->product->id, $shown, true)));
        } elseif ($offers !== null) {
            $variantIds = array_column($picker->variants, 'id');

            foreach ($offers['offers'] as $offer) {
                $hiddenFor[(int) $offer['id']] = array_values(array_intersect($variantIds, array_keys($offer['variants'])));
            }

            // Offered whatever is chosen: not on the page at all.
            $boughtTogether = array_values(array_filter($boughtTogether, fn ($card): bool => count($hiddenFor[(int) $card->product->id] ?? []) !== count($variantIds)));
        }

        return view('storefront.product.show', [
            'product' => $product,
            'ecDetail' => $ecDetail,
            'view' => $view,
            // LP-29: settings and the loaded group only; null while the hints are off.
            'pointsHint' => $points->card($view->unitKopecks, $viewer->group()),
            'bundle' => $bundle,
            // DS-16: 0 queries with the rules cached.
            'discountHints' => $discountHints->for($product, $view),
            'gallery' => $gallery,
            'picker' => $picker,
            'specs' => $specLinks->link($product, $product->category, $product->specs()),
            'description' => $product->safeDescription(),
            'boughtTogether' => $boughtTogether,
            'variantId' => $picker?->selectedId,
            'boughtTogetherHidden' => array_filter(array_intersect_key($hiddenFor, array_flip(array_map(fn ($card): int => (int) $card->product->id, $boughtTogether)))),
            'together' => $offers,
            'inBundles' => $upsell->cards($inBundles, $book),
            'similar' => array_slice($cards, count($blocks['bought_together'])),
            'recentlyViewed' => $catalog->recently_viewed_enabled,
            'breadcrumbs' => $trail,
            'seo' => $viewer->noindexUnlessGuestSees(fn ($guest): bool => $guest->canSeeProduct($product))
                ? $seo->product($product, $view, $trail, $picker)->withRobots('noindex,nofollow')
                : $seo->product($product, $view, $trail, $picker),
        ]);
    }
}
