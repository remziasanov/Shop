<?php

declare(strict_types=1);

use App\Models\ApiToken;
use App\Models\CompanyMember;
use App\Models\CreditAccount;
use App\Models\ExchangeSource;
use App\Models\WebhookEndpoint;
use Illuminate\Support\Facades\File;

/*
 * NF-177, NF-183: rules of the stage 36 code read from its sources. Those of the API are in Api/ArchitectureTest, of the
 * quick order (the cart only through CartService) in B2b/QuickOrder/CartTest, of `updated_at` in UpdatedAtRuleTest.
 */

/**
 * @param  list<string>  $directories  under app/
 * @return array<string, string> path under app/ => source
 */
function stage36Sources(array $directories): array
{
    $sources = [];

    foreach ($directories as $directory) {
        foreach (File::allFiles(app_path($directory)) as $file) {
            $sources[str_replace(app_path().'/', '', $file->getPathname())] = $file->getContents();
        }
    }

    return $sources;
}

it('sends a request only from the two classes that go through OutboundUrlGuard (NF-177)', function (): void {
    $senders = array_keys(array_filter(
        stage36Sources(['Services/Integrations', 'Services/Automation']),
        fn (string $code): bool => preg_match('/use Illuminate\\\\Support\\\\Facades\\\\Http;|use GuzzleHttp\\\\|\bcurl_init\(|\bfsockopen\(|\bfile_get_contents\(\s*[\'"]https?:/', $code) === 1,
    ));
    sort($senders);

    expect($senders)->toBe(['Services/Integrations/Exchange/RemoteFileFetcher.php', 'Services/Integrations/Webhooks/WebhookSender.php']);
});

it('counts the money of the new services without floating point (NF-180)', function (): void {
    foreach (stage36Sources(['Services/Integrations', 'Services/Automation', 'Services/B2b', 'Services/Customers/Companies']) as $file => $code) {
        // Two conversions that count nothing: an SQL sum of whole kopecks, which SQLite returns as a float, and the
        // number cell of the price list in Excel.
        $code = str_replace(['(int) round((float)', '(float) $item->price,'], '', $code);

        expect(preg_match('/\(float\)|floatval|\bfloat\s+\$(?!deadline)/', $code))->toBe(0, $file);
    }
});

it('keeps secrets, hashes and the terms of deferred payment out of mass assignment (NF-179)', function (): void {
    $guarded = [
        WebhookEndpoint::class => ['url', 'secret', 'previous_secret'],
        ApiToken::class => ['token_hash', 'token_prefix'],
        ExchangeSource::class => ['url', 'auth_header_value'],
        CompanyMember::class => ['invite_token_hash', 'invite_expires_at'],
        CreditAccount::class => ['credit_limit', 'term_days', 'is_active'],
    ];

    foreach ($guarded as $model => $columns) {
        expect(array_intersect((new $model)->getFillable(), $columns))->toBe([], $model);
    }
});

it('writes a token or invitation hash only from the classes that issue them (NF-177)', function (): void {
    $writers = fn (string $column): array => array_values(array_keys(array_filter(
        stage36Sources(['.']),
        fn (string $code): bool => preg_match("/'{$column}'\\s*=>\\s*(?!\\[|'hashed'|'encrypted'|null)/", $code) === 1,
    )));

    // `token_hash` also names columns of other features (Telegram links): the files that touch API tokens are asked.
    $apiWriters = array_values(array_filter($writers('token_hash'), fn (string $file): bool => str_contains((string) file_get_contents(app_path($file)), 'ApiToken')));

    expect($apiWriters)->not->toBeEmpty()->each->toContain('Services/Integrations/Api/')
        ->and($writers('invite_token_hash'))->each->toMatch('/SendCompanyInvitation|CompanyInvitationService/');
});
