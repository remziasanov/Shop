<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use App\Enums\ApiAbility;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Models\ApiToken;
use App\Models\Order;
use App\Services\Integrations\OrderPayload;
use Illuminate\Http\Request;

/**
 * API-06: orders for the outside. Keyset pages by (updated_at, id), without OFFSET, at most 4 queries a page. The window
 * ends 60 seconds ago, so a transaction committed after its `updated_at` cannot slip behind the cursor. A deleted request
 * is a tombstone (the payload builds it).
 */
final class ApiOrderReader
{
    public const DEFAULT_LIMIT = 50;

    public const MAX_LIMIT = 100;

    public const LAG_SECONDS = 60;

    public function __construct(private readonly OrderPayload $payload) {}

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor: string|null}
     */
    public function page(Request $request, ApiToken $token): array
    {
        $updatedSince = ApiQuery::date($request, 'updated_since');
        $createdSince = ApiQuery::date($request, 'created_since');
        $limit = ApiQuery::limit($request, self::DEFAULT_LIMIT, self::MAX_LIMIT);
        $status = $this->enum($request, 'status', OrderStatus::class);
        $type = $this->enum($request, 'type', OrderType::class) ?? OrderType::Order;
        $cursor = $this->cursor($request);

        $contacts = in_array(ApiAbility::OrdersContacts->value, $token->abilities, true);

        $orders = Order::withTrashed()
            ->with($this->payload->relations($contacts))
            ->where('type', $type->value)
            ->where('updated_at', '<=', now()->subSeconds(self::LAG_SECONDS))
            ->when($status !== null, fn ($query) => $query->where('status', $status->value))
            ->when($updatedSince !== null, fn ($query) => $query->where('updated_at', '>=', $updatedSince->format('Y-m-d H:i:s')))
            ->when($createdSince !== null, fn ($query) => $query->where('created_at', '>=', $createdSince->format('Y-m-d H:i:s')))
            ->when($cursor !== null, fn ($query) => $query->where(fn ($after) => $after
                ->where('updated_at', '>', $cursor[0])
                ->orWhere(fn ($same) => $same->where('updated_at', $cursor[0])->where('id', '>', $cursor[1]))))
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit($limit + 1)
            ->get();

        $more = $orders->count() > $limit;
        $orders = $orders->take($limit);
        $last = $orders->last();

        return [
            'items' => array_values($orders->map(fn (Order $order): array => $this->payload->build($order, $contacts))->all()),
            'next_cursor' => $more && $last !== null ? ApiCursor::encode([$last->updated_at?->format('Y-m-d H:i:s') ?? '', $last->id]) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function one(string $number, ApiToken $token): array
    {
        $contacts = in_array(ApiAbility::OrdersContacts->value, $token->abilities, true);
        $order = Order::withTrashed()->with($this->payload->relations($contacts))->where('number', $number)->first();

        if ($order === null) {
            throw new ApiException(404, 'not_found');
        }

        return $this->payload->build($order, $contacts);
    }

    /**
     * @template T of \BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T|null
     */
    private function enum(Request $request, string $name, string $enum): ?\BackedEnum
    {
        $value = ApiQuery::string($request, $name);

        if ($value === null) {
            return null;
        }

        return $enum::tryFrom($value) ?? throw ApiException::invalid([$name => 'value']);
    }

    /**
     * @return array{0: string, 1: int}|null
     */
    private function cursor(Request $request): ?array
    {
        $value = ApiQuery::string($request, 'cursor');

        if ($value === null) {
            return null;
        }

        $parts = ApiCursor::decode($value, 2);

        if ($parts === null || preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $parts[0]) !== 1 || preg_match('/\A\d{1,18}\z/', $parts[1]) !== 1) {
            throw ApiException::invalid(['cursor' => 'cursor']);
        }

        return [$parts[0], (int) $parts[1]];
    }
}
