<?php

declare(strict_types=1);

use App\Enums\ExchangeRunState;
use App\Models\ExchangeRun;
use App\Models\ExchangeSource;
use App\Models\Import;
use App\Services\Integrations\Exchange\ExchangeFolder;
use App\Services\Integrations\Exchange\ExchangePaths;

afterEach(fn () => cleanExchangeFolders());

function folderSource(): ExchangeSource
{
    return csvSource(['kind' => 'folder', 'url' => null, 'url_host' => null]);
}

function dropFile(ExchangeSource $source, string $name, string $body, int $age = 0): string
{
    $directory = app(ExchangePaths::class)->ensure(app(ExchangePaths::class)->folder($source));
    file_put_contents($directory.'/'.$name, $body);
    touch($directory.'/'.$name, now()->getTimestamp() - $age);

    return $directory;
}

it('takes a file of the folder once it stops changing, and moves it to done with the older ones (IX-04)', function (): void {
    exchangeOn();
    $source = folderSource();
    $product = exchangeProduct('A-1', 5);
    dropFile($source, 'old.csv', csvBody([['A-1', 1, '100']]), 3600);
    $directory = dropFile($source, 'new.csv', "Артикул;Остаток;Цена\nA-1;2");

    exchangeCheck($source);
    expect(Import::query()->count())->toBe(0);

    // Still being written: the size changed.
    $this->travel(2)->minutes();
    dropFile($source, 'new.csv', csvBody([['A-1', 8, '100']]));
    exchangeCheck($source);
    expect(Import::query()->count())->toBe(0);

    // Less than a minute between two looks.
    $this->travel(30)->seconds();
    exchangeCheck($source);
    expect(Import::query()->count())->toBe(0);

    $this->travel(2)->minutes();
    exchangeCheck($source);

    expect($product->refresh()->stock_qty)->toBe(8)
        ->and(glob($directory.'/*.csv'))->toBe([])
        ->and(glob($directory.'/done/*'))->toHaveCount(2)
        ->and($source->refresh()->options)->not->toHaveKey('pending_file')
        ->and(ExchangeRun::query()->sole()->state)->toBe(ExchangeRunState::Done);
});

it('keeps the last five processed files and puts a bad one aside (IX-04)', function (): void {
    exchangeOn();
    $source = folderSource();
    exchangeProduct('A-1', 5);
    $directory = '';

    foreach (range(1, 7) as $round) {
        $directory = dropFile($source, 'f'.$round.'.csv', csvBody([['A-1', 5, '100']]).str_repeat("\n", $round));
        exchangeCheck($source);
        $this->travel(2)->minutes();
        exchangeCheck($source);
    }

    expect(glob($directory.'/done/*'))->toHaveCount(5);

    dropFile($source, 'bad.csv', '<html>');
    exchangeCheck($source);
    $this->travel(2)->minutes();
    exchangeCheck($source);

    expect(glob($directory.'/*.csv'))->toBe([])
        ->and($source->refresh()->failures_in_row)->toBe(1);
});

it('ignores files of another kind, hidden files and links (IX-04)', function (): void {
    exchangeOn();
    $source = folderSource();
    $directory = dropFile($source, 'note.xlsx', 'x');
    dropFile($source, '.hidden.csv', 'x');
    symlink(base_path('composer.json'), $directory.'/link.csv');

    exchangeCheck($source);
    $this->travel(2)->minutes();
    exchangeCheck($source);

    expect(Import::query()->count())->toBe(0)->and(ExchangeRun::query()->count())->toBe(0);
});

it('leaves a file that was written again after it was copied (IX-04)', function (string $body, int $age): void {
    exchangeOn();
    $source = folderSource();
    dropFile($source, 'old.csv', 'old', 3600);
    $directory = dropFile($source, 'new.csv', 'first', 60);
    $folder = app(ExchangeFolder::class);
    $copy = $folder->copy($source, 'new.csv');
    dropFile($source, 'new.csv', $body, $age);

    $folder->done($source, $copy);
    unlink($copy->path);

    expect(file_get_contents($directory.'/new.csv'))->toBe($body)
        ->and(glob($directory.'/*.csv'))->toBe([$directory.'/new.csv'])
        ->and(glob($directory.'/done/*'))->toHaveCount(1);
})->with([
    'another size' => ['second file', 0],
    'another time' => ['other', 0],
    'the same size and time' => ['other', 60],
]);
