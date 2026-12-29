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

it('reaches delivery services only from the namespace of the drivers, over all of app/ (DL-02)', function (): void {
    // Who else talks HTTP, and to whom: Telegram, IndexNow, the SMS provider, the photos of an import, webhooks.
    $known = [
        'Services/Delivery/Carriers/CarrierClient.php',
        'Services/Delivery/Hints/DadataClient.php',
        'Services/Import/ImageFetcher.php',
        'Services/Integrations/Exchange/RemoteFileFetcher.php',
        'Services/Integrations/Webhooks/WebhookSender.php',
        'Services/PhoneVerification/SmsAeroGateway.php',
        'Services/Seo/IndexNowClient.php',
        'Services/Telegram/TelegramClient.php',
    ];

    expect(sourcesMatching('/\\bHttp::|\\bcurl_(init|multi_init)\\b|GuzzleHttp\\\\Client\\b|file_get_contents\\(\\s*[\'"]https?:/'))->toBe($known);
});

it('writes shipments from the shipment services only (NF-137)', function (): void {
    // Saves through a model variable cannot be told apart by a pattern, so every file that has the model and writes
    // anything is listed here. A new one needs a look: it must not write a shipment.
    $writes = '/->(save|saveQuietly|update|delete|forceDelete|forceFill|fill|increment|decrement|touch|insert|insertOrIgnore|upsert|create)\\(/';
    $withModel = sourcesMatching('/use App\\\\Models\\\\Shipment;|namespace App\\\\Models;(?:(?!\\z).)*Shipment::class/s');
    $writers = array_values(array_intersect($withModel, sourcesMatching($writes)));

    // The three outside `Shipments` take a shipment as an argument and write other models.
    expect($writers)->toBe([
        'Services/Customers/CustomerNotificationService.php',
        'Services/Delivery/Shipments/ShipmentDemo.php',
        'Services/Delivery/Shipments/ShipmentFollowUps.php',
        'Services/Delivery/Shipments/ShipmentLabels.php',
        'Services/Delivery/Shipments/ShipmentNotifier.php',
        'Services/Delivery/Shipments/ShipmentService.php',
        'Services/Delivery/Shipments/ShipmentTracker.php',
        'Services/Demo/DemoDeliverySeeder.php',
        'Services/Telegram/CustomerTelegramNotifier.php',
    ]);
    // And no file writes through the model class or the table outside them.
    $static = '/Shipment::query\\(\\)(?:(?!;).)*?->(create|insert|update|upsert|delete)\\b|new\\s+Shipment\\b|Shipment::(create|insert)\\b|table\\(\\s*[\\\'"]shipments|(shipments\\(\\)|cardShipment|problemShipment)(?:(?!;).)*?->(save|update|delete|create|forceFill)\\b/s';

    expect(sourcesMatching($static))->each->toStartWith('Services/Delivery/Shipments/');
});
