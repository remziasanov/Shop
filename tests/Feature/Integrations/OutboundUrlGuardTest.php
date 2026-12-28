<?php

declare(strict_types=1);

use App\Enums\OutboundUrlProblem;
use App\Exceptions\OutboundUrlException;
use App\Services\Import\HostResolver;
use App\Services\Integrations\OutboundUrlGuard;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeHostResolver;

/**
 * @param  array<string, list<string>>  $hosts
 */
function guardFor(array $hosts = []): OutboundUrlGuard
{
    return new OutboundUrlGuard(new FakeHostResolver($hosts));
}

function refusal(OutboundUrlGuard $guard, string $url): ?OutboundUrlProblem
{
    try {
        $guard->check($url);
    } catch (OutboundUrlException $e) {
        return $e->problem;
    }

    return null;
}

beforeEach(function (): void {
    config(['app.url' => 'https://www.shop.example', 'shop.extra_hosts' => ['old.shop.example']]);
});

it('accepts a public https address on port 443 or 1024-65535 and pins it (D-395)', function (string $url, int $port): void {
    $target = guardFor(['hooks.example.com' => ['93.184.216.34'], 'xn--e1afmkfd.xn--p1ai' => ['93.184.216.34']])->check($url);

    expect($target->port)->toBe($port)
        ->and(parse_url($target->url, PHP_URL_HOST))->toBe($target->host)
        ->and($target->curlOptions())->toBe([CURLOPT_RESOLVE => [$target->host.':'.$port.':93.184.216.34']])
        ->and($target->httpOptions())->toMatchArray(['proxy' => '', 'verify' => true, 'allow_redirects' => false]);
})->with([
    ['https://hooks.example.com/path?key=1', 443],
    ['https://hooks.example.com:8443/path', 8443],
    ['https://hooks.example.com:1024', 1024],
    'trailing dot' => ['https://hooks.example.com./x', 443],
    'trailing dot and port' => ['https://HOOKS.example.com.:8443/x?a=1', 8443],
    'idn with a trailing dot' => ['https://пример.рф./x', 443],
]);

it('requests the very host it pinned, so the pin always applies (WH-06, rebinding)', function (string $url): void {
    Http::fake(['*' => Http::response('', 200)]);
    $options = [];
    Http::globalMiddleware(function (callable $handler) use (&$options): Closure {
        return function ($request, array $sent) use ($handler, &$options) {
            $options[] = [$request->getUri()->getHost(), $sent['curl'][CURLOPT_RESOLVE] ?? []];

            return $handler($request, $sent);
        };
    });
    $target = guardFor()->check($url);

    Http::withOptions($target->httpOptions())->post($target->url, []);

    expect($options)->toHaveCount(1);
    [$host, $pins] = $options[0];
    expect($pins)->toHaveCount(1)->and(explode(':', $pins[0])[0])->toBe($host)->and($host)->not->toEndWith('.');
})->with([
    'https://hooks.example.com./x',
    'https://пример.рф./x',
]);

it('refuses other addresses at save and at send (WH-06)', function (string $url, OutboundUrlProblem $problem): void {
    expect(refusal(guardFor(['private.example.com' => ['10.0.0.5'], 'mixed.example.com' => ['93.184.216.34', '127.0.0.1'], 'none.example.com' => []]), $url))->toBe($problem);
})->with([
    'http' => ['http://hooks.example.com/', OutboundUrlProblem::Scheme],
    'ftp' => ['ftp://hooks.example.com/', OutboundUrlProblem::Scheme],
    'credentials' => ['https://user:pass@hooks.example.com/', OutboundUrlProblem::Credentials],
    'fragment' => ['https://hooks.example.com/#a', OutboundUrlProblem::Fragment],
    'port 80' => ['https://hooks.example.com:80/', OutboundUrlProblem::Port],
    'port 22' => ['https://hooks.example.com:22/', OutboundUrlProblem::Port],
    'own host' => ['https://shop.example/hook', OutboundUrlProblem::OwnHost],
    'own www twin' => ['https://www.shop.example/hook', OutboundUrlProblem::OwnHost],
    'own extra host' => ['https://old.shop.example/hook', OutboundUrlProblem::OwnHost],
    'localhost' => ['https://localhost:8443/', OutboundUrlProblem::OwnHost],
    'localhost subdomain' => ['https://a.localhost/', OutboundUrlProblem::OwnHost],
    'private name' => ['https://private.example.com/', OutboundUrlProblem::Blocked],
    'one private of two' => ['https://mixed.example.com/', OutboundUrlProblem::Blocked],
    'unknown name' => ['https://none.example.com/', OutboundUrlProblem::DnsFailed],
    'loopback literal' => ['https://127.0.0.1/', OutboundUrlProblem::Blocked],
    'link local' => ['https://169.254.169.254/', OutboundUrlProblem::Blocked],
    'ipv6 loopback' => ['https://[::1]/', OutboundUrlProblem::Blocked],
    'mapped' => ['https://[::ffff:10.0.0.1]/', OutboundUrlProblem::Blocked],
    'unique local' => ['https://[fd00::1]/', OutboundUrlProblem::Blocked],
    'carrier grade nat' => ['https://100.64.0.1/', OutboundUrlProblem::Blocked],
    'hex' => ['https://0x7f000001/', OutboundUrlProblem::Invalid],
    'short' => ['https://127.1/', OutboundUrlProblem::Invalid],
    'decimal' => ['https://2130706433/', OutboundUrlProblem::Invalid],
    'octal' => ['https://0177.0.0.1/', OutboundUrlProblem::Invalid],
    'encoded' => ['https://127%2e0%2e0%2e1/', OutboundUrlProblem::Invalid],
    'space' => ['https://hooks.example.com/a b', OutboundUrlProblem::Invalid],
    'no host' => ['https:///a', OutboundUrlProblem::Invalid],
    'too long' => ['https://hooks.example.com/'.str_repeat('a', 2048), OutboundUrlProblem::Invalid],
]);

it('checks again at send: a name that moved to an internal address is refused and the pin follows the check (rebinding)', function (): void {
    $resolver = new class implements HostResolver
    {
        /** @var list<list<string>> */
        public array $answers = [['93.184.216.34'], ['10.0.0.1']];

        public function resolve(string $host): array
        {
            return array_shift($this->answers) ?? ['10.0.0.1'];
        }
    };
    $guard = new OutboundUrlGuard($resolver);

    $saved = $guard->check('https://hooks.example.com/');

    expect($saved->curlOptions()[CURLOPT_RESOLVE])->toBe(['hooks.example.com:443:93.184.216.34'])
        ->and(refusal($guard, 'https://hooks.example.com/'))->toBe(OutboundUrlProblem::Blocked);
});

it('never follows a redirect by itself and refuses an internal redirect target when it is checked', function (): void {
    Http::fake(['https://hooks.example.com/*' => Http::response('', 302, ['Location' => 'https://10.0.0.1/'])]);
    $guard = guardFor();
    $target = $guard->check('https://hooks.example.com/a');

    $response = Http::withOptions($target->httpOptions())->post($target->url, []);

    expect($response->status())->toBe(302)
        ->and(refusal($guard, $response->header('Location')))->toBe(OutboundUrlProblem::Blocked);
    Http::assertSentCount(1);
});

it('has a message for every problem', function (): void {
    foreach (OutboundUrlProblem::cases() as $problem) {
        expect($problem->message())->not->toContain('integrations.');
    }
});
