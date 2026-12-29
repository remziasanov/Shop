<?php

declare(strict_types=1);

namespace App\Services\Notifications\Messages;

use App\Enums\OrderType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Notifications\HtmlEscaper;
use App\Support\Money;
use App\Support\OrderDiscountLines;
use App\Support\OrderTenderLines;

/**
 * Base for Telegram messages about a request (NT-02). Every interpolated value is escaped.
 */
abstract class OrderMessage
{
    /** Visible characters of a message (Telegram allows 4096; the margin covers counting differences). */
    public const VISIBLE_LIMIT = 4000;

    /** Longest customer-provided single value (name, phone, item name) in characters. */
    private const VALUE_LIMIT = 200;

    abstract public function render(Order $order): string;

    /**
     * Admin URL of the request (absolute, from APP_URL).
     */
    public static function adminUrl(Order $order): string
    {
        return route('filament.admin.resources.orders.view', ['record' => $order->uuid]);
    }

    protected function e(string|int|float|null $value): string
    {
        return HtmlEscaper::e($value);
    }

    protected function heading(Order $order, string $titleKey): string
    {
        return '<b>'.$this->e(__($titleKey, [
            'type' => mb_strtolower($order->type->label()),
            'number' => $order->number,
        ])).'</b>';
    }

    /**
     * Heading, customer, items, totals and the admin link. The visible text never exceeds {@see self::VISIBLE_LIMIT}:
     * the items list is shortened ("…и ещё N поз."), the rest stays, and ready HTML is never cut.
     */
    protected function compose(Order $order, string $titleKey, bool $withStatus = false, ?string $doneLine = null, ?string $paymentLine = null, ?string $returnLine = null): string
    {
        $order->loadMissing('items');

        $head = [
            $this->heading($order, $titleKey),
            '',
            $this->e(__('notifications.telegram.customer')).': '.$this->e($this->clip($order->customer_name)),
            $this->e(__('notifications.telegram.phone')).': '.$this->e($this->clip($order->customer_phone)),
            // TM-14: the channel of the request (site, installed app, Telegram).
            $this->e(__('notifications.telegram.channel')).': '.$this->e($order->channel->label()),
        ];

        // CO-11: the company of the order.
        if (($company = $order->companyName()) !== null) {
            $head[] = $this->e(__('b2b.companies.notify.company')).': '.$this->e($this->clip($company));
        }

        // TS-01: the current status, so a redrawn message tells what happened.
        if ($withStatus) {
            $head[] = $this->e(__('telegram_staff.status_line')).': <b>'.$this->e($order->status->label($order->type)).'</b>';
        }

        // RT-21: «Возврат: частичный · 1 200 ₽».
        if ($returnLine !== null) {
            $head[] = $this->e($returnLine);
        }

        if ($paymentLine !== null) {
            $head[] = $this->e(__('telegram_staff.payment_line')).': <b>'.$this->e($paymentLine).'</b>';
        }

        $tail = [];

        if ($order->total !== null) {
            $tail[] = '';

            // PM-18: the promo code and the discount are in the message.
            foreach (OrderDiscountLines::for($order) as $discountLine) {
                $tail[] = $this->e($discountLine['label']).': '.$this->e($discountLine['value']);
            }

            $tail[] = $this->e(__('notifications.telegram.total')).': <b>'.$this->e(Money::format(Money::fromRubles($order->total))).'</b>';

            foreach (OrderTenderLines::for($order) as $tenderLine) {
                $tail[] = $this->e($tenderLine['label']).': '.$this->e($tenderLine['value']);
            }
        }

        if ($order->type === OrderType::Reservation && $order->reserved_until !== null) {
            $tail[] = $this->e(__('notifications.telegram.reserved_until')).': '.$this->e($order->reserved_until->format('d.m.Y H:i'));
        }

        $tail[] = '';
        $tail[] = '<a href="'.$this->e(self::adminUrl($order)).'">'.$this->e(__('notifications.telegram.open')).'</a>';

        // TS-03: «Подтвердил Иванов 14:32».
        if ($doneLine !== null) {
            $tail[] = '';
            $tail[] = $this->e($doneLine);
        }

        $itemLines = [];

        if ($order->items->isNotEmpty()) {
            $itemLines[] = '';
            $itemLines[] = '<b>'.$this->e(__('notifications.telegram.items')).'</b>';

            $budget = self::VISIBLE_LIMIT - self::visibleLength(implode("\n", [...$head, ...$itemLines, ...$tail])) - 1;
            $lines = $order->items->map(fn (OrderItem $item): string => '• '.$this->e($this->clip($item->displayName())).' × '.$this->e($item->qty).$this->itemPrice($item)
                .implode('', array_map(fn (string $part): string => "\n    – ".$this->e($this->clip($part)), $order->partLines($item))))->all();
            $total = array_sum(array_map(fn (string $line): int => self::visibleLength($line) + 1, $lines));
            $shown = 0;

            if ($total <= $budget) {
                $shown = count($lines);
            } else {
                $used = 0;

                foreach ($lines as $index => $line) {
                    $moreLine = $this->e(__('notifications.telegram.more_items', ['count' => count($lines) - $index]));
                    $used += self::visibleLength($line) + 1;

                    if ($used + self::visibleLength($moreLine) + 1 > $budget) {
                        break;
                    }

                    $shown = $index + 1;
                }
            }

            array_push($itemLines, ...array_slice($lines, 0, $shown));

            if ($shown < count($lines)) {
                $itemLines[] = $this->e(__('notifications.telegram.more_items', ['count' => count($lines) - $shown]));
            }
        }

        return implode("\n", [...$head, ...$itemLines, ...$tail]);
    }

    /**
     * Length Telegram counts: the text after tags are removed and entities decoded, in UTF-16 code units
     * (a character outside the BMP, such as an emoji, counts as two).
     */
    public static function visibleLength(string $html): int
    {
        return self::utf16Length(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public static function utf16Length(string $text): int
    {
        return intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /**
     * Cuts plain text to at most $units UTF-16 code units without splitting a character.
     */
    public static function cutUtf16(string $text, int $units): string
    {
        $result = '';
        $used = 0;

        foreach (mb_str_split($text) as $char) {
            $width = self::utf16Length($char);

            if ($used + $width > $units) {
                break;
            }

            $result .= $char;
            $used += $width;
        }

        return $result;
    }

    /**
     * Cuts a raw (not yet escaped) value, so no entity or tag is ever split.
     */
    private function clip(?string $value): string
    {
        $value = (string) $value;

        return mb_strlen($value) > self::VALUE_LIMIT ? mb_substr($value, 0, self::VALUE_LIMIT - 1).'…' : $value;
    }

    private function itemPrice(OrderItem $item): string
    {
        if ($item->total === null) {
            return '';
        }

        return ' — '.$this->e(Money::format(Money::fromRubles($item->total)));
    }
}
