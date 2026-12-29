<?php

declare(strict_types=1);

use App\Livewire\Storefront\QuickOrder;
use App\Models\Customer;
use App\Services\Access\ViewerContext;
use App\Services\Cart\QuickOrderParser;
use App\Services\Cart\QuickOrderPreview;
use App\Services\Cart\QuickOrderResolver;
use App\Settings\B2bSettings;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/**
 * @param  array<string, mixed>  $values
 */
function quickOrderOn(array $values = []): B2bSettings
{
    $settings = app(B2bSettings::class);

    foreach (['quick_order_enabled' => true, 'quick_order_seen' => true, ...$values] as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();

    return $settings;
}

function quickCustomer(array $attributes = []): Customer
{
    $customer = Customer::factory()->create($attributes);
    test()->actingAs($customer, 'customer');
    // A component test has no session before its first request, without which the viewer is a guest.
    app()->rebinding('request', fn ($app, $request) => $request->setLaravelSession($app['session.store']));
    request()->setLaravelSession(app('session.store'));
    app(ViewerContext::class)->beginRequest();

    return $customer;
}

/** The preview of a typed list for the current viewer. */
function quickPreview(string $text): QuickOrderPreview
{
    return app(QuickOrderResolver::class)->resolve(app(QuickOrderParser::class)->text($text), request());
}

function quickParsed(string $text): Testable
{
    return Livewire::test(QuickOrder::class)->set('list', $text)->call('parse');
}

/** «Добавить в корзину» with every step, as the page does it. */
function quickAdd(Testable $component): Testable
{
    $component->call('add');

    for ($step = 0; $step < 30 && $component->get('adding'); $step++) {
        $component->call('addStep');
    }

    return $component;
}

/**
 * @param  list<list<string|int|float|null>>  $rows
 */
function quickXlsx(array $rows): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'qtest');
    $writer = new Writer;
    $writer->openToFile($path);

    foreach ($rows as $row) {
        $writer->addRow(Row::fromValues($row));
    }

    $writer->close();

    return $path;
}
