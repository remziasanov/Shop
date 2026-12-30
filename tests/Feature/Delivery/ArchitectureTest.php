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

it('lets only listed files reach order_deliveries, and only OrderDeliveryRecorder write it (DL-12)', function (): void {
    // A write through a model variable, a relation or raw SQL cannot be told apart by a pattern. So every file that
    // names the model or the table, or takes the row through the relation of an order, is listed here. A new one needs
    // a look: it must read only.
    $reach = '/\\bOrderDelivery\\b|\\border_deliveries\\b|->delivery\\s*\\(\\s*\\)|(\\$(o|record|\\w*[Oo]rder)|->(order|record))(\\(\\))?\\??->delivery\\b'
        .'|(with|load|loadMissing|whereHas|has|setRelation|getRelation|relation)\\(\\s*\\[?\\s*[\'"]delivery[\'".]/';

    expect(sourcesMatching($reach))->toBe([
        'Filament/Resources/Orders/Pages/EditOrderContents.php',
        'Filament/Resources/Orders/Schemas/OrderInfolist.php',
        'Filament/Resources/Orders/Tables/OrdersTable.php',
        'Models/Order.php',
        'Models/OrderDelivery.php',
        'Services/Delivery/DeliveryAudit.php',
        'Services/Delivery/DeliveryNotice.php',
        'Services/Delivery/DeliveryPriceText.php',
        'Services/Delivery/OrderDeliveryRecorder.php',
        'Services/Delivery/Shipments/ShipmentService.php',
        'Services/Delivery/Shipments/ShipmentText.php',
        'Services/Demo/DemoDeliverySeeder.php',
        'Services/Orders/OrderDeliveryEditor.php',
    ]);

    // The plain forms of a write: through the model, its relation or the table.
    $write = '/OrderDelivery::(?:(?!;).)*?(::|->)(create|insert|insertOrIgnore|update|updateOrCreate|firstOrCreate|upsert|delete|destroy|save|forceFill|increment|decrement)\\s*\\('
        .'|new\\s+OrderDelivery\\b|delivery\\(\\)(?:(?!;).)*?->(create|createMany|save|update|updateOrCreate|firstOrCreate|upsert|delete|forceFill)\\s*\\('
        .'|delivery\\??->(save|saveQuietly|update|delete|forceFill|fill|push|touch)\\s*\\(|table\\(\\s*[\'"]order_deliveries'
        .'|(insert\\s+into|update|delete\\s+from)\\s+[`"]?order_deliveries/si';

    expect(sourcesMatching($write))->toBe(['Services/Delivery/OrderDeliveryRecorder.php']);

    // And in the listed readers no variable that holds the row is saved.
    $variable = '/\\$(row|delivery|orderDelivery)\\??->(save|saveQuietly|update|delete|forceDelete|forceFill|fill|push|touch|increment|decrement)\\s*\\(/';

    expect(array_values(array_intersect(sourcesMatching($reach), sourcesMatching($variable))))->toBe(['Services/Delivery/OrderDeliveryRecorder.php']);
});

it('prices no delivery in a view (DZ-02)', function (): void {
    $found = [];

    foreach (Finder::create()->files()->in(resource_path('views'))->name('*.php') as $file) {
        if (str_contains($file->getContents(), 'priceFor')) {
            $found[] = $file->getRelativePathname();
        }
    }

    expect($found)->toBe([]);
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
