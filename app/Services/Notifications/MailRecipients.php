<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Support\PiiMask;
use Symfony\Component\Mime\Email;

/**
 * The addresses this process has tried to send to (NF-15, D-226). An error that quotes the recipient is masked by the
 * exact address first: the pattern of `PiiMask` cannot recognise every legal form, such as a comment with spaces.
 * Filled by the `MessageSending` event, so it covers mailables, jobs and notifications. Memory only, never stored.
 */
final class MailRecipients
{
    /** The queue worker lives for under a minute; this only bounds a long console run. */
    private const LIMIT = 100;

    /** @var array<string, true> */
    private array $addresses = [];

    public function remember(Email $email): void
    {
        foreach ([...$email->getTo(), ...$email->getCc(), ...$email->getBcc()] as $address) {
            // The transport sends the encoded form (a punycode domain), so a server may quote either.
            foreach ([$address->getAddress(), $address->getEncodedAddress()] as $value) {
                unset($this->addresses[$value]);
                $this->addresses[$value] = true;
            }
        }

        $this->addresses = array_slice($this->addresses, -self::LIMIT, null, true);
    }

    public function mask(string $text): string
    {
        foreach (array_keys($this->addresses) as $address) {
            $text = str_ireplace((string) $address, PiiMask::email((string) $address), $text);
        }

        return $text;
    }
}
