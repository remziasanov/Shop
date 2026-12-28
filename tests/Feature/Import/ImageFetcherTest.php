<?php

declare(strict_types=1);

use App\Exceptions\ImageFetchException;
use App\Services\Import\DnsHostResolver;
use App\Services\Import\HostResolver;
use App\Services\Import\ImageFetcher;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeHostResolver;
use Tests\Support\ImportHarness;

beforeEach(function () {
    $this->target = sys_get_temp_dir().'/fetch-'.bin2hex(random_bytes(4)).'.img';
    $this->bind = function (array $map = []): ImageFetcher {
        app()->instance(HostResolver::class, new FakeHostResolver($map));

        return app(ImageFetcher::class);
    };
});

afterEach(function () {
    @unlink($this->target);
});

function jpegResponse(?string $bytes = null, array $headers = []): PendingRequest|PromiseInterface
{
    return Http::response($bytes ?? ImportHarness::jpeg(), 200, $headers + ['Content-Type' => 'image/jpeg']);
}

it('classifies public and non-public addresses', function (string $ip, bool $public) {
    expect(ImageFetcher::isPublicAddress($ip))->toBe($public);
})->with([
    'public v4' => ['93.184.216.34', true],
    'public v4 b' => ['8.8.8.8', true],
    'loopback' => ['127.0.0.1', false],
    'loopback range' => ['127.255.0.9', false],
    'zero net' => ['0.0.0.0', false],
    'zero net b' => ['0.1.2.3', false],
    'private 10' => ['10.0.0.5', false],
    'private 172' => ['172.16.5.5', false],
    'private 172 edge' => ['172.31.255.255', false],
    'public 172' => ['172.32.0.1', true],
    'private 192' => ['192.168.1.1', false],
    'cgnat' => ['100.64.0.1', false],
    'cgnat end' => ['100.127.255.255', false],
    'link-local metadata' => ['169.254.169.254', false],
    'multicast' => ['224.0.0.1', false],
    'reserved' => ['240.0.0.1', false],
    'broadcast' => ['255.255.255.255', false],
    'test-net' => ['192.0.2.10', false],
    'v6 loopback' => ['::1', false],
    'v6 unspecified' => ['::', false],
    'v6 unique local' => ['fc00::1', false],
    'v6 unique local fd' => ['fd12:3456::1', false],
    'v6 link-local' => ['fe80::1', false],
    'v6 multicast' => ['ff02::1', false],
    'v4-mapped loopback' => ['::ffff:127.0.0.1', false],
    'v4-mapped private' => ['::ffff:10.0.0.1', false],
    'v4-mapped hex' => ['::ffff:a00:1', false],
    'v4-mapped public' => ['::ffff:8.8.8.8', true],
    'v4-compatible loopback' => ['::127.0.0.1', false],
    '6to4 private' => ['2002:0a00:0001::1', false],
    'documentation' => ['2001:db8::1', false],
    'public v6' => ['2606:4700:4700::1111', true],
    'garbage' => ['not-an-ip', false],
]);

it('downloads an image from a public host', function () {
    Http::fake(['https://img.test/*' => jpegResponse()]);

    ($this->bind)()->fetch('https://img.test/a.jpg', $this->target);

    expect(getimagesize($this->target)[2])->toBe(IMAGETYPE_JPEG);
    Http::assertSentCount(1);
});

it('blocks hosts that resolve to non-public addresses without sending a request', function (string $ip) {
    Http::fake();

    expect(fn () => ($this->bind)(['evil.test' => [$ip]])->fetch('http://evil.test/a.jpg', $this->target))
        ->toThrow(ImageFetchException::class);

    Http::assertNothingSent();
    expect(file_exists($this->target))->toBeFalse();
})->with(['127.0.0.1', '10.0.0.5', '169.254.169.254', '::1', '192.168.0.1', '::ffff:127.0.0.1', 'fc00::5']);

it('blocks a host when any of its addresses is private', function () {
    Http::fake();

    expect(fn () => ($this->bind)(['mixed.test' => ['93.184.216.34', '10.0.0.5']])->fetch('http://mixed.test/a.jpg', $this->target))
        ->toThrow(ImageFetchException::class);

    Http::assertNothingSent();
});

it('blocks IP literals and unsupported schemes', function (string $url) {
    Http::fake();

    expect(fn () => ($this->bind)()->fetch($url, $this->target))->toThrow(ImageFetchException::class);

    Http::assertNothingSent();
})->with([
    'http://127.0.0.1/a.jpg',
    'http://[::1]/a.jpg',
    'http://169.254.169.254/latest/meta-data',
    'http://0.0.0.0/a.jpg',
    'file:///etc/passwd',
    'ftp://img.test/a.jpg',
    'gopher://img.test/',
    'http://user:pass@img.test/a.jpg',
    'img.test/a.jpg',
    '',
    'http://img.test/a b.jpg',
]);

it('blocks a redirect to a private address', function () {
    Http::fake([
        'http://img.test/*' => Http::response('', 302, ['Location' => 'http://internal.test/secret.jpg']),
        'http://internal.test/*' => jpegResponse(),
    ]);

    expect(fn () => ($this->bind)(['internal.test' => ['10.0.0.5']])->fetch('http://img.test/a.jpg', $this->target))
        ->toThrow(ImageFetchException::class);

    Http::assertSentCount(1);
});

it('blocks a redirect to a loopback IP literal and to another scheme', function (string $location) {
    Http::fake(['http://img.test/*' => Http::response('', 301, ['Location' => $location])]);

    expect(fn () => ($this->bind)()->fetch('http://img.test/a.jpg', $this->target))->toThrow(ImageFetchException::class);

    Http::assertSentCount(1);
})->with(['http://127.0.0.1:8080/x.jpg', 'file:///etc/passwd', 'http://[::1]/x']);

it('follows up to three redirects, relative ones included, and re-validates every hop', function () {
    Http::fake([
        'http://img.test/a.jpg' => Http::response('', 302, ['Location' => '/b.jpg']),
        'http://img.test/b.jpg' => Http::response('', 301, ['Location' => 'https://cdn.test/c.jpg']),
        'https://cdn.test/c.jpg' => jpegResponse(),
    ]);

    ($this->bind)()->fetch('http://img.test/a.jpg', $this->target);

    expect(file_exists($this->target))->toBeTrue();
    Http::assertSentCount(3);
});

it('gives up after more than three redirects', function () {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'http://img.test/next.jpg'])]);

    expect(fn () => ($this->bind)()->fetch('http://img.test/a.jpg', $this->target))->toThrow(ImageFetchException::class);

    Http::assertSentCount(4);
});

it('requests the original URL (the pin only affects name resolution)', function () {
    Http::fake(['*' => jpegResponse()]);

    ($this->bind)(['img.test' => ['93.184.216.34']])->fetch('https://img.test:8443/a.jpg', $this->target);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://img.test:8443/a.jpg');
});

it('requests a punycode host for a non-ASCII domain, keeping port, path and query, without a deprecation', function () {
    Http::fake(['*' => jpegResponse()]);
    $deprecations = [];
    $previous = set_error_handler(function (int $level, string $message) use (&$deprecations): bool {
        if (in_array($level, [E_DEPRECATED, E_USER_DEPRECATED], true)) {
            $deprecations[] = $message;
        }

        return true;
    });

    try {
        ($this->bind)()->fetch('https://фото.рф:8443/dir/a.jpg?size=1', $this->target);
    } finally {
        set_error_handler($previous);
    }

    Http::assertSent(fn (Request $request) => $request->url() === 'https://xn--n1aalg.xn--p1ai:8443/dir/a.jpg?size=1');
    expect($deprecations)->toBe([]);
});

it('still blocks a non-ASCII domain that resolves to a private address', function () {
    Http::fake();

    expect(fn () => ($this->bind)(['xn--n1aalg.xn--p1ai' => ['10.0.0.5']])->fetch('https://фото.рф/a.jpg', $this->target))
        ->toThrow(ImageFetchException::class);
    Http::assertNothingSent();
});

it('refuses a host that IDNA would turn into URL delimiters, and sends nothing (D-212)', function (string $url) {
    Http::fake();

    // A resolver that answers a public address for any name, as an attacker-owned zone would.
    expect(fn () => ($this->bind)()->fetch($url, $this->target))->toThrow(ImageFetchException::class);
    Http::assertNothingSent();
})->with([
    'full-width slash' => ["http://127.0.0.1\u{FF0F}.attacker.test/a.jpg"],
    'full-width hash' => ["http://169.254.169.254\u{FF03}.attacker.test/a.jpg"],
    'full-width question mark' => ["http://10.0.0.5\u{FF1F}.attacker.test/a.jpg"],
    'full-width colon and slash' => ["http://127.0.0.1\u{FF1A}8080\u{FF0F}.attacker.test/a.jpg"],
    'full-width at' => ["http://127.0.0.1\u{FF20}x.attacker.test/a.jpg"],
    'ideographic full stops in an IP' => ["http://127\u{3002}0\u{3002}0\u{3002}1/a.jpg"],
    'userinfo' => ['http://user:pass@img.test/a.jpg'],
    'userinfo with a non-ASCII host' => ["http://user@\u{0444}\u{043E}\u{0442}\u{043E}.\u{0440}\u{0444}/a.jpg"],
    'port out of range' => ['http://img.test:99999/a.jpg'],
]);

it('refuses a host in a legacy numeric form that curl would read as another IPv4 address, and sends nothing (D-213)', function (string $url) {
    Http::fake();

    // The resolver answers a public address for any name, as an attacker-owned zone would; curl would still connect to
    // the address it reads from the numeric host itself (127.0.0.1 for all of the loopback forms below).
    expect(fn () => ($this->bind)()->fetch($url, $this->target))
        ->toThrow(ImageFetchException::class, __('import_process.fetch.invalid_url'));
    Http::assertNothingSent();
})->with([
    'hex' => ['http://0x7f000001/a.jpg'],
    'hex upper case' => ['http://0X7F000001/a.jpg'],
    'hex dotted' => ['http://0x7f.1/a.jpg'],
    'short form' => ['http://127.1/a.jpg'],
    'short form with a trailing dot' => ['http://127.1./a.jpg'],
    'single decimal number' => ['http://2130706433/a.jpg'],
    'octal' => ['http://0177.0.0.1/a.jpg'],
    'zero-padded' => ['http://127.000.000.001/a.jpg'],
    'five parts' => ['http://1.2.3.4.5/a.jpg'],
    'numeric last label' => ['https://img.example.123/a.jpg'],
    'hex last label' => ['https://img.0x1/a.jpg'],
    'with a port' => ['http://0x7f000001:8080/a.jpg'],
]);

it('refuses a percent-encoded or otherwise unusual host that curl would decode around the IP pin (SEC2-02)', function (string $url) {
    Http::fake();

    expect(fn () => ($this->bind)()->fetch($url, $this->target))
        ->toThrow(ImageFetchException::class, __('import_process.fetch.invalid_url'));
    Http::assertNothingSent();
})->with([
    'percent-encoded dots' => ['http://127%2e0%2e0%2e1/a.jpg'],
    'percent-encoded name' => ['http://img%2etest/a.jpg'],
    'percent-encoded letter' => ['http://%69mg.test/a.jpg'],
    'percent sign alone' => ['http://img%.test/a.jpg'],
    'backslash' => ['http://img\\test/a.jpg'],
    'exclamation mark' => ['http://img!.test/a.jpg'],
]);

it('still fetches from a host with an underscore (SEC2-02)', function () {
    Http::fake(['*' => jpegResponse()]);

    ($this->bind)()->fetch('https://cdn_1.img-test.example/a.jpg', $this->target);

    Http::assertSentCount(1);
});

it('still fetches from a canonical public IP literal and a name that only contains digits (D-213)', function (string $url) {
    Http::fake(['*' => jpegResponse()]);

    ($this->bind)()->fetch($url, $this->target);

    Http::assertSentCount(1);
})->with([
    'public IPv4 literal' => ['http://93.184.216.34/a.jpg'],
    'digits inside a name' => ['https://1.2.3.4.nip-io.test/a.jpg'],
    'hex-looking first label' => ['https://0x7f.example.com/a.jpg'],
]);

it('does not resolve a legacy numeric host through the system DNS (D-213)', function () {
    $resolver = new DnsHostResolver;

    expect($resolver->resolve('0x7f000001'))->toBe([])
        ->and($resolver->resolve('127.1'))->toBe([])
        ->and($resolver->resolve('2130706433'))->toBe([])
        ->and($resolver->resolve('93.184.216.34'))->toBe(['93.184.216.34']);
});

it('requests exactly the punycode host that was checked for an ordinary IDN', function () {
    Http::fake(['*' => jpegResponse()]);

    ($this->bind)()->fetch("https://\u{0424}\u{041E}\u{0422}\u{041E}.\u{0440}\u{0444}./dir/\u{0444}.jpg", $this->target);

    Http::assertSent(fn (Request $request) => parse_url($request->url(), PHP_URL_HOST) === 'xn--n1aalg.xn--p1ai');
});

it('requests the pinned host without its trailing dot, so curl cannot resolve the name again (D-213, rebinding)', function () {
    $sent = [];
    Http::globalMiddleware(function (callable $handler) use (&$sent): Closure {
        return function ($request, array $options) use ($handler, &$sent) {
            $sent[] = [(string) $request->getUri(), $options['curl'][CURLOPT_RESOLVE] ?? []];

            return $handler($request, $options);
        };
    });
    Http::fake(['*' => jpegResponse()]);

    ($this->bind)(['img.test' => ['93.184.216.34']])->fetch('https://img.test.:8443/a.jpg', $this->target);

    expect($sent)->toBe([['https://img.test:8443/a.jpg', ['img.test:8443:93.184.216.34']]]);
});

it('builds request options the real Guzzle curl handler accepts (no CURLOPT_PROXY in the curl option)', function () {
    // The options ImageFetcher really passes (captured below the Http facade) go through Guzzle's own curl option
    // handling: CurlFactory::create() builds the easy handle and validates them, but nothing is sent (no network).
    $captured = [];
    Http::globalMiddleware(function (callable $handler) use (&$captured): callable {
        return function ($request, array $options) use ($handler, &$captured) {
            $captured[] = [$request, $options];

            return $handler($request, $options);
        };
    });
    Http::fake(['*' => jpegResponse()]);

    ($this->bind)(['real.test' => ['93.184.216.34']])->fetch('http://real.test/a.jpg', $this->target);

    expect($captured)->toHaveCount(1);
    [$request, $options] = $captured[0];
    expect($options['curl'])->toHaveKey(CURLOPT_RESOLVE);

    $factory = new CurlFactory(1);
    $easy = $factory->create($request, $options);
    $factory->release($easy);

    // Reaching this line means no InvalidArgumentException: the curl option holds no Guzzle-managed constant.
    expect($options['curl'])->not->toHaveKey(CURLOPT_PROXY);
})->skip(fn () => ! extension_loaded('curl'), 'needs ext-curl');

it('rejects non-image content types, svg and bodies that are not images', function (string $type, string $body) {
    Http::fake(['*' => Http::response($body, 200, ['Content-Type' => $type])]);

    expect(fn () => ($this->bind)()->fetch('http://img.test/a.jpg', $this->target))->toThrow(ImageFetchException::class);

    expect(file_exists($this->target))->toBeFalse();
})->with([
    'html' => ['text/html', '<html></html>'],
    'svg' => ['image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg"/>'],
    'octet' => ['application/octet-stream', 'GIF89a'],
    'fake image' => ['image/jpeg', 'definitely not an image'],
    'empty' => ['image/jpeg', ''],
]);

it('rejects images over 10 MB', function () {
    Http::fake(['*' => Http::response(str_repeat('a', ImageFetcher::MAX_BYTES + 10), 200, ['Content-Type' => 'image/jpeg'])]);

    expect(fn () => ($this->bind)()->fetch('http://img.test/a.jpg', $this->target))
        ->toThrow(ImageFetchException::class, '10');

    expect(file_exists($this->target))->toBeFalse();
});

it('rejects a declared Content-Length over 10 MB', function () {
    Http::fake(['*' => Http::response(ImportHarness::jpeg(), 200, ['Content-Type' => 'image/jpeg', 'Content-Length' => (string) (ImageFetcher::MAX_BYTES + 1)])]);

    expect(fn () => ($this->bind)()->fetch('http://img.test/a.jpg', $this->target))->toThrow(ImageFetchException::class);
});

it('retries once after a server error', function () {
    Http::fake(['*' => Http::sequence()->push('', 503)->push(ImportHarness::jpeg(), 200, ['Content-Type' => 'image/jpeg'])]);

    ($this->bind)()->fetch('http://img.test/a.jpg', $this->target);

    Http::assertSentCount(2);
    expect(file_exists($this->target))->toBeTrue();
});

it('retries once after a connection error', function () {
    Http::fake(['*' => Http::sequence()->pushFailedConnection()->push(ImportHarness::jpeg(), 200, ['Content-Type' => 'image/jpeg'])]);

    ($this->bind)()->fetch('http://img.test/b.jpg', $this->target);

    Http::assertSentCount(2);
});

it('fails after the single retry of a server error', function () {
    Http::fake(['*' => Http::response('', 500)]);

    expect(fn () => ($this->bind)()->fetch('http://img.test/a.jpg', $this->target))->toThrow(ImageFetchException::class);

    Http::assertSentCount(2);
});

it('does not retry client errors', function () {
    Http::fake(['*' => Http::response('', 404)]);

    expect(fn () => ($this->bind)()->fetch('http://img.test/b.jpg', $this->target))->toThrow(ImageFetchException::class, '404');

    Http::assertSentCount(1);
});

it('fails with a safe message when the connection keeps failing', function () {
    Http::fake(['*' => fn () => throw new ConnectionException('cURL error 7: secret internal detail')]);

    expect(fn () => ($this->bind)()->fetch('http://img.test/c.jpg', $this->target))
        ->toThrow(fn (ImageFetchException $e) => expect($e->getMessage())->not->toContain('secret'));
});

it('fails when the host does not resolve', function () {
    Http::fake();

    expect(fn () => ($this->bind)(['nowhere.test' => []])->fetch('http://nowhere.test/a.jpg', $this->target))
        ->toThrow(ImageFetchException::class);
});
