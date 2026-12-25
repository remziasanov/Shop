<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/*
 * NF-137: one place prices a delivery method and one class writes `order_deliveries`. Checked over the sources of app/.
 */

/** @return list<string> files of app/ (relative paths) whose code matches */
function sourcesMatching(string $pattern): array
{
    $found = [];

    foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
        // Comments may mention anything.
        $code = implode('', array_map(
            fn (PhpToken $token): string => $token->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $token->text,
            PhpToken::tokenize($file->getContents()),
        ));

        if (preg_match($pattern, $code) === 1) {
            $found[] = str_replace('\\', '/', $file->getRelativePathname());
        }
    }

    sort($found);

    return $found;
}

it('calls DeliveryOption::priceFor() from DeliveryPricing only (DZ-02)', function (): void {
    expect(sourcesMatching('/(->|::)\s*priceFor\s*\(/'))->toBe(['Services/Delivery/DeliveryPricing.php']);
});

it('writes order_deliveries from OrderDeliveryRecorder only (DL-12)', function (): void {
    // A write through the model, its relation or the table name.
    $write = '/OrderDelivery::(query\(\)(?:(?!;).)*?->(create|insert|update|upsert|delete|save|forceFill)\b|create\b|insert\b|updateOrCreate\b|firstOrCreate\b|destroy\b)'
        .'|new\s+OrderDelivery\b|delivery\(\)->(create|save|update|delete)\b|delivery->(save|update|delete|forceFill|fill)\b'
        .'|table\(\s*[\'"]order_deliveries/s';

    expect(sourcesMatching($write))->toBe(['Services/Delivery/OrderDeliveryRecorder.php']);
});
