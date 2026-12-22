<?php

declare(strict_types=1);

use App\Services\Notifications\MailDeliveryException;
use App\Services\Notifications\ScrubbedException;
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
    'at sign inside quotes' => ['<"ivan@petrov"@example.com>', '<"***@example.com>'],
    'angle brackets inside quotes' => ['<"a<b>c"@example.com>', '<"***@example.com>'],
    'comment inside' => ['<ivan(comment)petrov@example.com>', '<i***@example.com>'],
    'comment first' => ['<(c)ivan@example.com>', '<(***@example.com>'],
    'anonymous class' => ['Call to undefined method class@anonymous::foo()', 'Call to undefined method class@anonymous::foo()'],
    'anonymous class with its file' => ["class@anonymous\0/app/x.php:3\$0 failed", "class@anonymous\0/app/x.php:3\$0 failed"],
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
        // Under a production php.ini the string shows no argument at all, so look at the frames themselves.
        ->and($e->getTrace()[0])->toHaveKey('args')
        ->and(array_column($sanitized->getTrace(), 'args'))->toBe([])
        ->and($sanitized->getPrevious())->toBeNull()
        ->and($sanitized->getLine())->toBe($e->getLine())
        ->and(MailDeliveryException::sanitize($sanitized, anyAddress: true))->toBe($sanitized);
});

it('leaves other errors as they are unless any address has to go', function (): void {
    $error = new LogicException('template broke for user@example.com');

    expect(MailDeliveryException::sanitize($error))->toBe($error)
        ->and(MailDeliveryException::sanitize(new LogicException('broke'), anyAddress: true)->getMessage())->toBe('broke');

    $sanitized = MailDeliveryException::sanitize($error, anyAddress: true);

    expect($sanitized)->toBeInstanceOf(ScrubbedException::class)
        ->and($sanitized->getMessage())->toBe('LogicException: template broke for u***@example.com')
        ->and(MailDeliveryException::sanitize($sanitized, anyAddress: true))->toBe($sanitized);
});

it('does not take a class or method name for an address', function (Throwable $error): void {
    expect(MailDeliveryException::sanitize($error, anyAddress: true))->toBe($error);
})->with([
    'controller action' => [new BadMethodCallException('Method App\\Http\\Controllers\\FooController@bar does not exist')],
    'anonymous class' => [new Error('Call to undefined method class@anonymous::foo()')],
    'MIME type guesser' => [new InvalidArgumentException('The "/tmp/x" file does not exist or is not readable.')],
]);

it('masks a long message quickly without the PCRE JIT', function (string $text): void {
    $jit = ini_get('pcre.jit');
    ini_set('pcre.jit', '0');

    try {
        $start = hrtime(true);
        $masked = PiiMask::scrubEmails($text);
        $seconds = (hrtime(true) - $start) / 1e9;
    } finally {
        ini_set('pcre.jit', (string) $jit);
    }

    expect($seconds)->toBeLessThan(2.0)->and(strlen($masked))->toBeLessThan(70_000)->not->toBe(0);
})->with([
    'parser phrases' => [str_repeat('Email "', 50_000).'@'],
    'quotes' => [str_repeat('"\\', 120_000).' @'],
    'apostrophes' => [str_repeat("a'", 180_000).' @'],
    'comments' => [str_repeat('a()', 120_000).' @'],
    'one token' => [str_repeat('a', 350_000).' @'],
]);

it('cuts an oversized message without leaving half of an address', function (): void {
    $masked = PiiMask::scrubEmails(str_repeat('x ', 32_760).'secret.person@example.com');

    expect($masked)->toEndWith(' [truncated]')->not->toContain('secret');
});
