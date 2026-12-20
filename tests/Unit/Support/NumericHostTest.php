<?php

declare(strict_types=1);

use App\Support\NumericHost;

it('recognises hosts that end in a number (WHATWG URL), D-213', function (string $host, bool $endsInNumber, bool $legacy): void {
    expect(NumericHost::endsInNumber($host))->toBe($endsInNumber)
        ->and(NumericHost::isLegacyNumeric($host))->toBe($legacy);
})->with([
    'canonical IPv4' => ['93.184.216.34', true, false],
    'canonical loopback' => ['127.0.0.1', true, false],
    'IPv6 literal' => ['::1', false, false],
    'bracketed IPv6 literal' => ['[::ffff:127.0.0.1]', false, false],
    'hex' => ['0x7f000001', true, true],
    'hex upper case' => ['0X7F000001', true, true],
    'hex dotted' => ['0x7f.1', true, true],
    'empty hex' => ['0x', true, true],
    'short form' => ['127.1', true, true],
    'single number' => ['2130706433', true, true],
    'octal' => ['0177.0.0.1', true, true],
    'zero-padded' => ['127.000.000.001', true, true],
    'five parts' => ['1.2.3.4.5', true, true],
    'numeric last label' => ['example.123', true, true],
    'hex last label' => ['img.0x1', true, true],
    'trailing dot' => ['127.1.', true, true],
    'ordinary name' => ['example.com', false, false],
    'digits inside a name' => ['1.2.3.4.nip-io.test', false, false],
    'hex-looking name label' => ['0x7f.example', false, false],
    'punycode' => ['xn--n1aalg.xn--p1ai', false, false],
]);
