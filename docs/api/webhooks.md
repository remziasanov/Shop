# Webhooks, version 1 (TZ section 46.1–46.2)

The shop sends `POST` requests with a JSON body (UTF-8) to the addresses configured in «Интеграции → Вебхуки».

## Headers

| Header | Value |
| --- | --- |
| `Content-Type` | `application/json` |
| `User-Agent` | `ShopWebhook/1` |
| `X-Shop-Event` | event name |
| `X-Shop-Delivery` | uuid of the message; the same on every retry |
| `X-Shop-Timestamp` | Unix time of this attempt |
| `X-Shop-Signature` | `v1=<hex>`; during the 24 hours after a secret rotation two values separated by a comma |

## Signature

`hex = HMAC-SHA256(key = secret, data = timestamp + "." + raw body)`. The key is the whole secret, `whsec_` included.
Compare in constant time and reject requests older than 5 minutes.

```php
$body = file_get_contents('php://input');
$timestamp = $_SERVER['HTTP_X_SHOP_TIMESTAMP'] ?? '';
$expected = 'v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
$valid = false;

foreach (explode(',', $_SERVER['HTTP_X_SHOP_SIGNATURE'] ?? '') as $signature) {
    $valid = hash_equals($expected, trim($signature)) || $valid;
}

if (! $valid || abs(time() - (int) $timestamp) > 300) {
    http_response_code(401);
    exit;
}
```

For 1C: compute HMAC-SHA256 of the UTF-8 bytes of `timestamp.body` with the secret as the key (the platform's
`HMACSHA256` or an external component), compare the hexadecimal string case-insensitively.

## Delivery rules

Answer with any `2xx` within 8 seconds. Redirects are not followed. A message is tried 7 times (after 1 and 5 minutes,
30 minutes, 2, 6 and 24 hours), then dropped. `410 Gone` switches the address off; `429` with `Retry-After` up to one
hour is honoured. Order of delivery is not guaranteed: order by `data.version` and `created_at`, and drop a repeated
`X-Shop-Delivery`.

## Body

```json
{"id": "uuid", "event": "order.created", "created_at": "2027-03-01T12:00:00+03:00", "api_version": 1,
 "shop": "https://shop.example", "data": {}}
```

New fields may be added within version 1; removing a field or changing its meaning needs a new version. Money is a string
with two decimals, quantities are integers, dates are ISO 8601.

### Events

- `order.created`, `order.status_changed`, `order.updated` — `data` is the order: `number`, `uuid`, `type`
  (`order`, `reservation`, `inquiry`), `status`, `payment_status`, `version`, `channel`, `created_at`, `updated_at`,
  `completed_at`, `paid_at`, `reserved_until`, `desired_date`, `delivery_method`, `payment_method`, `totals`
  (`items`, `delivery`, `promo_discount`, `auto_discount`, `manual_discount`, `points_discount`, `certificate`,
  `total`, `paid`, `returned`), `items` (`sku`, `name`, `variant`, `unit`, `quantity`, `returned_quantity`, `price`,
  `promo_discount`, `auto_discount`, `points_discount`, `total`, `components` for a bundle), `customer_id`,
  `has_company`, `tags` when tags are on.
  - `order.status_changed` also has `previous_status`.
  - A deleted order comes as `order.updated` with `{"number", "uuid", "deleted": true, "deleted_at"}`.
  - More than 500 lines, or a body over 256 KB: the first lines and `items_truncated: true`.
  - `customer` (`name`, `phone`, `email`, `delivery_address`, `comment`, `company`) only for an address with
    «Передавать контакты покупателей» switched on and the privacy policy flag set.
- `stock.changed` — `{"items": [{"sku", "stock", "reserved", "available", "tracked"}]}`, at most 200 units, the current
  figures (not the difference).
- `automation.fired` — the «webhook» action of a rule («Правила»). Sent when the rule runs, after the earlier actions of
  the rule, to the one address named in the action, whatever events and request types the address has selected (webhooks
  must be on and the address active). `data` has one of two shapes:
  - a rule about a request (new request, status, sum): `rule` (the name of the rule) plus the fields of the order above
    as they are at that moment, with the same limits; `customer` only for an address with «Передавать контакты
    покупателей» switched on and the privacy policy flag set. No `previous_status`. An order deleted while the rule was
    running is sent as the tombstone of `order.updated` with `rule`: `{"rule", "number", "uuid", "deleted": true,
    "deleted_at"}`;
  - the «low stock» rule: `{"rule": "…", "item": {"sku", "stock", "reserved", "available", "tracked"}}` — one message per
    unit.

  Rules about wholesale applications have no webhook action.
- `ping` — «Проверить».
