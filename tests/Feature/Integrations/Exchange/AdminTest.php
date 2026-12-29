<?php

declare(strict_types=1);

use App\Enums\ImportStatus;
use App\Filament\Resources\Exchange\ExchangeRuns\ExchangeRunResource;
use App\Filament\Resources\Exchange\ExchangeRuns\Pages\ListExchangeRuns;
use App\Filament\Resources\Exchange\ExchangeSources\ExchangeSourceResource;
use App\Filament\Resources\Exchange\ExchangeSources\Pages\CreateExchangeSource;
use App\Filament\Resources\Exchange\ExchangeSources\Pages\EditExchangeSource;
use App\Filament\Resources\Exchange\ExchangeSources\Pages\ListExchangeSources;
use App\Filament\Resources\Imports\Pages\ViewImport;
use App\Models\ExchangeSource;
use App\Models\Import;
use App\Models\User;
use App\Services\Integrations\Exchange\ExchangeSources;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

afterEach(fn () => cleanExchangeFolders());

/** @return array<string, mixed> */
function sourceData(array $values = []): array
{
    return array_merge([
        'name' => '1С: остатки', 'kind' => 'url', 'url' => 'https://files.example.com/stock.csv', 'format' => 'csv',
        'auth_header_name' => 'Authorization', 'auth_header_value' => 'Bearer top-secret', 'schedule' => 'hourly',
    ], $values);
}

it('hides the section until the exchange was switched on and guards it by its rights (IX-01, IX-10)', function (): void {
    exchangeOn(['exchange_seen' => false]);
    $this->actingAs(User::factory()->admin()->create());
    expect(ExchangeSourceResource::canViewAny())->toBeFalse()->and(ExchangeRunResource::canViewAny())->toBeFalse();

    exchangeOn();
    expect(ExchangeSourceResource::canViewAny())->toBeTrue();

    $this->actingAs(staffWith([]));
    $this->get(ExchangeSourceResource::getUrl())->assertForbidden();

    $viewer = staffWith(['exchange.view']);
    $this->actingAs($viewer);
    $this->get(ExchangeSourceResource::getUrl())->assertOk();
    $this->get(ExchangeSourceResource::getUrl('create'))->assertForbidden();
    expect(fn () => app(ExchangeSources::class)->create($viewer, sourceData()))->toThrow(AuthorizationException::class);
});

it('creates a source from the form without keeping its secrets in the state (IX-02, NF-177)', function (): void {
    exchangeOn();
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(CreateExchangeSource::class)->fillForm(sourceData())->call('create')->assertHasNoFormErrors();

    $source = ExchangeSource::query()->sole();
    expect($source->code)->toMatch('/^src-[a-z0-9]{12}$/')
        ->and($source->url_host)->toBe('files.example.com')
        ->and($source->credentials())->toBe(['https://files.example.com/stock.csv', 'Bearer top-secret'])
        ->and(DB::table('exchange_sources')->value('url'))->not->toContain('example');

    $page = Livewire::test(EditExchangeSource::class, ['record' => $source->id]);
    expect(json_encode($page->instance()->data))->not->toContain('top-secret')->not->toContain('stock.csv');
    $page->fillForm(['name' => 'Новое'])->call('save')->assertHasNoFormErrors();

    expect($source->refresh()->name)->toBe('Новое')->and($source->credentials()[1])->toBe('Bearer top-secret');
    Livewire::test(ListExchangeSources::class)->assertSee('Новое')->assertSee('Не настроены колонки');
});

it('refuses bad addresses and headers and a sixth source (IX-02, IX-03, IX-05)', function (array $values): void {
    exchangeOn(dns: ['internal.example.com' => ['10.1.1.1']]);
    $admin = User::factory()->admin()->create();

    expect(fn () => app(ExchangeSources::class)->create($admin, sourceData($values)))->toThrow(ValidationException::class);
    expect(ExchangeSource::query()->count())->toBe(0);
})->with([
    'http' => [['url' => 'http://files.example.com/a']],
    'sftp' => [['url' => 'sftp://files.example.com/a']],
    'internal' => [['url' => 'https://internal.example.com/a']],
    'another header' => [['auth_header_name' => 'Cookie']],
    'a line break' => [['auth_header_value' => "a\r\nX-Evil: 1"]],
    'too long' => [['auth_header_value' => str_repeat('a', 2001)]],
    'full sync' => [['mode' => 'full_sync']],
]);

it('keeps at most five sources and asks for the secret again for another server (IX-02)', function (): void {
    exchangeOn();
    $admin = User::factory()->admin()->create();
    $sources = app(ExchangeSources::class);
    $source = $sources->create($admin, sourceData());

    foreach (range(2, 5) as $n) {
        $sources->create($admin, sourceData(['name' => 'S'.$n]));
    }

    expect(fn () => $sources->create($admin, sourceData()))->toThrow(ValidationException::class);
    expect(fn () => $sources->update($admin, $source, ['url' => 'https://other.example.org/a']))->toThrow(ValidationException::class);
});

it('shows the halted import with its answers and the journal (IX-06, IX-10)', function (): void {
    exchangeOn();
    $this->actingAs(User::factory()->admin()->create());
    $source = csvSource();
    $product = exchangeProduct('A-1', 5);
    Http::fake(fn () => Http::response(csvBody([['A-1', 0, '100']])));
    exchangeCheck($source);
    $import = Import::query()->sole();

    Livewire::test(ListExchangeRuns::class)->assertSee('Остановлено проверкой')->assertSee('Обнуляется слишком много остатков');
    Livewire::test(ListExchangeSources::class)->assertSee('Ждёт решения')->assertTableActionVisible('decision', $source);
    Livewire::test(ViewImport::class, ['record' => $import->id])
        ->assertSee('1 из 1')
        ->callAction('run_anyway');

    expect($import->refresh()->status)->toBe(ImportStatus::Completed)->and($product->refresh()->stock_qty)->toBe(0);
});

it('asks for the header value again on another port or scheme (IX-03, D-414)', function (string $saved, string $url, bool $kept): void {
    exchangeOn();
    $admin = User::factory()->admin()->create();
    $source = csvSource(['url' => $saved, 'auth_header_name' => 'X-Api-Key', 'auth_header_value' => 'topsecret']);
    $update = fn () => app(ExchangeSources::class)->update($admin, $source, ['url' => $url]);

    if (! $kept) {
        expect($update)->toThrow(ValidationException::class, 'Введите значение заголовка');

        return;
    }

    expect($update()->refresh()->auth_header_value)->toBe('topsecret');
})->with([
    'another path' => ['https://files.example.com/a.csv', 'https://files.example.com/b.csv', true],
    'the default port spelled out' => ['https://files.example.com/a.csv', 'https://files.example.com:443/b.csv', true],
    'another port' => ['https://files.example.com/a.csv', 'https://files.example.com:8443/b.csv', false],
    'another scheme' => ['http://files.example.com/a.csv', 'https://files.example.com/a.csv', false],
]);

it('takes a new address and header for a source that cannot be read (NF-177)', function (): void {
    exchangeOn();
    $admin = User::factory()->admin()->create();
    $source = csvSource(['auth_header_name' => 'X-Api-Key', 'auth_header_value' => 'topsecret']);
    DB::table('exchange_sources')->where('id', $source->id)->update(['url' => 'broken', 'auth_header_value' => 'broken']);

    app(ExchangeSources::class)->update($admin, $source->refresh(), ['url' => 'https://files.example.com/a.csv', 'auth_header_value' => 'fresh']);

    expect($source->refresh()->auth_header_value)->toBe('fresh')->and($source->isReadable())->toBeTrue();
});

it('does not delete a source while its import runs (IX-06)', function (ImportStatus $status): void {
    exchangeOn();
    $this->actingAs($admin = User::factory()->admin()->create());
    $source = csvSource();
    $running = Import::factory()->create(['exchange_source_id' => $source->id, 'user_id' => null, 'status' => $status]);

    expect(fn () => app(ExchangeSources::class)->delete($admin, $source))->toThrow(ValidationException::class, 'ещё выполняется');
    Livewire::test(EditExchangeSource::class, ['record' => $source->id])->assertActionDisabled('delete');

    expect(ExchangeSource::query()->whereKey($source->id)->exists())->toBeTrue()
        ->and($running->refresh()->exchange_source_id)->toBe($source->id);

    $running->forceFill(['status' => ImportStatus::Completed])->save();
    app(ExchangeSources::class)->delete($admin, $source);

    expect(ExchangeSource::query()->count())->toBe(0);
})->with([ImportStatus::Queued, ImportStatus::Processing]);

it('deletes a source whose import is stuck and cancels that import (IX-06)', function (ImportStatus $status, bool $active): void {
    exchangeOn();
    $this->actingAs($admin = User::factory()->admin()->create());
    $source = csvSource();
    $idle = now()->subMinutes(Import::STUCK_AFTER_MINUTES + 1);
    $stuck = Import::factory()->create(['exchange_source_id' => $source->id, 'user_id' => null, 'status' => $status]);
    // With a heartbeat it counts, else the last change does.
    DB::table('imports')->where('id', $stuck->id)->update($active ? ['last_activity_at' => $idle, 'updated_at' => now()] : ['last_activity_at' => null, 'updated_at' => $idle]);

    Livewire::test(EditExchangeSource::class, ['record' => $source->id])->assertActionEnabled('delete');
    app(ExchangeSources::class)->delete($admin, $source);

    expect(ExchangeSource::query()->count())->toBe(0)
        ->and($stuck->refresh()->status)->toBe(ImportStatus::Cancelled)
        ->and($stuck->finished_at)->not->toBeNull();
})->with([ImportStatus::Queued, ImportStatus::Processing])->with(['old heartbeat' => true, 'no heartbeat' => false]);

it('says busy instead of failing while the import slot is taken (IX-06)', function (): void {
    exchangeOn();
    $this->actingAs($admin = User::factory()->admin()->create());
    $source = csvSource();
    Sleep::fake(syncWithCarbon: true);
    $lock = Cache::lock('import:slot', 30);
    expect($lock->get())->toBeTrue();

    expect(fn () => app(ExchangeSources::class)->delete($admin, $source))->toThrow(ValidationException::class, 'Идёт другой импорт');

    Sleep::fake(syncWithCarbon: true);
    Carbon::setTestNow();
    $lock->forceRelease();
    $lock = Cache::lock('import:slot', 30);
    $lock->get();
    Livewire::test(EditExchangeSource::class, ['record' => $source->id])->callAction('delete')
        ->assertNotified('Идёт другой импорт: дождитесь его окончания.');
    $lock->release();

    expect(ExchangeSource::query()->whereKey($source->id)->exists())->toBeTrue();
});
