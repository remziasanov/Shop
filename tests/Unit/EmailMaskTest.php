<?php

declare(strict_types=1);

use App\Services\Notifications\MailDeliveryException;
use App\Support\PiiMask;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;

it('masks every address inside free text (NF-15)', function (string $text, string $expected): void {
    expect(PiiMask::scrubEmails($text))->toBe($expected);
})->with([
    'smtp reply' => ['550 5.1.1 <user@example.com>: Recipient address rejected', '550 5.1.1 <u***@example.com>: Recipient address rejected'],
    'several' => ['RCPT <ivan@example.ru>, "x.y@mail.example.com". Bye', 'RCPT <i***@example.ru>, "x***@mail.example.com". Bye'],
    'key=value' => ['to=user@example.com, status=bounced', 't***@example.com, status=bounced'],
    'apostrophe in the name' => ["<o'brien@example.com>", '<o***@example.com>'],
    'in apostrophes' => ["address 'user@example.com' unknown", "address 'u***@example.com' unknown"],
    'quoted local part' => ['<"john doe"@example.com>', '<"***@example.com>'],
    'cyrillic' => ['получатель иван@почта.рф.', 'получатель и***@почта.рф'],
    'refused by the parser' => ['Email "john smith@example.com" does not comply with addr-spec of RFC 2822.', 'Email "j***@example.com" does not comply with addr-spec of RFC 2822.'],
    'unparsable' => ['Could not parse "Jo <jo@example.com" to a "Symfony\Component\Mime\Address" instance.', 'Could not parse "J***@example.com" to a "Symfony\Component\Mime\Address" instance.'],
    'broken encoding' => ["\xC3\x28 <user@example.com>", "\xC3\x28 <u***@example.com>"],
    'no address' => ['Connection timed out @ 25', 'Connection timed out @ 25'],
]);

it('masks the error of the address parser', function (): void {
    try {
        new Address('john smith@example.com');
        $this->fail('Expected an exception.');
    } catch (Exception $e) {
        $sanitized = MailDeliveryException::sanitize($e);
    }

    expect($sanitized)->toBeInstanceOf(MailDeliveryException::class)
        ->and($sanitized->getMessage())->toContain('RfcComplianceException')->not->toContain('john')->not->toContain('smith');
});

it('drops the chain and the trace arguments of a mail error', function (): void {
    $previous = ini_set('zend.exception_ignore_args', '0');
    $throw = fn (string $command): never => throw new TransportException('550 <secret.person@example.com>');

    try {
        $throw('secret@x.example');
    } catch (TransportException $e) {
        $sanitized = MailDeliveryException::sanitize($e);
    } finally {
        ini_set('zend.exception_ignore_args', (string) $previous);
    }

    expect((string) $sanitized)->not->toContain('secret')
        ->and($sanitized->getPrevious())->toBeNull()
        ->and($sanitized->getLine())->toBe($e->getLine())
        ->and(MailDeliveryException::sanitize($sanitized, anyAddress: true))->toBe($sanitized);
});

it('leaves other errors as they are unless any address has to go', function (): void {
    $error = new LogicException('template broke for user@example.com');

    expect(MailDeliveryException::sanitize($error))->toBe($error)
        ->and(MailDeliveryException::sanitize(new LogicException('broke'), anyAddress: true)->getMessage())->toBe('broke')
        ->and(MailDeliveryException::sanitize($error, anyAddress: true)->getMessage())->toBe('LogicException: template broke for u***@example.com');
});
