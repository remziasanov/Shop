<?php

declare(strict_types=1);

namespace App\Services\Cart;

use App\Enums\QuickOrderLineStatus;
use App\Exceptions\SalesException;
use App\Services\Access\ViewerContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * QO-05: «Добавить в корзину» adds one batch of ready lines, each through {@see CartService::add()} (its own locked
 * transaction with every rule of the cart). No order is created and the cart is supplemented, never replaced.
 *
 * @phpstan-import-type Row from QuickOrderParser
 */
final class QuickOrderAdder
{
    public const BATCH = 50;

    /** A step stops here even with lines left in the batch; the next step takes them. */
    public const STEP_SECONDS = 20;

    public function __construct(
        private readonly QuickOrderResolver $resolver,
        private readonly CartService $carts,
        private readonly ViewerContext $viewer,
    ) {}

    /**
     * Added rows leave the list; a row the cart refused stays with the reason and is not tried again.
     *
     * @param  list<Row>  $rows
     * @return array{rows: list<Row>, added: int, more: bool}
     *
     * @throws SalesException in the staff preview
     */
    public function step(array $rows, Request $request): array
    {
        $this->viewer->assertNotPreview();

        $cart = $this->carts->getOrCreate($request);

        // Two tabs adding at once would both see the same number of free cart rows.
        return Cache::lock('quick-order-add:'.$cart->id, self::STEP_SECONDS * 2)->block(self::STEP_SECONDS, function () use ($rows, $request, $cart): array {
            $deadline = microtime(true) + self::STEP_SECONDS;
            $ready = $this->resolver->resolve($rows, $request)->of(QuickOrderLineStatus::Ready);
            $done = [];
            $added = 0;
            $taken = 0;

            foreach (array_slice($ready, 0, self::BATCH) as $line) {
                if (microtime(true) >= $deadline) {
                    break;
                }

                $taken++;

                if ($line->product === null || $line->qty === null) {
                    continue;
                }

                try {
                    $this->carts->add($cart, $line->product, $line->qty, $line->variantId);
                    $done[$line->index] = true;
                    $added++;
                } catch (SalesException $e) {
                    $rows[$line->index]['error'] = $e->getMessage();
                }
            }

            $left = [];

            foreach ($rows as $index => $row) {
                if (! isset($done[$index])) {
                    $left[] = $row;
                }
            }

            return ['rows' => $left, 'added' => $added, 'more' => count($ready) > $taken];
        });
    }
}
