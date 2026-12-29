<?php

declare(strict_types=1);

use App\Enums\ExchangeFormat;
use App\Enums\ExchangeRunState;
use App\Exceptions\ExchangeFileException;
use App\Models\ExchangeRun;
use App\Models\Import;
use App\Services\Integrations\Exchange\ExchangeFileInspector;
use App\Services\Integrations\Exchange\RemoteFileFetcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\ImportHarness;

afterEach(fn () => cleanExchangeFolders());

function fetchReason(string $url = 'https://files.example.com/stock.csv'): string
{
    try {
        $file = app(RemoteFileFetcher::class)->fetch($url, 'Authorization', 'Bearer top-secret');
        @unlink($file?->path ?? '');

        return 'ok';
    } catch (ExchangeFileException $e) {
        return $e->reason;
    }
}

it('sends the authorization header to the saved origin only (IX-03)', function (string $location, bool $sent): void {
    exchangeOn();
    Http::fake(fn (Request $request) => str_contains($request->url(), 'stock.csv')
        ? Http::response('', 302, ['Location' => $location])
        : Http::response('a;b'));

    expect(fetchReason())->toBe('ok');

    $requests = Http::recorded()->map(fn (array $pair): array => $pair[0]->header('Authorization'))->all();
    expect($requests[0])->toBe(['Bearer top-secret'])
        ->and($requests[1])->toBe($sent ? ['Bearer top-secret'] : []);
})->with([
    'the same origin' => ['/next.csv', true],
    'another host' => ['https://cdn.example.org/next.csv', false],
    'another port' => ['https://files.example.com:8443/next.csv', false],
]);

it('refuses a redirect to an internal address, a plain one and too many (IX-03)', function (string $location, string $reason): void {
    exchangeOn(dns: ['internal.example.com' => ['10.0.0.5']]);
    Http::fake(fn (Request $request) => Http::response('', 302, ['Location' => $location]));

    expect(fetchReason())->toBe($reason);
})->with([
    'private address' => ['https://internal.example.com/x', 'redirect_address'],
    'loopback' => ['https://127.0.0.1/x', 'redirect_address'],
    'plain http' => ['http://files.example.com/x', 'redirect_address'],
    'a loop' => ['https://files.example.com/again', 'redirects'],
]);

it('refuses internal and plain addresses before any request (IX-03)', function (string $url): void {
    exchangeOn(dns: ['internal.example.com' => ['192.168.1.1']]);
    Http::fake();

    expect(fetchReason($url))->toBe('address');
    Http::assertNothingSent();
})->with(['http://files.example.com/a', 'sftp://files.example.com/a', 'ftp://files.example.com/a', 'https://internal.example.com/a', 'https://localhost/a']);

it('refuses a file over the size limit and an empty one, leaving no temporary file (IX-03)', function (): void {
    exchangeOn(['exchange_max_mb' => 1]);
    Http::fakeSequence()
        ->push(str_repeat('a', 1024 * 1024 + 1))
        ->push('abc', 200, ['Content-Length' => (string) (5 * 1024 * 1024)])
        ->push('')
        ->push('x', 200, ['Content-Encoding' => 'gzip']);

    expect([fetchReason(), fetchReason(), fetchReason(), fetchReason()])->toBe(['too_big', 'too_big', 'empty', 'encoding'])
        ->and(glob(exchangeTestRoot().'/.tmp/*'))->toBe([]);
});

it('checks the archive of an xlsx before reading it (IX-03)', function (array $entries, ?string $reason): void {
    exchangeOn(['exchange_max_unpacked_mb' => 1]);
    $path = ImportHarness::zip($entries);

    try {
        app(ExchangeFileInspector::class)->assert($path, ExchangeFormat::Xlsx);
        expect($reason)->toBeNull();
    } catch (ExchangeFileException $e) {
        expect($e->reason)->toBe($reason);
    } finally {
        @unlink($path);
    }
})->with([
    'a workbook' => [['xl/workbook.xml' => 'x'], null],
    'no workbook' => [['a.txt' => 'x'], 'not_a_table'],
    'a bomb' => [['xl/workbook.xml' => str_repeat('0', 900_000)], 'not_a_table'],
    'too much unpacked' => [['xl/workbook.xml' => random_bytes(600_000), 'xl/b' => random_bytes(600_000)], 'not_a_table'],
    'a path outside' => [['xl/workbook.xml' => 'x', '../evil' => 'x'], 'not_a_table'],
    'too many entries' => [['xl/workbook.xml' => 'x'] + array_fill_keys(array_map(fn (int $n): string => 'f'.$n, range(1, 60)), 'x'), 'not_a_table'],
]);

it('tells the format by the content (IX-03)', function (string $format, string $body, bool $accepted): void {
    exchangeOn();
    $source = csvSource(['format' => $format]);
    Http::fake(fn () => Http::response($body, 200, ['Content-Type' => 'text/csv']));

    exchangeCheck($source);

    expect(ExchangeRun::query()->where('message_key', 'integrations.exchange.errors.wrong_format')->exists())->toBe(! $accepted)
        ->and(Import::query()->exists())->toBeFalse();
})->with([
    'html instead of csv' => ['csv', '<html></html>', false],
    'text instead of xlsx' => ['xlsx', 'a;b', false],
    'binary instead of csv' => ['csv', "a\0b", false],
    'text instead of commerceml' => ['commerceml', 'a;b', false],
]);

it('keeps the address and the header out of the journal and the log (NF-177)', function (): void {
    exchangeOn();
    $source = csvSource(['url' => 'https://files.example.com/stock.csv?key=hidden-key', 'auth_header_name' => 'X-Api-Key', 'auth_header_value' => 'top-secret']);
    $logged = [];
    Log::listen(function ($message) use (&$logged): void {
        $logged[] = $message->message.json_encode($message->context);
    });
    Http::fake(fn () => throw new RuntimeException('cURL error 7: https://files.example.com/stock.csv?key=hidden-key'));

    exchangeCheck($source);

    $run = ExchangeRun::query()->sole();
    expect($run->state)->toBe(ExchangeRunState::Failed)
        ->and($run->message_key)->toBe('integrations.exchange.errors.unreachable')
        ->and(implode('', $logged))->not->toContain('hidden-key')->not->toContain('top-secret')
        ->and(json_encode($source->refresh()))->not->toContain('hidden-key')->not->toContain('top-secret');
});

// The fake transport never reports progress: the fake hands the callback of the real request the figures itself.
it('stops a download that grows over the limit without a Content-Length (IX-03, IX-13)', function (): void {
    exchangeOn(['exchange_max_mb' => 1]);
    $answers = [];
    Http::fake(function (Request $request, array $options) use (&$answers): never {
        $answers = [$options['progress'](0, 1024 * 1024), $options['progress'](0, 1024 * 1024 + 1), $options['progress'](0, 10)];

        throw new ConnectionException('cURL error 42: Callback aborted');
    });

    expect(fetchReason())->toBe('too_big')
        ->and($answers)->toBe([0, 1, 1])
        ->and(glob(exchangeTestRoot().'/.tmp/*'))->toBe([]);
});
